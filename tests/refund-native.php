<?php

declare(strict_types=1);

/**
 * Refund lifecycle on an installed Drupal Commerce site with real SQL storage.
 * Run through Drush on a disposable site: it creates orders and payments.
 * Only the Paymos HTTP transport is replaced.
 */
use Drupal\commerce_order\Entity\{Order, OrderInterface, OrderItem, OrderItemType};
use Drupal\commerce_payment\Entity\{PaymentGateway, PaymentInterface};
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_paymos\Service\{ClientFactoryInterface, EventStore, PaymentProcessor, RefundAdapter};
use Drupal\commerce_price\Price;
use Drupal\commerce_store\Entity\Store;
use Drupal\user\Entity\User;
use Paymos\{Client, ClientConfig};
use Paymos\Http\{HttpResponse, TransportInterface};
use Paymos\Plugin\{AmountGuard, CredentialSet};

if (getenv('PAYMOS_NATIVE_CI') !== '1') {
  throw new RuntimeException('This fixture requires a disposable site');
}

/** Paymos with real refund semantics: one withdrawal per external_order_id, status set by the test. */
final class NativeRefundTransport implements TransportInterface {
  public array $invoices = [];
  public int $refundPosts = 0;
  private array $refunds = [];

  public function request($method, $url, array $headers, $body, $timeoutSeconds) {
    $path = (string) parse_url($url, PHP_URL_PATH);
    if ($method === 'POST' && $path === '/v1/refunds') {
      if (\Drupal::database()->inTransaction()) { throw new RuntimeException('The refund was sent inside an open SQL transaction'); }
      $this->refundPosts++;
      $input = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
      $key = $input['external_order_id'];
      $intent = \Drupal::service('commerce_paymos.refund_store')->findByExternalId($key);
      if (!$intent || $intent->cashState() !== 'unknown') { throw new RuntimeException('The refund was sent before it was recorded'); }
      $this->refunds[$key] ??= [
        'withdrawal_id' => 'wdr_native_' . (count($this->refunds) + 1), 'type' => 'refund',
        'invoice_id' => $input['invoice_id'], 'project_id' => 'prj_native_refund', 'is_test' => TRUE,
        'mode' => $input['mode'], 'external_order_id' => $key, 'status' => 'created',
        'amount' => $input['mode'] === 'overpayment' ? '20' : '100', 'currency' => 'USDT', 'network' => 'tron',
        'first_sender' => 'TNativeFixtureSender', 'destination_address' => 'TNativeFixtureSender',
      ];
      return self::json(201, $this->refunds[$key]);
    }
    if ($method === 'GET' && preg_match('!^/v1/invoices/([^/]+)$!', $path, $match) && isset($this->invoices[$match[1]])) {
      return self::json(200, $this->invoices[$match[1]]);
    }
    if ($method === 'GET' && preg_match('!^/v1/refunds/([^/]+)$!', $path, $match)) {
      foreach ($this->refunds as $refund) {
        if ($refund['withdrawal_id'] === $match[1]) { return self::json(200, $refund); }
      }
    }
    throw new RuntimeException("Unexpected Paymos request: $method $path");
  }

  public function status(string $withdrawalId, string $status): void {
    foreach ($this->refunds as &$refund) {
      if ($refund['withdrawal_id'] === $withdrawalId) { $refund['status'] = $status; return; }
    }
    throw new RuntimeException('Unknown refund: ' . $withdrawalId);
  }

  private static function json(int $status, array $data): HttpResponse {
    return new HttpResponse($status, json_encode($data, JSON_THROW_ON_ERROR), ['Cache-Control' => 'private, no-store']);
  }
}

final class NativeRefundClients implements ClientFactoryInterface {
  public function __construct(private NativeRefundTransport $transport) {}

  public function configuration(string $environment): array {
    $prefix = $environment === 'sandbox' ? 'test' : 'live';
    return CredentialSet::normalizeEnvironment($environment, [
      'api_key' => "pk_{$prefix}_fixture", 'api_secret' => "sk_{$prefix}_fixture", 'webhook_secret' => "whsec_native_$prefix",
      'project_id' => 'prj_native_refund', 'capabilities' => ['invoice_refunds_v1'],
      'refund_contract_version' => 1, 'refunds_enabled' => TRUE,
    ]);
  }

  public function create(string $environment): Client {
    $config = $this->configuration($environment);
    return new Client(new ClientConfig($config['api_key'], $config['api_secret'], 'https://api.paymos.invalid'), $this->transport);
  }
}

function native_refund_assert(bool $condition, string $message): void {
  if (!$condition) { throw new RuntimeException($message); }
}

