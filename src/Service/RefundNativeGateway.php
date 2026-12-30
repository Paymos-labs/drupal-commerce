<?php

declare(strict_types=1);
namespace Drupal\commerce_paymos\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\PaymentOrderUpdaterInterface;
use Drupal\commerce_price\Price;
use Paymos\Plugin\{AmountGuard, NativeProjectionResult, RefundIntent, RefundStates, VerifiedRefund};

/** Commerce payment mutations only; no gateway cash call or order placement. */
final class RefundNativeGateway {
  private $entities;
  private $invoices;
  private $db;
  private $store;
  private $paymentOrderUpdater;
  private static $paymentWrites;

  public function __construct($entities, PaymentStoreInterface $invoices, $database, RefundIntentStore $store,
    ?PaymentOrderUpdaterInterface $paymentOrderUpdater = NULL) {
    $this->entities = $entities;
    $this->invoices = $invoices;
    $this->db = $database;
    $this->store = $store;
    $this->paymentOrderUpdater = $paymentOrderUpdater;
  }

  public static function isWritingPayment(PaymentInterface $payment): bool {
    return self::$paymentWrites !== NULL && self::$paymentWrites->offsetExists($payment);
  }

  private function loadOrderReadOnly($orderId) {
    $orderStorage = $this->entities->getStorage('commerce_order');
    if (method_exists($orderStorage, 'loadUnchanged')) {
      return $orderStorage->loadUnchanged($orderId);
    }
    $orderStorage->resetCache([$orderId]);
    return $orderStorage->load($orderId);
  }

