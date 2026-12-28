<?php

declare(strict_types=1);
namespace Drupal\commerce_paymos\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\PaymentOrderUpdaterInterface;
use Drupal\commerce_price\Price;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;

/** Database row locks and transactions remain authoritative if a lease expires. */
final class InvoiceStore implements PaymentStoreInterface {
  /** Key-value collection: replaced invoice id => order id (48-01). */
  private const PREVIOUS_INVOICES = 'commerce_paymos.previous_invoice';

  /** Late-payment monitoring cutoff for expired/underpaid invoices (14 days). */
  private const LATE_PAYMENT_WINDOW = 1209600;

  public function __construct(private Connection $db, private EntityTypeManagerInterface $entities,
    private LockBackendInterface $locks, private TimeInterface $time,
    private PaymentOrderUpdaterInterface $paymentOrderUpdater,
    private ?KeyValueFactoryInterface $keyValue = NULL) {}

  private function hasTable(string $table): bool {
    return !method_exists($this->db, 'schema') || $this->db->schema()->tableExists($table);
  }

  /** The database key-value backend shares the connection, so writes join the open transaction. */
  private function previousInvoices(): KeyValueStoreInterface {
    return ($this->keyValue ?? \Drupal::service('keyvalue'))->get(self::PREVIOUS_INVOICES);
  }

  public function synchronized(string $orderId, callable $action): mixed {
    $key = 'commerce_paymos:order:' . hash('sha256', $orderId);
    if (!$this->locks->acquire($key, 180.0)) { throw new PaymentBusyException('paymos_order_busy'); }
    try { return $action(); }
    finally { $this->locks->release($key); }
  }

  public function transaction(string $orderId, callable $action, bool $durable=FALSE): mixed {
    if ($durable && $this->db->inTransaction()) {
      // An enclosing transaction could roll back an intent after the POST took effect.
      throw new \RuntimeException('paymos_durable_intent_requires_root_transaction');
    }
    $transaction = $this->db->startTransaction();
    try {
      $id = $this->db->select('commerce_order','o')->fields('o',['order_id'])
        ->condition('order_id',$orderId)->forUpdate()->execute()->fetchField();
      if ($id === FALSE) { throw new \RuntimeException('paymos_order_missing'); }
      return $action();
    }
    catch (\Throwable $e) { $transaction->rollBack(); throw $e; }
    // Drupal commits on transaction-object destruction before control returns.
  }