function native_refund_payment(string $id): PaymentInterface {
  return \Drupal::entityTypeManager()->getStorage('commerce_payment')->loadUnchanged($id);
}

function native_refund_order(string $id): OrderInterface {
  return \Drupal::entityTypeManager()->getStorage('commerce_order')->loadUnchanged($id);
}

function native_refund_assert_payment(string $id, string $state, string $refunded, string $message): void {
  $payment = native_refund_payment($id);
  $actual = $payment->getState()->getId() . ' / ' . $payment->getRefundedAmount()->getNumber();
  native_refund_assert($payment->getState()->getId() === $state
    && AmountGuard::amountsEqual($payment->getRefundedAmount()->getNumber(), $refunded), "$message (payment is $actual)");
}

/** A 100 USD order overpaid by 20 USDT through a signed Paymos notification. */
function native_refund_paid_order(Store $shop, NativeRefundTransport $transport, NativeRefundClients $clients, string $suffix): array {
  $item = OrderItem::create(['type' => 'paymos_native_refund', 'quantity' => 1, 'unit_price' => new Price('100', 'USD')]);
  $item->save();
  $order = Order::create(['type' => 'default', 'store_id' => $shop->id(), 'order_items' => [$item],
    'payment_gateway' => 'paymos_native_refund', 'uid' => 1, 'mail' => 'buyer@example.invalid', 'state' => 'draft']);
  $order->save();
  $invoiceId = 'inv_native_refund_' . $suffix;
  $externalId = 'intent_native_refund_' . $suffix;
  $invoices = \Drupal::service('commerce_paymos.store');
  $invoices->save(['order_id' => (string) $order->id(), 'gateway_id' => 'paymos_native_refund', 'environment' => 'sandbox',
    'project_id' => 'prj_native_refund', 'external_order_id' => $externalId, 'amount' => '100', 'currency' => 'USD',
    'invoice_id' => $invoiceId, 'payment_url' => 'https://checkout.example.invalid/' . $invoiceId,
    'status' => 'awaiting_payment', 'credited' => FALSE, 'late_noted' => FALSE]);
  $transport->invoices[$invoiceId] = ['invoice_id' => $invoiceId, 'project_id' => 'prj_native_refund', 'is_test' => TRUE,
    'status' => 'paid_over', 'order' => ['external_id' => $externalId, 'amount' => '100', 'currency' => 'USD'],
    'refund_summary' => ['can_refund_full' => TRUE, 'can_refund_overpayment' => TRUE,
      'full_refund_amount' => '120', 'overpayment_refund_amount' => '20']];

  $now = time();
  $body = json_encode(['event_id' => 'evt_native_refund_' . $suffix, 'event_type' => 'invoice.paid_over', 'version' => 1,
    'occurred_at' => $now, 'data' => $transport->invoices[$invoiceId]], JSON_THROW_ON_ERROR);
  $status = (new PaymentProcessor($invoices, $clients, new EventStore($invoices, \Drupal::service('lock'))))
    ->handle($body, 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $body, 'whsec_native_test'), $now);
  $payments = \Drupal::entityTypeManager()->getStorage('commerce_payment')->loadByProperties(['order_id' => $order->id()]);
  native_refund_assert($status === 200 && count($payments) === 1 && native_refund_order((string) $order->id())->isPaid(),
    "The $suffix order was not paid by the notification: status $status, payments " . count($payments));
  return [(string) $order->id(), (string) reset($payments)->id()];
}

\Drupal::configFactory()->getEditable('system.mail')->set('interface.default', 'test_mail_collector')->save();
\Drupal::service('account_switcher')->switchTo(User::load(1));
\Drupal::service('commerce_price.currency_importer')->import('USD');
$shop = Store::create(['type' => 'online', 'uid' => 1, 'name' => 'Native refund fixture', 'mail' => 'shop@example.invalid',
  'default_currency' => 'USD', 'timezone' => 'UTC', 'address' => ['country_code' => 'US'], 'billing_countries' => ['US']]);
$shop->save();
OrderItemType::create(['id' => 'paymos_native_refund', 'label' => 'Native refund fixture', 'orderType' => 'default'])->save();
PaymentGateway::create(['id' => 'paymos_native_refund', 'label' => 'Paymos native refund fixture',
  'plugin' => 'paymos', 'configuration' => ['mode' => 'test']])->save();

$transport = new NativeRefundTransport();
$clients = new NativeRefundClients($transport);
$store = \Drupal::service('commerce_paymos.refund_store');
$adapter = new RefundAdapter($store, \Drupal::service('commerce_paymos.refund_native'), $clients, \Drupal::service('config.factory'));
$token = static fn(): string => \Drupal::service('uuid')->generate();

