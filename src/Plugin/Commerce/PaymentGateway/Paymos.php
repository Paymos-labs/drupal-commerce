<?php

declare(strict_types=1);
namespace Drupal\commerce_paymos\Plugin\Commerce\PaymentGateway;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsRefundsInterface;
use Drupal\commerce_paymos\PluginForm\{OffsiteForm, RefundForm};
use Drupal\commerce_paymos\Service\{ConnectionStore, PaymentProcessor, PaymentStoreInterface, ReturnBridge};
use Drupal\commerce_price\Price;
use Paymos\Plugin\EnvironmentGuard;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\{Request, Response};

/**
 * Provides the Paymos offsite payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "paymos",
 *   label = @Translation("Paymos"),
 *   display_label = @Translation("Pay with stablecoins"),
 *   forms = {
 *     "offsite-payment" = "Drupal\commerce_paymos\PluginForm\OffsiteForm",
 *     "refund-payment" = "Drupal\commerce_paymos\PluginForm\RefundForm"
 *   },
 *   modes = {"test" = @Translation("Sandbox"), "live" = @Translation("Live")},
 *   requires_billing_information = FALSE
 * )
 */
#[CommercePaymentGateway(
  id: 'paymos',
  label: new TranslatableMarkup('Paymos'),
  display_label: new TranslatableMarkup('Pay with stablecoins'),
  forms: [
    'offsite-payment' => OffsiteForm::class,
    'refund-payment' => RefundForm::class,
  ],
  modes: [
    'test' => new TranslatableMarkup('Sandbox'),
    'live' => new TranslatableMarkup('Live'),
  ],
  requires_billing_information: FALSE,
)]
final class Paymos extends OffsitePaymentGatewayBase implements SupportsRefundsInterface {
  protected $connection;
  protected $processor;
  protected $refunds;
  protected $invoices;
  protected $returnBridge;
  public static function create(ContainerInterface $container,array $configuration,$plugin_id,$plugin_definition) {
    $instance = parent::create($container,$configuration,$plugin_id,$plugin_definition);
    $instance->connection = $container->get('commerce_paymos.connection');
    $instance->processor = $container->get('commerce_paymos.processor');
    $instance->refunds = $container->get('commerce_paymos.refunds');
    $instance->invoices = $container->get('commerce_paymos.store');
    $instance->returnBridge = $container->get('commerce_paymos.return_bridge');
    return $instance;
  }
  public function getEnvironment(): string { return $this->getMode()==='live'?'live':'sandbox'; }
  public function canRefundPayment(PaymentInterface $payment) {
    return $this->refunds->canRefund((string)$payment->id());
  }
  public function refundPayment(PaymentInterface $payment, ?Price $amount = NULL) {
    // A direct call has no durable Form API token and cannot start cash.
    throw new PaymentGatewayException('Paymos refunds must be started from the payment refund form or the Paymos settings page.');
  }
  public function requestRefund(PaymentInterface $payment, string $mode, string $token, $account) {
    $gateway = $payment->getPaymentGateway();
    if (!$account || !$account->hasPermission('administer commerce_payment')
      || !$payment->access('view', $account)
      || !$gateway || $gateway->getPluginId() !== 'paymos'
      || $payment->getPaymentGatewayMode() !== $this->getMode()
      || $gateway->getPlugin() !== $this) {
      throw new PaymentGatewayException('You do not have permission to refund this Paymos payment.');
    }
    $paymentKey = (string) $payment->id();
    $isRetry = $this->refunds->hasIntentForToken($paymentKey, $token);
    if (!$isRetry && $this->canRefundPayment($payment) && !$payment->access('refund', $account)) {
      throw new PaymentGatewayException('You do not have permission to refund this Paymos payment.');
    }
    return $this->refunds->request($paymentKey, $mode, $token, $mode === 'full' ? $payment->getAmount() : NULL);
  }
  public function isConnected(): bool {
    try { return isset($this->connection->credentials()[$this->getEnvironment()]); }
    catch (\Throwable $e) { return FALSE; }
  }
  public function getNotifyUrl() { return Url::fromRoute('commerce_paymos.webhook',[],['absolute'=>TRUE]); }
  private function isOrderPaidFresh(OrderInterface $order): bool {
    if ($order->isPaid()) {
      return TRUE;
    }
    if (isset($this->entityTypeManager) && $this->entityTypeManager !== NULL) {
      try {
        $storage = $this->entityTypeManager->getStorage('commerce_order');
        $fresh = method_exists($storage, 'loadUnchanged') ? $storage->loadUnchanged($order->id()) : $storage->load($order->id());
        if ($fresh instanceof OrderInterface && $fresh->isPaid()) {
          return TRUE;
        }
      }
      catch (\Throwable $e) {}
    }
    return FALSE;
  }
  private function hasEnvironmentMismatchOnOrder(OrderInterface $order, ?array $record, string $activeEnvironment): bool {
    if ($activeEnvironment === '') {
      return TRUE;
    }
    if (is_array($record) && !EnvironmentGuard::isSettlementAllowed($record['environment'] ?? NULL, $activeEnvironment)) {
      return TRUE;
    }
    if (!isset($this->entityTypeManager) || $this->entityTypeManager === NULL) {
      return FALSE;
    }
    try {
      $storage = $this->entityTypeManager->getStorage('commerce_payment');
      if (!is_object($storage) || !method_exists($storage, 'loadByProperties')) {
        return FALSE;
      }
      $gatewayId = (string) $order->get('payment_gateway')->target_id;
      $payments = $storage->loadByProperties([
        'order_id' => $order->id(),
        'payment_gateway' => $gatewayId,
      ]);
      if (!is_array($payments) || $payments === []) {
        return FALSE;
      }
      $expectedMode = $activeEnvironment === EnvironmentGuard::LIVE ? 'live' : 'test';
      $hasCompleted = FALSE;
      $hasMatchingCompleted = FALSE;
      foreach ($payments as $payment) {
        if (!is_object($payment) || !method_exists($payment, 'getState') || !method_exists($payment, 'getPaymentGatewayMode')) {
          continue;
        }
        $state = $payment->getState();
        if (!is_object($state) || !method_exists($state, 'getId') || (string) $state->getId() !== 'completed') {
          continue;
        }
        $hasCompleted = TRUE;
        $mode = strtolower(trim((string) $payment->getPaymentGatewayMode()));
        if ($mode === $expectedMode || ($activeEnvironment === EnvironmentGuard::SANDBOX && $mode === 'sandbox')) {
          $hasMatchingCompleted = TRUE;
        }
      }
      return $hasCompleted && !$hasMatchingCompleted;
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }
  public function onReturn(OrderInterface $order, Request $request) {
    // Query parameters and the browser redirect carry no payment evidence.
    // Enforce gateway environment compatibility BEFORE short-circuiting on paid.
    $activeEnvironment = EnvironmentGuard::normalize($this->getEnvironment());
    $record = $this->invoices?->load((string) $order->id());
    if ($this->hasEnvironmentMismatchOnOrder($order, is_array($record) ? $record : NULL, $activeEnvironment)) {
      throw new PaymentGatewayException((string) $this->t('Payment verification is pending. Wait a moment, then check again.'));
    }
    if ($this->isOrderPaidFresh($order)) {
      $this->returnBridge?->clear();
      return;
    }
    if (is_array($record) && !empty($record['invoice_id'])
      && EnvironmentGuard::isSettlementAllowed($record['environment'] ?? NULL, $activeEnvironment)
      && ($record['gateway_id'] ?? '') === (string) $order->get('payment_gateway')->target_id) {
      try {
        $this->processor?->reconcile($record);
      }
      catch (\Throwable $e) {
        // Bounded non-fatal check: fall through to fresh paid check.
      }
    }
    $refreshedRecord = $this->invoices?->load((string) $order->id());
    if (!$this->hasEnvironmentMismatchOnOrder($order, is_array($refreshedRecord) ? $refreshedRecord : NULL, $activeEnvironment)
      && $this->isOrderPaidFresh($order)) {
      $this->returnBridge?->clear();
      return;
    }
    throw new PaymentGatewayException((string) $this->t('Payment verification is pending. Wait a moment, then check again.'));
  }
  public function onNotify(Request $request) {
    if (strlen($request->getContent()) > 1048576) {
      return new Response(PaymentProcessor::responseBody(413), 413, ['Content-Type' => 'text/plain']);
    }
    $status = $this->processor->handle($request->getContent(), (string) $request->headers->get('X-Webhook-Signature'));
    return new Response(PaymentProcessor::responseBody($status), $status, ['Content-Type' => 'text/plain']);
  }
  public function buildConfigurationForm(array $form,FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form,$form_state);
    $form['paymos_connect'] = ['#type'=>'link','#title'=>$this->t('Connect Paymos'),
      '#url'=>Url::fromRoute('commerce_paymos.connect')];
    return $form;
  }
}
