<?php

declare(strict_types=1);

namespace Drupal\commerce_paymos\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/** Prevents removal of the only receiver for unresolved invoices or live refunds. */
final class UninstallValidator implements ModuleUninstallValidatorInterface {
  use StringTranslationTrait;

  /** Uncreated checkout intents older than 24 hours are treated as abandoned carts. */
  private const STALE_DRAFT_AGE = 86400;

  private $database;
  private $entities;
  private $time;

  public function __construct(Connection $database, ?EntityTypeManagerInterface $entities = NULL, ?TimeInterface $time = NULL) {
    $this->database = $database;
    $this->entities = $entities;
    $this->time = $time;
  }

  public function validate($module): array {
    if ($module !== 'commerce_paymos') {
      return [];
    }
    $schema = $this->database->schema();
    if ($schema->tableExists('commerce_paymos_refund')) {
      $rows = $this->database->select('commerce_paymos_refund', 'r')->fields('r', ['data'])->execute();
      foreach ($rows as $row) {
        $raw = is_array($row) ? ($row['data'] ?? '') : ($row->data ?? '');
        $data = json_decode((string) $raw, TRUE, 512, JSON_THROW_ON_ERROR);
        if (RefundIntentStore::isUnresolvedIntentData($data)) {
          return [(string) $this->t('Cannot uninstall Paymos while unresolved refund records exist in the database')];
        }
      }
    }
    if ($schema->tableExists('commerce_paymos_refund_projection')) {
      $rows = $this->database->select('commerce_paymos_refund_projection', 'p')->fields('p', ['data'])
        ->condition('external', 1)->execute();
      foreach ($rows as $row) {
        $raw = is_array($row) ? ($row['data'] ?? '') : ($row->data ?? '');
        $data = json_decode((string) $raw, TRUE, 512, JSON_THROW_ON_ERROR);
        if (RefundIntentStore::isUnresolvedExternalData($data)) {
          return [(string) $this->t('Cannot uninstall Paymos while unresolved refund records exist in the database')];
        }
      }
    }
    if (!$schema->tableExists('commerce_paymos_invoice')) {
      return [];
    }
    $now = $this->time ? $this->time->getCurrentTime() : time();
    $rows = $this->database->select('commerce_paymos_invoice', 'i')
      ->fields('i', ['order_id', 'invoice_id', 'data', 'updated'])
      ->condition('credited', 0)->execute();
    foreach ($rows as $row) {
      $raw = is_array($row) ? ($row['data'] ?? '') : ($row->data ?? '');
      $record = json_decode((string) $raw, TRUE, 512, JSON_THROW_ON_ERROR);
      if (in_array($record['status'] ?? '', ['expired', 'underpaid', 'cancelled'], TRUE)) {
        continue;
      }
      $rowInvoiceId = is_array($row) ? ($row['invoice_id'] ?? '') : ($row->invoice_id ?? '');
      $isUncreated = ($record['invoice_id'] ?? '') === '' && ($rowInvoiceId === '' || $rowInvoiceId === NULL);
      if ($isUncreated) {
        $updated = (int) (is_array($row) ? ($row['updated'] ?? 0) : ($row->updated ?? 0));
        if ($updated > 0 && ($now - $updated) > self::STALE_DRAFT_AGE) {
          continue;
        }
        if ($this->entities !== NULL) {
          $orderId = (string) ($record['order_id'] ?? (is_array($row) ? ($row['order_id'] ?? '') : ($row->order_id ?? '')));
          if ($this->isUncreatedDraftOrderSafeToIgnore($orderId)) {
            continue;
          }
        }
      }
      return [(string) $this->t('Finish pending Paymos payments before uninstalling this module')];
    }
    return [];
  }

  private function isUncreatedDraftOrderSafeToIgnore(string $orderId): bool {
    if ($orderId === '') {
      return TRUE;
    }
    try {
      $storage = $this->entities->getStorage('commerce_order');
      $order = method_exists($storage, 'loadUnchanged') ? $storage->loadUnchanged($orderId) : $storage->load($orderId);
      if (!$order) {
        return TRUE;
      }
      if (method_exists($order, 'isPaid') && $order->isPaid()) {
        return TRUE;
      }
      $stateId = $order->getState()->getId();
      return in_array($stateId, ['canceled', 'completed'], TRUE);
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }
}