  private static function isOrderLockException(\Throwable $e): bool {
    for ($cur = $e; $cur !== NULL; $cur = $cur->getPrevious()) {
      if (is_a($cur, 'Drupal\\commerce_order\\Exception\\OrderLockedSaveException')
        || is_a($cur, 'Drupal\\commerce_order\\Exception\\OrderVersionMismatchException')
        || is_a($cur, 'Drupal\\Core\\Lock\\LockAcquiringException')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function releaseOrderLock(object $storage, int $orderId): void {
    try {
      if (method_exists($storage, 'releaseLock')) {
        $storage->releaseLock($orderId);
      }
      elseif (method_exists($storage, 'releaseUpdateLock')) {
        $storage->releaseUpdateLock($orderId);
      }
    }
    catch (\Throwable $ignored) {}
  }

  private function withLockedOrder($orderId, callable $action) {
    $storage = $this->entities->getStorage('commerce_order');
    $usedForUpdate = FALSE;
    try {
      if (method_exists($storage, 'loadForUpdate')) {
        $order = $storage->loadForUpdate((int) $orderId);
        $usedForUpdate = TRUE;
      }
      else {
        $order = $this->loadOrderReadOnly($orderId);
      }
    }
    catch (\Throwable $e) {
      if (self::isOrderLockException($e)) {
        throw new PaymentBusyException('paymos_order_locked', 0, $e);
      }
      throw $e;
    }
    if (!$order) {
      if ($usedForUpdate) {
        $this->releaseOrderLock($storage, (int) $orderId);
      }
      throw new \RuntimeException('refund_native_mapping_conflict');
    }
    if (method_exists($order, 'setRefreshState')) {
      $skip = defined(OrderInterface::class . '::REFRESH_SKIP') ? OrderInterface::REFRESH_SKIP : 1;
      $order->setRefreshState($skip);
    }
    try {
      return $action($order);
    }
    catch (\Throwable $e) {
      if (self::isOrderLockException($e)) {
        throw new PaymentBusyException('paymos_order_locked', 0, $e);
      }
      throw $e;
    }
    finally {
      if ($usedForUpdate) {
        $this->releaseOrderLock($storage, (int) $orderId);
      }
    }
  }

  private function saveRefundedPayment(PaymentInterface $payment, Price $amount, string $state): void {
    // Scope permission to this object so nested saves cannot authorize another payment.
    if (self::$paymentWrites === NULL) { self::$paymentWrites = new \SplObjectStorage(); }
    $depth = self::$paymentWrites->offsetExists($payment) ? self::$paymentWrites[$payment] : 0;
    self::$paymentWrites[$payment] = $depth + 1;
    try {
      $this->withLockedOrder($payment->getOrderId(), function ($order) use ($payment, $amount, $state): void {
        $payment->setRefundedAmount($amount);
        $payment->setState($state);
        $payment->save();
        if ($this->paymentOrderUpdater !== NULL) {
          // Synchronously update order total_paid inside the SQL transaction & lock.
          $this->paymentOrderUpdater->updateOrder($order, TRUE);
        }
      });
    }
    finally {
      if ($depth) { self::$paymentWrites[$payment] = $depth; }
      else { self::$paymentWrites->offsetUnset($payment); }
    }
  }

  public function payment(string $key) {
    $storage = $this->entities->getStorage('commerce_payment'); $storage->resetCache([$key]);
    $payment = $storage->load($key);
    if (!$payment) { throw new \RuntimeException('refund_payment_missing'); }
    return $payment;
  }
  public function candidates(): array {
    $storage = $this->entities->getStorage('commerce_payment');
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition('state','completed')->sort('payment_id','DESC')->range(0,100)->execute();
    $payments = [];
    foreach ($storage->loadMultiple($ids) as $payment) {
      if ($payment->getPaymentGateway() && $payment->getPaymentGateway()->getPluginId() === 'paymos') { $payments[] = $payment; }
    }
    return $payments;
  }

  public function assertStorage(): void {
    foreach (['commerce_payment','commerce_order'] as $type) {
      if (!$this->entities->getStorage($type) instanceof \Drupal\Core\Entity\Sql\SqlContentEntityStorage) {
        throw new \RuntimeException('refund_native_sql_storage_required');
      }
    }
    $driver = $this->db->driver();
    if (!in_array($driver,['mysql','pgsql'],TRUE)) { throw new \RuntimeException('refund_database_unsupported'); }
    foreach (['commerce_paymos_refund','commerce_paymos_refund_projection','commerce_paymos_refund_lock'] as $table) {
      if (!$this->db->schema()->tableExists($table)) { throw new \RuntimeException('refund_schema_upgrade_required'); }
    }
    if ($driver === 'mysql') {
      foreach (['commerce_payment','commerce_order','commerce_paymos_invoice','commerce_paymos_refund','commerce_paymos_refund_projection','commerce_paymos_refund_lock'] as $table) {
        $name = $this->db->getPrefix() . $table;
        $engine = $this->db->query('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table', [':table'=>$name])->fetchField();
        if (strtolower((string)$engine) !== 'innodb') { throw new \RuntimeException('refund_transactional_storage_required'); }
      }
    }
  }

  public function snapshot(string $key, bool $refunded = FALSE): array {
    $payment = $this->payment($key); $record = $this->invoices->byInvoice((string)$payment->getRemoteId());
    $order = $this->loadOrderReadOnly($payment->getOrderId());
    $amount = $payment->getAmount(); $paidBack = $payment->getRefundedAmount();
    $gateway = $payment->getPaymentGateway();
    $matches = $this->entities->getStorage('commerce_payment')->loadByProperties(['order_id'=>$payment->getOrderId()]);
    if (!$record || !$order || !$gateway || $gateway->getPluginId() !== 'paymos' || count($matches) !== 1
      || empty($record['credited']) || !empty($record['review']) || (string)$order->id() !== $record['order_id']
      || (string)$gateway->id() !== $record['gateway_id'] || (string)$payment->getRemoteId() !== $record['invoice_id']
      || $payment->getPaymentGatewayMode() !== ($record['environment'] === 'sandbox' ? 'test' : 'live')
      || !$amount || !$paidBack || $amount->getCurrencyCode() !== $record['currency']
      || $paidBack->getCurrencyCode() !== $amount->getCurrencyCode()
      || !AmountGuard::amountsEqual($amount->getNumber(),$record['amount'])
      || !$order->getTotalPrice() || !AmountGuard::amountsEqual($order->getTotalPrice()->getNumber(),$record['amount'])
      || $order->getTotalPrice()->getCurrencyCode() !== $record['currency']
      || $payment->getState()->getId() !== ($refunded ? 'refunded' : 'completed')
      || !AmountGuard::amountsEqual($paidBack->getNumber(),$refunded ? $amount->getNumber() : '0')
      || (!$refunded && !$order->isPaid())) { throw new \RuntimeException('refund_native_mapping_conflict'); }
    $currency = $this->entities->getStorage('commerce_currency')->load($amount->getCurrencyCode());
    if (!$currency) { throw new \RuntimeException('refund_native_currency_missing'); }
    return ['payment_uuid'=>$payment->uuid(),'order_id'=>(string)$order->id(),'order_uuid'=>$order->uuid(),
      'gateway_id'=>(string)$gateway->id(),'invoice_id'=>$record['invoice_id'],'project_id'=>$record['project_id'],
      'environment'=>$record['environment'],'amount'=>$amount->getNumber(),'currency'=>$amount->getCurrencyCode(),
      'amount_minor'=>self::minor($amount->getNumber(),(int)$currency->getFractionDigits()),
      'notify'=>FALSE,'restock'=>FALSE];
  }

  public static function minor(string $amount, int $digits): string {
    $amount = AmountGuard::normalizeDecimal($amount);
    if ($digits < 0 || $digits > 18 || !preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$amount)) { throw new \RuntimeException('refund_native_amount_invalid'); }
    $parts = explode('.',$amount); $fraction = $parts[1] ?? '';
    if (strlen($fraction) > $digits) { throw new \RuntimeException('refund_native_precision_changed'); }
    $minor = ltrim($parts[0] . str_pad($fraction,$digits,'0'),'0');
    if ($minor === '') { throw new \RuntimeException('refund_native_amount_zero'); }
    return $minor;
  }

  public function findPaymentForInvoice(string $invoiceId): ?string {
    $payments = $this->entities->getStorage('commerce_payment')->loadByProperties(['remote_id'=>$invoiceId]);
    $matches = [];
    foreach ($payments as $payment) {
      if (!method_exists($payment, 'getRemoteId') || (string)$payment->getRemoteId() === $invoiceId) {
        $matches[] = $payment;
      }
    }
    if (count($matches) === 0) { return NULL; }
    if (count($matches) !== 1) { throw new \RuntimeException('refund_native_mapping_conflict'); }
    $payment = reset($matches); return (string)$payment->id();
  }
  public function paymentForInvoice(string $invoiceId): string {
    $key = $this->findPaymentForInvoice($invoiceId);
    if ($key === NULL) { throw new \RuntimeException('refund_native_mapping_conflict'); }
    return $key;
  }
  public function mapping(string $key): array {
    $payment = $this->payment($key); $record = $this->invoices->byInvoice((string)$payment->getRemoteId());
    $gateway = $payment->getPaymentGateway();
    if (!$record || empty($record['credited']) || (string)$payment->getOrderId() !== $record['order_id']
      || (string)$payment->getPaymentGatewayId() !== $record['gateway_id']
      || !$gateway || $gateway->getPluginId() !== 'paymos'
      || $payment->getPaymentGatewayMode() !== ($record['environment'] === 'sandbox' ? 'test' : 'live')) {
      throw new \RuntimeException('refund_native_mapping_conflict');
    }
    return $record;
  }

  public function inspect(RefundIntent $intent): NativeProjectionResult {
    $marker = $this->store->marker($intent->operationId());
    try {
      $refunded = $marker !== NULL && !empty($marker['active']) && $intent->mode() === RefundStates::FULL;
      if ($marker !== NULL && $intent->mode() === RefundStates::OVERPAYMENT) {
        foreach ($this->store->forPayment($intent->paymentKey()) as $other) {
          $full = $other->mode() === RefundStates::FULL ? $this->store->marker($other->operationId()) : NULL;
          if ($full !== NULL && !empty($full['active'])) { $refunded = TRUE; }
        }
      }
      $snapshot = $this->snapshot($intent->paymentKey(),$refunded);
      if ($snapshot !== $intent->toArray()['native_snapshot']) { throw new \RuntimeException('refund_native_snapshot_changed'); }
      if ($marker === NULL) { return new NativeProjectionResult(NativeProjectionResult::ABSENT,$intent->mode()); }
      if ($marker['payment_key'] !== $intent->paymentKey() || $marker['withdrawal_id'] !== $intent->withdrawalId()
        || $marker['snapshot'] !== $snapshot || $marker['mode'] !== $intent->mode()) { throw new \RuntimeException('refund_native_marker_conflict'); }
      if ($intent->mode() === RefundStates::OVERPAYMENT) {
        $order = $this->loadOrderReadOnly($snapshot['order_id']);
        if (!$order) { throw new \RuntimeException('refund_native_mapping_conflict'); }
        $notes = $order->getData('paymos_refund_notes',[]);
        if (!isset($notes[$intent->operationId()]) || $notes[$intent->operationId()] !== $marker['note']) {
          throw new \RuntimeException('refund_native_note_changed');
        }
      }
      return NativeProjectionResult::fromStorage($marker['result']);
    }
    catch (\RuntimeException $e) { return new NativeProjectionResult(NativeProjectionResult::AMBIGUOUS,$intent->mode(),NULL,NULL,NULL,NULL,NULL,$e->getMessage()); }
  }

  public function apply(RefundIntent $intent, VerifiedRefund $refund): NativeProjectionResult {
    $found = $this->inspect($intent);
    if ($found->kind() !== NativeProjectionResult::ABSENT) { return $found; }
    $snapshot = $this->snapshot($intent->paymentKey()); $payment = $this->payment($intent->paymentKey());
    $marker = ['payment_key'=>$intent->paymentKey(),'withdrawal_id'=>$refund->withdrawalId(),
      'mode'=>$intent->mode(),'snapshot'=>$snapshot,'active'=>TRUE];
    if ($intent->mode() === RefundStates::FULL) {
      $this->saveRefundedPayment($payment,new Price($snapshot['amount'],$snapshot['currency']),'refunded');
      $result = new NativeProjectionResult(NativeProjectionResult::EXACT_MATCH,$intent->mode(),$intent->paymentKey(),$snapshot['amount_minor'],$snapshot['currency']);
    }
    else {
      $marker['note'] = ['code'=>'paymos_overpayment_refund','withdrawal_id'=>$refund->withdrawalId(),
        'amount'=>$refund->principalDecimal(),'asset'=>$refund->currency() . '/' . $refund->network(),'status'=>$refund->status()];
      $this->withLockedOrder($snapshot['order_id'], static function ($order) use ($intent, $marker): void {
        $notes = $order->getData('paymos_refund_notes', []);
        $notes[$intent->operationId()] = $marker['note'];
        $order->setData('paymos_refund_notes', $notes)->save();
      });
      $result = new NativeProjectionResult(NativeProjectionResult::EXACT_MATCH,$intent->mode(),$intent->operationId(),NULL,NULL,$refund->principalDecimal(),$refund->currency() . '/' . $refund->network());
    }
    $marker['result'] = $result->toArray(); $this->store->saveMarker($intent,$marker);
    return $result;
  }

  /** Rewind only a projection still wholly owned by this operation. */
  public function sync(RefundIntent $intent): void {
    $marker = $this->store->marker($intent->operationId()); $refund = $intent->observation();
    if ($marker === NULL || $refund === NULL) { return; }
    if ($intent->mode() === RefundStates::OVERPAYMENT) {
      // Later full operations own the financial state; an old cash note cannot undo it.
      $this->withLockedOrder($marker['snapshot']['order_id'], function ($order) use ($intent, $refund, &$marker): void {
        $notes = $order->getData('paymos_refund_notes', []);
        if (($notes[$intent->operationId()] ?? NULL) !== $marker['note']) {
          throw new \RuntimeException('refund_native_note_changed');
        }
        $marker['note']['status'] = $refund->status();
        $notes[$intent->operationId()] = $marker['note'];
        $order->setData('paymos_refund_notes', $notes)->save();
      });
      $this->store->saveMarker($intent,$marker);
      return;
    }
    $completed = $refund->status() === 'completed';
    if ($completed === $marker['active']) { return; }
    if ($this->inspect($intent)->kind() !== NativeProjectionResult::EXACT_MATCH) { throw new \RuntimeException('refund_native_rewind_ambiguous'); }
    $payment = $this->payment($intent->paymentKey());
    $this->saveRefundedPayment($payment,new Price($completed ? $marker['snapshot']['amount'] : '0',$marker['snapshot']['currency']),$completed ? 'refunded' : 'completed');
    $marker['active'] = $completed; $this->store->saveMarker($intent,$marker);
  }
  public function observeExternal(string $key, VerifiedRefund $refund): void {
    $id = 'external-' . sha1($refund->withdrawalId()); $old = $this->store->marker($id);
    $marker = ['payment_key'=>$key,'observation'=>$refund->toArray(),'review_reason'=>NULL,
      'projection_state'=>$refund->status() === 'completed' ? RefundStates::PROJECTION_APPLIED : RefundStates::PROJECTION_PENDING];
    if ($old !== NULL) {
      $pin = VerifiedRefund::fromStorage($old['observation']);
      if ($pin->invoiceId() !== $refund->invoiceId() || $pin->projectId() !== $refund->projectId()
        || $pin->environment() !== $refund->environment() || $pin->mode() !== $refund->mode()
        || $pin->externalOrderId() !== $refund->externalOrderId() || !AmountGuard::amountsEqual($pin->principalDecimal(),$refund->principalDecimal())
        || $pin->currency() !== $refund->currency() || $pin->network() !== $refund->network() || !\Paymos\Plugin\RefundRecipientIdentity::same($pin, $refund)) {
        throw new \RuntimeException('refund_binding_conflict');
      }
    }
    if ($refund->mode() === RefundStates::FULL) {
      $marker['review_reason'] = 'refund_unbound_full_without_draft'; $marker['projection_state'] = RefundStates::NATIVE_REVIEW;
    }
    else {
      $mapping = $this->mapping($key);
      $this->withLockedOrder($mapping['order_id'], static function ($order) use ($id, $old, $refund, &$marker): void {
        $notes = $order->getData('paymos_refund_notes', []);
        if ($old !== NULL && isset($old['note']) && ($notes[$id] ?? NULL) !== $old['note']) {
          throw new \RuntimeException('refund_native_note_changed');
        }
        if ($old !== NULL && isset($old['note']) && $refund->status() !== 'completed') {
          $marker['review_reason'] = 'cash_rewound';
          $marker['projection_state'] = RefundStates::NATIVE_REVIEW;
        }
        $marker['note'] = ['code'=>'paymos_overpayment_refund','withdrawal_id'=>$refund->withdrawalId(),
          'amount'=>$refund->principalDecimal(),'asset'=>$refund->currency() . '/' . $refund->network(),'status'=>$refund->status()];
        if ($refund->status() === 'completed' || ($old !== NULL && isset($old['note']))) {
          $notes[$id] = $marker['note'];
          $order->setData('paymos_refund_notes', $notes)->save();
        }
        else {
          unset($marker['note']);
        }
      });
    }
    $this->store->saveExternal($key,$refund,$marker);
  }
}
