<?php

declare(strict_types=1);
namespace Drupal\commerce_paymos\Service;

use Psr\Log\LoggerInterface;

final class Reconciler {
  private $store;
  private $processor;
  private $logger;
  private $refunds;
  public function __construct(PaymentStoreInterface $store, PaymentProcessor $processor,
    LoggerInterface $logger, ?RefundAdapter $refunds = NULL) {
    $this->store = $store; $this->processor = $processor; $this->logger = $logger; $this->refunds = $refunds;
  }
  public function run(int $limit=10): int {
    $checked = 0;
    try {
      $pending = $this->store->pending(0, min(50, max(1, $limit)));
    }
    catch (\Throwable $e) {
      $this->logger->warning('Paymos invoice reconciliation queue could not be loaded.');
      $pending = [];
    }
    foreach ($pending as $record) {
      if (strtolower((string) ($record['status'] ?? '')) === 'cancelled') {
        continue;
      }
      try {
        // Rotate the queue even for awaiting_client, errors and missing bindings.
        // Older unresolved invoices must not disappear after a day of downtime.
        $this->store->markChecked($record['order_id'], $record['invoice_id'] ?? '');
        $this->processor->reconcile($record);
        $checked++;
      }
      catch (\Throwable $e) {
        // Do not log credentials, request bodies, or exception text from a remote API.
        $this->logger->warning('Paymos reconciliation failed for an unresolved invoice.');
      }
    }
    if ($this->refunds !== NULL) {
      try {
        $checked += $this->refunds->run();
      }
      catch (\Throwable $e) {
        $this->logger->warning('Paymos refund reconciliation failed.');
      }
    }
    return $checked;
  }
}