  private function loadOrderReadOnly(string $orderId): OrderInterface {
    $storage = $this->entities->getStorage('commerce_order');
    if (method_exists($storage, 'loadUnchanged')) {
      $order = $storage->loadUnchanged($orderId);
    }
    else {
      $storage->resetCache([$orderId]);
      $order = $storage->load($orderId);
    }
    if (!$order instanceof OrderInterface) { throw new \RuntimeException('paymos_order_missing'); }
    return $order;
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

  private function withLockedOrder(string $orderId, callable $action): mixed {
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
    if (!$order instanceof OrderInterface) {
      if ($usedForUpdate) {
        $this->releaseOrderLock($storage, (int) $orderId);
      }
      throw new \RuntimeException('paymos_order_missing');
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

  public function snapshot(string $orderId): array {
    $order = $this->loadOrderReadOnly($orderId);
    $balance = $order->getBalance();
    if ($balance === NULL) { throw new \RuntimeException('paymos_order_has_no_total'); }
    $items = [];
    if (method_exists($order, 'getItems')) {
      $orderCurrency = $balance->getCurrencyCode();
      foreach ($order->getItems() as $item) {
        if (!is_object($item) || !method_exists($item, 'getUnitPrice')) {
          $items[] = ['title' => NULL, 'quantity' => NULL, 'unit_amount' => NULL];
          continue;
        }
        $unitPrice = $item->getUnitPrice();
        if ($unitPrice === NULL || !is_object($unitPrice) || !method_exists($unitPrice, 'getNumber')) {
          $items[] = ['title' => NULL, 'quantity' => NULL, 'unit_amount' => NULL];
          continue;
        }
        if (method_exists($unitPrice, 'getCurrencyCode') && $unitPrice->getCurrencyCode() !== $orderCurrency) {
          $items[] = ['title' => NULL, 'quantity' => NULL, 'unit_amount' => NULL];
          continue;
        }
        $rawQty = method_exists($item, 'getQuantity') ? $item->getQuantity() : NULL;
        $entry = [
          'title' => method_exists($item, 'getTitle') ? (string) ($item->getTitle() ?? '') : '',
          'quantity' => self::normalizeOrderQuantity($rawQty),
          'unit_amount' => (string) $unitPrice->getNumber(),
        ];
        if (method_exists($item, 'getPurchasedEntity')) {
          $purchased = $item->getPurchasedEntity();
          if (is_object($purchased)) {
            $product = method_exists($purchased, 'getProduct') ? $purchased->getProduct() : NULL;
            $description = self::extractItemDescription($purchased, is_object($product) ? $product : NULL);
            if ($description !== NULL) { $entry['description'] = $description; }
          }
        }
        $items[] = $entry;
      }
    }
    $gatewayField = $order->get('payment_gateway');
    $gatewayId = (string) ($gatewayField->target_id ?? '');
    $gatewayEntity = isset($gatewayField->entity) && is_object($gatewayField->entity) ? $gatewayField->entity : NULL;
    $activeEnvironment = $this->activeEnvironment($gatewayId);
    if ($activeEnvironment === '' && $gatewayEntity !== NULL) {
      $activeEnvironment = $this->extractGatewayEnvironment($gatewayEntity);
    }
    return ['order_id'=>(string)$order->id(), 'uuid'=>$order->uuid(),
      'gateway_id'=>$gatewayId,
      'active_environment'=>$activeEnvironment,
      'amount'=>$balance->getNumber(), 'currency'=>$balance->getCurrencyCode(),
      'paid'=>$order->isPaid(), 'cancelled'=>$order->getState()->getId()==='canceled',
      'items'=>$items];
  }

  /**
   * Resolve the active environment ('sandbox'|'live'|'') of a Commerce
   * PaymentGateway entity using EntityTypeManagerInterface. Fails closed ('')
   * when the gateway is missing, disabled, or misconfigured.
   */
  public function activeEnvironment(string $gatewayId): string {
    if ($gatewayId === '') {
      return '';
    }
    try {
      $storage = $this->entities->getStorage('commerce_payment_gateway');
      if (!is_object($storage)) {
        return '';
      }
      if (method_exists($storage, 'loadUnchanged')) {
        $gateway = $storage->loadUnchanged($gatewayId);
      }
      elseif (method_exists($storage, 'load')) {
        if (method_exists($storage, 'resetCache')) {
          $storage->resetCache([$gatewayId]);
        }
        $gateway = $storage->load($gatewayId);
      }
      else {
        return '';
      }
      return $this->extractGatewayEnvironment($gateway);
    }
    catch (\Throwable $e) {
      return '';
    }
  }

  private function extractGatewayEnvironment(mixed $gateway): string {
    if (!is_object($gateway)) {
      return '';
    }
    if (method_exists($gateway, 'status') && !$gateway->status()) {
      return '';
    }
    if (!method_exists($gateway, 'getPlugin')) {
      return '';
    }
    $plugin = $gateway->getPlugin();
    if (!is_object($plugin)) {
      return '';
    }
    if (method_exists($plugin, 'getEnvironment')) {
      return EnvironmentGuard::normalize($plugin->getEnvironment());
    }
    if (method_exists($plugin, 'getMode')) {
      $mode = strtolower(trim((string) $plugin->getMode()));
      if ($mode === 'live') {
        return EnvironmentGuard::LIVE;
      }
      if ($mode === 'test' || $mode === 'sandbox') {
        return EnvironmentGuard::SANDBOX;
      }
    }
    return '';
  }

  private static function normalizeOrderQuantity(mixed $rawQty): mixed {
    if (is_string($rawQty)) {
      $trimmed = trim($rawQty);
      if (preg_match('/\A0*([0-9]+)\.0+\z/', $trimmed, $m) === 1) {
        $digits = ltrim($m[1], '0');
        $digits = $digits === '' ? '0' : $digits;
        if (strlen($digits) < 10 || (strlen($digits) === 10 && strcmp($digits, '2147483647') <= 0)) {
          return (int) $digits;
        }
        return $digits;
      }
      return $trimmed;
    }
    return $rawQty;
  }

  private static function extractItemDescription(object $purchased, ?object $product): ?string {
    foreach ([$purchased, $product] as $entity) {
      if ($entity === NULL) { continue; }
      if (method_exists($entity, 'getDescription')) {
        $desc = $entity->getDescription();
        if (is_string($desc) && trim($desc) !== '') { return $desc; }
      }
      if (method_exists($entity, 'hasField')) {
        foreach (['field_description', 'body'] as $fieldName) {
          if (!$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) { continue; }
          $field = $entity->get($fieldName);
          $summary = isset($field->summary) && is_string($field->summary) ? $field->summary : '';
          if (trim($summary) !== '') { return $summary; }
          $value = isset($field->value) && is_string($field->value) ? $field->value : '';
          if (trim($value) !== '') { return $value; }
        }
      }
    }
    return NULL;
  }

  public function load(string $orderId): ?array {
    $data = $this->db->select('commerce_paymos_invoice','i')->fields('i',['data'])
      ->condition('order_id',$orderId)->execute()->fetchField();
    return $data === FALSE ? NULL : json_decode($data,TRUE,512,JSON_THROW_ON_ERROR);
  }

  public function byInvoice(string $invoiceId): ?array {
    if ($invoiceId === '') { return NULL; }
    $data = $this->db->select('commerce_paymos_invoice','i')->fields('i',['data'])
      ->condition('invoice_id',$invoiceId)->execute()->fetchField();
    if ($data === FALSE && $this->hasTable('commerce_paymos_invoice_history')) {
      $data = $this->db->select('commerce_paymos_invoice_history','i')->fields('i',['data'])
        ->condition('invoice_id',$invoiceId)->execute()->fetchField();
    }
    return $data === FALSE ? NULL : json_decode($data,TRUE,512,JSON_THROW_ON_ERROR);
  }

  public function byPreviousInvoice(string $invoiceId): ?array {
    if ($invoiceId === '') { return NULL; }
    $orderId = $this->previousInvoices()->get($invoiceId);
    if (!is_string($orderId) || $orderId === '') { return NULL; }
    $record = $this->load($orderId);
    return $record !== NULL && isset($record['history'][$invoiceId]) ? $record : NULL;
  }

  public function save(array $record): void {
    $this->db->merge('commerce_paymos_invoice')->key('order_id',$record['order_id'])->fields([
      'invoice_id'=>($record['invoice_id']??'') !== '' ? $record['invoice_id'] : NULL,
      'data'=>json_encode($record,JSON_THROW_ON_ERROR), 'credited'=>empty($record['credited'])?0:1,
      'updated'=>$this->time->getCurrentTime(),
    ])->execute();
    // The row is keyed by order and indexes only the current invoice; replaced
    // invoices stay reachable for their late notifications through this index.
    foreach (array_keys($record['history'] ?? []) as $invoiceId) {
      $this->previousInvoices()->setIfNotExists((string) $invoiceId, (string) $record['order_id']);
    }
  }

  public function isCommitted(string $eventId): bool {
    return (bool)$this->db->select('commerce_paymos_event','e')->fields('e',['event_id'])
      ->condition('event_id',$eventId)->execute()->fetchField();
  }

  public function saveHistory(array $record): void {
    if (empty($record['invoice_id'])) { throw new \InvalidArgumentException('paymos_history_requires_invoice'); }
    if (!$this->hasTable('commerce_paymos_invoice_history')) { return; }
    $this->db->merge('commerce_paymos_invoice_history')->key('invoice_id',$record['invoice_id'])->fields([
      'order_id'=>$record['order_id'], 'data'=>json_encode($record,JSON_THROW_ON_ERROR),
      'late_noted'=>empty($record['late_noted'])?0:1, 'status'=>$record['status'],
      'updated'=>$this->time->getCurrentTime(),
    ])->execute();
  }

  public function commitEvent(string $eventId): void {
    $this->db->merge('commerce_paymos_event')->key('event_id', $eventId)->fields([
      'committed' => $this->time->getCurrentTime(),
    ])->execute();
  }

  public function complete(array $record, array $invoice): void {
    $storage = $this->entities->getStorage('commerce_payment');
    $existing = $storage->loadByProperties(['remote_id'=>$record['invoice_id'], 'payment_gateway'=>$record['gateway_id']]);
    if ($existing) {
      $payment = reset($existing);
      if ((string)$payment->getOrderId() !== $record['order_id'] || $payment->getState()->getId() !== 'completed'
        || !AmountGuard::amountsEqual($payment->getAmount()->getNumber(),$record['amount'])
        || $payment->getAmount()->getCurrencyCode() !== $record['currency']
        || $payment->getPaymentGatewayMode() !== ($record['environment'] === 'sandbox' ? 'test' : 'live')) {
        throw new \RuntimeException('paymos_existing_native_payment_mismatch');
      }
    }
    else {
      $storage->create(['state'=>'completed', 'amount'=>new Price($record['amount'],$record['currency']),
        'payment_gateway'=>$record['gateway_id'], 'order_id'=>$record['order_id'],
        'payment_gateway_mode'=>$record['environment']==='sandbox'?'test':'live',
        'remote_id'=>$record['invoice_id'], 'remote_state'=>$invoice['status']])->save();
    }
    // Commerce otherwise defers total_paid and order placement until teardown,
    // outside the transaction containing this payment and the dedup receipt.
    $this->withLockedOrder($record['order_id'], function (OrderInterface $order): void {
      $this->paymentOrderUpdater->updateOrder($order, TRUE);
    });
  }

  public function note(string $orderId, string $code): void {
    $this->withLockedOrder($orderId, function (OrderInterface $order) use ($code): void {
      $notes = $order->getData('paymos_notes', []);
      $notes[] = ['code' => $code, 'time' => $this->time->getCurrentTime()];
      $order->setData('paymos_notes', $notes)->save();
    });
  }

  private static function rowField(object|array $row, string $field, mixed $default = NULL): mixed {
    if (is_array($row)) {
      return $row[$field] ?? $default;
    }
    return $row->$field ?? $default;
  }

  public function pending(int $since, int $limit): array {
    $limit = min(50, max(1, $limit));
    if (!$this->hasTable('commerce_paymos_invoice')) {
      return [];
    }
    $now = $this->time->getCurrentTime();
    $lateCutoff = max($since, $now - self::LATE_PAYMENT_WINDOW);
    $active = [];
    $lateWatch = [];

    $batchSize = max(50, $limit * 4);
    $offset = 0;
    $maxScan = 2000;
    while ($offset < $maxScan && count($active) < $limit) {
      $rows = $this->db->select('commerce_paymos_invoice', 'i')->fields('i', ['data', 'checked', 'updated'])
        ->condition('credited', 0)->condition('updated', $since, '>=')
        ->orderBy('checked')->orderBy('order_id')
        ->range($offset, $batchSize)->execute()->fetchAll();
      if (!$rows) {
        break;
      }
      foreach ($rows as $row) {
        $raw = (string) self::rowField($row, 'data', '');
        if ($raw === '') {
          continue;
        }
        $record = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
        $status = strtolower((string) ($record['status'] ?? ''));
        if ($status === 'cancelled') {
          continue;
        }
        $checked = (int) self::rowField($row, 'checked', 0);
        $updated = (int) self::rowField($row, 'updated', 0);
        if (in_array($status, ['expired', 'underpaid'], TRUE)) {
          if (!empty($record['late_noted']) || ($updated > 0 && $updated < $lateCutoff)) {
            continue;
          }
          $lateWatch[] = ['checked' => $checked, 'record' => $record];
        }
        else {
          $active[] = ['checked' => $checked, 'record' => $record];
        }
      }
      if (count($rows) < $batchSize) {
        break;
      }
      $offset += $batchSize;
    }

    if ($this->hasTable('commerce_paymos_invoice_history') && count($active) < $limit) {
      $historyRows = $this->db->select('commerce_paymos_invoice_history', 'i')
        ->fields('i', ['data', 'checked', 'updated'])
        ->condition('late_noted', 0)
        ->condition('status', ['expired', 'underpaid'], 'IN')
        ->condition('updated', $lateCutoff, '>=')
        ->orderBy('checked')->orderBy('invoice_id')
        ->range(0, $limit)->execute()->fetchAll();
      foreach ($historyRows as $row) {
        $raw = (string) self::rowField($row, 'data', '');
        if ($raw === '') {
          continue;
        }
        $record = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
        if (!empty($record['late_noted'])) {
          continue;
        }
        $lateWatch[] = ['checked' => (int) self::rowField($row, 'checked', 0), 'record' => $record];
      }
    }

    usort($active, static fn($a, $b) => $a['checked'] <=> $b['checked']);
    usort($lateWatch, static fn($a, $b) => $a['checked'] <=> $b['checked']);
    $merged = array_slice(array_merge($active, $lateWatch), 0, $limit);
    return array_map(static fn($item) => $item['record'], $merged);
  }

  public function markChecked(string $orderId, string $invoiceId = ''): void {
    // Never write back a stale JSON record over a concurrent callback's credit.
    $query = $this->db->update('commerce_paymos_invoice')->fields(['checked'=>$this->time->getCurrentTime()])
      ->condition('order_id',$orderId);
    if ($invoiceId !== '') { $query->condition('invoice_id',$invoiceId); }
    $query->execute();
    if ($invoiceId !== '' && $this->hasTable('commerce_paymos_invoice_history')) {
      $this->db->update('commerce_paymos_invoice_history')->fields(['checked'=>$this->time->getCurrentTime()])
        ->condition('order_id',$orderId)->condition('invoice_id',$invoiceId)->execute();
    }
  }
}
