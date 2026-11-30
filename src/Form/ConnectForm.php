<?php

declare(strict_types=1);
namespace Drupal\commerce_paymos\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\{FormBase, FormStateInterface};
use Drupal\Core\Url;
use Drupal\commerce_paymos\Service\{ConnectionStore, Reconciler};
use Paymos\Connect\DeviceConnectClient;
use Paymos\Plugin\RefundStates;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class ConnectForm extends FormBase {
  protected $connection;
  protected $client;
  protected $time;
  protected $reconciler;
  public function __construct(ConnectionStore $connection, DeviceConnectClient $client,
    TimeInterface $time, Reconciler $reconciler) {
    $this->connection = $connection; $this->client = $client; $this->time = $time; $this->reconciler = $reconciler;
  }
  public static function create(ContainerInterface $container) {
    return new static($container->get('commerce_paymos.connection'),$container->get('commerce_paymos.device_client'),
      $container->get('datetime.time'),$container->get('commerce_paymos.reconciler'));
  }
  public function getFormId(): string { return 'commerce_paymos_connect'; }
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['max-age'] = 0;
    $hasStored = $this->connection->hasStoredConnection();
    $connected = FALSE;
    $bindingError = NULL;
    try {
      $connected = $this->connection->credentials() !== [];
    }
    catch (\Throwable $e) {
      $connected = FALSE;
      if ($hasStored) {
        $bindingError = $e->getMessage();
      }
    }
    try {
      $device = $this->connection->device();
    }
    catch (\Throwable $e) {
      $device = NULL;
    }
    if ($connected) {
      $statusMarkup = $this->t('Paymos connection saved.');
    }
    elseif ($hasStored && $bindingError !== NULL) {
      $statusMarkup = $this->t('Stored Paymos credentials cannot be used on this store URL or protocol. Reconnect the same project over HTTPS or disconnect Paymos first.');
    }
    else {
      $statusMarkup = $this->t('Connect Paymos before accepting payments.');
    }
    $form['status'] = ['#type' => 'item', '#markup' => $statusMarkup];
    $form['success_return'] = ['#type'=>'item', '#title'=>$this->t('Success return URL'),
      '#plain_text'=>Url::fromRoute('commerce_paymos.return', [], ['absolute'=>TRUE])->toString()];
    $form['failure_return'] = ['#type'=>'item', '#title'=>$this->t('Failure return URL'),
      '#plain_text'=>Url::fromRoute('commerce_paymos.return', [], ['absolute'=>TRUE, 'query'=>['cancel'=>1]])->toString(),
      '#description'=>$this->t('Copy these addresses once into Success URL and Fail URL in your existing Paymos project. They let the checkout’s Back to store link return the buyer to Drupal Commerce.')];
    $form['actions'] = ['#type'=>'actions'];
    $form['actions']['connect'] = ['#type'=>'submit', '#value'=>$this->t('Connect Paymos')];
    if ($device && ($device['owner_uid'] ?? '') === (string)$this->currentUser()->id()) {
      if (!empty($device['user_code'])) {
        $form['code'] = ['#type'=>'item', '#plain_text'=>(string)$device['user_code']];
      }
      $form['approval'] = ['#type'=>'link', '#title'=>$this->t('Connect Paymos'),
        '#url'=>Url::fromUri($device['verification_url']), '#attributes'=>['target'=>'_blank','rel'=>'noopener noreferrer']];
      $form['pending'] = ['#type'=>'item','#markup'=>$this->t('Approve the connection in Paymos, then check approval here.')];
      $form['actions']['check'] = ['#type'=>'submit','#value'=>$this->t('Check approval'),'#submit'=>['::checkConnection']];
    }
    if ($connected || $hasStored) {
      $form['actions']['disconnect'] = ['#type'=>'submit','#value'=>$this->t('Disconnect Paymos'),'#submit'=>['::disconnect']];
    }
    if ($connected) {
      $form['actions']['reconcile'] = ['#type'=>'submit','#value'=>$this->t('Check pending payments'),'#submit'=>['::reconcile']];
      if ($this->currentUser()->hasPermission('administer commerce_payment')) {
        $this->refundPanel($form,$form_state);
      }
    }
    return $form;
  }
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $device = $this->client->start(ConnectionStore::CMS,$this->connection->sourceUrl(),
        Url::fromRoute('commerce_paymos.connect',[],['absolute'=>TRUE])->toString());
      $device['owner_uid'] = (string)$this->currentUser()->id();
      $device['next_poll'] = $this->time->getCurrentTime()+(int)$device['interval'];
      $this->connection->startAttempt($device);
    }
    catch (\Throwable $e) { $this->messenger()->addError($this->t('Could not connect to Paymos. Try again.')); }
    $form_state->setRebuild();
  }
  public function checkConnection(array &$form, FormStateInterface $form_state): void {
    $code = NULL;
    try {
      $device = $this->connection->device(); $now = $this->time->getCurrentTime();
      if (!$device || ($device['owner_uid'] ?? '') !== (string)$this->currentUser()->id()
        || $now >= (int)$device['started_at']+(int)$device['expires_in']) { throw new \RuntimeException('paymos_device_expired'); }
      if ($now < (int)($device['next_poll']??0)) {
        $this->messenger()->addStatus($this->t('Approve the connection in Paymos, then check approval here.')); $form_state->setRebuild(); return;
      }
      // Every write below is fenced to this attempt's device code (48-02): a
      // newer attempt started by another administrator during the poll is
      // neither overwritten, cleared, nor replaced by this attempt's approval.
      $code = (string)$device['device_code'];
      $device['next_poll'] = $now+max(1,(int)$device['interval']);
      $this->connection->whileCurrentAttempt($code, fn() => $this->connection->saveDevice($device));
      $result = $this->client->poll($code);
      if ($result['status']==='connected') {
        $this->connection->whileCurrentAttempt($code, fn() => $this->connection->accept($result,$device['source_url']));
        $this->messenger()->addStatus($this->t('Paymos connection saved.'));
      }
      elseif (in_array($result['status'],['authorization_pending','slow_down'],TRUE)) {
        if ($result['status']==='slow_down') { $device['interval']+=5; $device['next_poll']=$now+$device['interval']; }
        $this->connection->whileCurrentAttempt($code, fn() => $this->connection->saveDevice($device));
        $this->messenger()->addStatus($this->t('Approve the connection in Paymos, then check approval here.'));
      }
      else {
        $this->connection->whileCurrentAttempt($code, fn() => $this->connection->clearDevice());
        $this->messenger()->addError($this->t('Could not connect to Paymos. Try again.'));
      }
    }
    catch (\Throwable $e) {
      if ($e->getMessage() === 'paymos_project_change_requires_disconnect') {
        if ($code !== NULL) {
          try { $this->connection->whileCurrentAttempt($code, fn() => $this->connection->clearDevice()); }
          catch (\Throwable $ignored) {}
        }
        $this->messenger()->addError($this->t('Disconnect the current Paymos project before connecting a different project.'));
      }
      else {
        $this->messenger()->addError($this->t('Could not connect to Paymos. Try again.'));
      }
    }
    $form_state->setRebuild();
  }
  public function disconnect(array &$form, FormStateInterface $form_state): void {
    if (\Drupal::service('commerce_paymos.refund_store')->hasUnresolvedRefunds()) {
      $this->messenger()->addError($this->t('Cannot disconnect Paymos while unresolved refund operations exist for this store.')); $form_state->setRebuild(); return;
    }
    $this->connection->disconnect();
    $this->messenger()->addStatus($this->t('Paymos connection removed.')); $form_state->setRebuild();
  }
  public function reconcile(array &$form, FormStateInterface $form_state): void {
    $count = $this->reconciler->run();
    $this->messenger()->addStatus($this->t('Checked @count pending payments.',['@count'=>$count])); $form_state->setRebuild();
  }
  private function refundPanel(array &$form, FormStateInterface $form_state): void {
    $refundStore = \Drupal::service('commerce_paymos.refund_store');
    $options = [];
    foreach (\Drupal::service('commerce_paymos.refunds')->candidates() as $payment) {
      $options[(string)$payment->id()] = $this->t('Payment #@id',['@id'=>$payment->id()]);
    }
    // Keep payments with an active unknown intent matching this form's tokens selectable
    // so administrators can immediately retry idempotently without waiting for cron.
    $tokens = $form_state->get('paymos_refund_tokens') ?: [];
    if (is_array($tokens) && $tokens !== []) {
      foreach ($tokens as $operationKey => $token) {
        $parts = explode(':', (string) $operationKey, 2);
        $paymentId = $parts[0] ?? '';
        if ($paymentId === '' || isset($options[$paymentId]) || !is_string($token) || $token === '') {
          continue;
        }
        foreach ($refundStore->forPayment($paymentId) as $intent) {
          if ($intent->cashState() === RefundStates::UNKNOWN
            && ($intent->toArray()['request_token'] ?? '') === $token) {
            $options[$paymentId] = $this->t('Payment #@id', ['@id' => $paymentId]);
            break;
          }
        }
      }
    }
    $form['refunds'] = ['#type'=>'details','#title'=>$this->t('Paymos refunds'),'#open'=>TRUE];
    $form['refunds']['refund_payment'] = ['#type'=>'select','#title'=>$this->t('Payment'),
      '#options'=>$options,'#empty_option'=>$this->t('- Select a payment -')];
    $labels = ['full'=>$this->t('Full refund'),'overpayment'=>$this->t('Refund overpayment')];
    foreach (['full'=>'refundFull','overpayment'=>'refundOverpayment'] as $mode => $callback) {
      $form['refunds'][$mode] = ['#type'=>'submit','#value'=>$labels[$mode],
        '#submit'=>['::' . $callback],'#disabled'=>!$options];
    }
    foreach ($refundStore->recent() as $intent) {
      $observation = $intent->observation();
      $form['refunds']['operation_' . $intent->operationId()] = ['#type'=>'item',
        '#attributes'=>['id'=>'paymos-refund-' . $intent->operationId()],
        '#title'=>$this->t('Refund operation'),
        '#plain_text'=>$intent->operationId() . ' / ' . $intent->mode() . ' / ' . $intent->cashState() . ' / ' . $intent->projectionState()
          . ($observation ? ' / ' . $observation->principalDecimal() . ' ' . $observation->currency() . '/' . $observation->network() : '')];
      if ($intent->cashState() === RefundStates::UNKNOWN) {
        $form['refunds']['retry_operation_' . $intent->operationId()] = [
          '#type' => 'submit',
          '#value' => $this->t('Retry or check status'),
          '#name' => 'paymos_retry_' . $intent->operationId(),
          '#submit' => ['::reconcileRefund'],
          '#paymos_operation_id' => $intent->operationId(),
        ];
      }
    }
    foreach ($refundStore->externalRecent() as $marker) {
      $observation = $marker['observation'];
      $form['refunds']['external_' . sha1($observation['withdrawal_id'])] = ['#type'=>'item',
        '#title'=>$this->t('External refund observation'),
        '#plain_text'=>$observation['withdrawal_id'] . ' / ' . $observation['mode'] . ' / ' . $observation['status']
          . ' / ' . $marker['projection_state'] . ' / ' . $observation['amount'] . ' ' . $observation['currency'] . '/' . $observation['network']
          . ($marker['review_reason'] ? ' / ' . $marker['review_reason'] : '')];
    }
  }
  public function reconcileRefund(array &$form, FormStateInterface $form_state): void {
    try {
      $trigger = $form_state->getTriggeringElement();
      $operationId = is_array($trigger) ? (string) ($trigger['#paymos_operation_id'] ?? '') : '';
      if ($operationId === '') {
        throw new \RuntimeException('refund_intent_missing');
      }
      \Drupal::service('commerce_paymos.refunds')->reconcile($operationId);
      $this->messenger()->addStatus($this->t('Paymos refund request recorded. Check the operation status below.'));
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Could not complete the Paymos refund request. Review the payment and operation status before retrying.'));
    }
    $form_state->setRebuild();
  }
  public function refundFull(array &$form, FormStateInterface $form_state): void { $this->refundAction($form_state,'full'); }
  public function refundOverpayment(array &$form, FormStateInterface $form_state): void { $this->refundAction($form_state,'overpayment'); }
  private function refundAction(FormStateInterface $form_state, string $mode): void {
    try {
      $payment = \Drupal::service('entity_type.manager')->getStorage('commerce_payment')->load($form_state->getValue('refund_payment'));
      if (!$payment || !$payment->getPaymentGateway() || $payment->getPaymentGateway()->getPluginId() !== 'paymos') { throw new \RuntimeException('refund_payment_missing'); }
      // Keep retries idempotent, including when the admin switches away and back.
      // A different payment or refund mode is a different operation.
      $operation = (string)$payment->id() . ':' . $mode;
      $tokens = $form_state->get('paymos_refund_tokens') ?: [];
      if (!isset($tokens[$operation])) {
        $tokens[$operation] = \Drupal::service('uuid')->generate();
        $form_state->set('paymos_refund_tokens',$tokens);
      }
      $payment->getPaymentGateway()->getPlugin()->requestRefund($payment,$mode,$tokens[$operation],$this->currentUser());
      $this->messenger()->addStatus($this->t('Paymos refund request recorded. Check the operation status below.'));
    }
    catch (\Throwable $e) { $this->messenger()->addError($this->t('Could not complete the Paymos refund request. Review the payment and operation status before retrying.')); }
    $form_state->setRebuild();
  }
}