[$orderId, $paymentId] = native_refund_paid_order($shop, $transport, $clients, 'lifecycle');
$orderState = native_refund_order($orderId)->getState()->getId();
$mails = count(\Drupal::state()->get('system.test_mail_collector', []));

// Returning the overpayment leaves the paid order alone and leaves one note.
$over = $adapter->request($paymentId, 'overpayment', $token());
native_refund_assert($over->cashState() === 'created' && $store->marker($over->operationId()) === NULL,
  'A refund that is still being sent already touched the order');
$transport->status($over->withdrawalId(), 'completed');
$adapter->reconcile($over->operationId());
$adapter->reconcile($over->operationId());
native_refund_assert_payment($paymentId, 'completed', '0', 'The returned overpayment was booked as a refund of the order');
$order = native_refund_order($orderId);
native_refund_assert($order->isPaid() && $order->getState()->getId() === $orderState, 'The returned overpayment changed the order state');
native_refund_assert(array_keys($order->getData('paymos_refund_notes', [])) === [$over->operationId()], 'The overpayment must leave exactly one note');
print "PASS native refund: overpayment\n";

// A full refund is booked only when the money has left, and only once.
$full = $adapter->request($paymentId, 'full', $token());
native_refund_assert_payment($paymentId, 'completed', '0', 'A full refund was booked before the money left');
$transport->status($full->withdrawalId(), 'completed');
$adapter->reconcile($full->operationId());
$adapter->reconcile($full->operationId());
native_refund_assert_payment($paymentId, 'refunded', '100', 'The completed full refund was not booked');
$marker = $store->marker($full->operationId());
print "PASS native refund: full\n";

// A chain reorganisation takes the booking back; the second completion restores the same one.
$transport->status($full->withdrawalId(), 'signed');
$adapter->reconcile($full->operationId());
native_refund_assert_payment($paymentId, 'completed', '0', 'The rolled back refund is still booked');
$transport->status($full->withdrawalId(), 'completed');
$adapter->reconcile($full->operationId());
native_refund_assert_payment($paymentId, 'refunded', '100', 'The refund was not booked again after the rollback');
native_refund_assert($store->marker($full->operationId()) === $marker, 'The second completion replaced the original booking');
native_refund_assert($transport->refundPosts === 2, 'Two refunds took ' . $transport->refundPosts . ' requests');
native_refund_assert(count(\Drupal::entityTypeManager()->getStorage('commerce_payment')->loadByProperties(['order_id' => $orderId])) === 1,
  'The refund created another payment');
native_refund_assert(count(native_refund_order($orderId)->getData('paymos_refund_notes', [])) === 1, 'The full refund duplicated the order note');
native_refund_assert(count(\Drupal::state()->get('system.test_mail_collector', [])) === $mails, 'The refund sent mail nobody configured');
print "PASS native refund: rollback and second completion\n";

// Commerce's own payment edit cannot book a refund that Paymos never sent.
[$guardOrderId, $guardPaymentId] = native_refund_paid_order($shop, $transport, $clients, 'guard');
$refused = FALSE;
try {
  native_refund_payment($guardPaymentId)->setRefundedAmount(new Price('100', 'USD'))->setState('refunded')->save();
}
catch (Throwable $e) {
  // SQL entity storage wraps the exception of the presave hook.
  for ($cause = $e; $cause !== NULL; $cause = $cause->getPrevious()) { $refused = $refused || $cause instanceof PaymentGatewayException; }
  if (!$refused) { throw $e; }
}
native_refund_assert($refused, 'A refund was booked past Paymos');
native_refund_assert_payment($guardPaymentId, 'completed', '0', 'The refused booking changed the payment');
print "PASS native refund: booking past Paymos is refused\n";

// An order whose total changed after the payment needs a person, not a refund.
$order = native_refund_order($guardOrderId);
$items = $order->getItems();
reset($items)->setUnitPrice(new Price('101', 'USD'), TRUE)->save();
$order->recalculateTotalPrice()->save();
native_refund_assert(native_refund_order($guardOrderId)->getTotalPrice()->equals(new Price('101', 'USD')), 'The fixture did not change the order total');
$reason = '';
try { $adapter->request($guardPaymentId, 'full', $token()); }
catch (RuntimeException $e) { $reason = $e->getMessage(); }
native_refund_assert($reason === 'refund_native_mapping_conflict', "The changed order was not refused as expected: '$reason'");
native_refund_assert($transport->refundPosts === 2, 'Money was sent for an order whose total changed');
print "PASS native refund: changed order total is refused\n";
