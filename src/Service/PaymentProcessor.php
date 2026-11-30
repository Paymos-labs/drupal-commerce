<?php

declare(strict_types=1);
namespace Drupal\commerce_paymos\Service;

use Paymos\Exception\{DuplicateEventException, EventInProgressException, SignatureMismatchException, TimestampSkewException};
use Paymos\Plugin\{AmountGuard, InvoiceReverseVerifier, StatusMapper};
use Paymos\Webhook\{MultiEnvironmentWebhookVerifier, WebhookEvent};

/** No native payment mutation outside the order transaction and SDK guards. */
final class PaymentProcessor {
  private $store;
  private $clients;
  private $events;
  private $refunds;
  public function __construct(PaymentStoreInterface $store, ClientFactoryInterface $clients,
    EventReservationInterface $events, ?RefundAdapter $refunds = NULL) {
    $this->store = $store; $this->clients = $clients; $this->events = $events; $this->refunds = $refunds;
  }

  public static function responseBody(int $status): string {
    return match ($status) {
      200 => 'OK',
      400 => 'Invalid request',
      401 => 'Unauthorized',
      413 => 'Payload too large',
      default => 'Retry',
    };
  }

  public function handle(string $body, string $signature, ?int $now = NULL): int {
    try {
      $secrets = [];
      foreach (['sandbox', 'live'] as $environment) {
        $secrets[$environment] = $this->clients->configuration($environment)['webhook_secret'];
      }
      $match = (new MultiEnvironmentWebhookVerifier($secrets, $this->events))->process($signature, $body, $now);
      $event = $match->event();
      if (str_starts_with(strtolower($event->type()), 'withdrawal.') && $this->refunds !== NULL) {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        if (!empty($data['invoice_id'])) { $this->refunds->callback($data, $match->environment()); }
        if ($event->id() !== '' && !$this->store->isCommitted($event->id())) {
          $this->store->commitEvent($event->id());
        }
        return 200;
      }
      if (!$event->isInvoiceEvent()) { return 200; }
      $record = $this->store->byInvoice($event->invoiceId()) ?? $this->store->byPreviousInvoice($event->invoiceId());
      if ($record === NULL) { return 409; } // A callback may beat the create response.
      return $this->apply($record, $match->environment(), $event);
    }
    catch (DuplicateEventException $e) { return 200; }
    catch (SignatureMismatchException|TimestampSkewException $e) { return 401; }
    catch (EventInProgressException|PaymentBusyException $e) { return 409; }
    catch (\InvalidArgumentException|\JsonException $e) { return 400; }
    catch (\RuntimeException $e) {
      if (str_starts_with($e->getMessage(), 'Webhook ')) { return 400; }
      return 500;
    }
    catch (\Throwable $e) { return 500; }
    finally { $this->events->releaseAll(); }
  }

  /** Reconciliation starts with trusted API evidence, never a forged webhook signature. */
  public function reconcile(array $record): bool {
    $config = $this->clients->configuration($record['environment']);
    if ($config['project_id'] !== $record['project_id'] || empty($record['invoice_id'])) { return FALSE; }
    $results = (new \Paymos\Plugin\InvoiceReconciler($this->clients->create($record['environment'])))
      ->reconcile([$record['invoice_id']]);
    if (!$results || $results[0]->invoiceId() !== $record['invoice_id']) { return FALSE; }
    $invoice = $results[0]->invoice();
    $status = $results[0]->status();
    if ($status === '' || $status === 'awaiting_client') { return FALSE; }
    $type = 'invoice.' . $status;
    if (!empty($invoice['paid_late_at']) && empty($record['late_noted'])) { $type = 'invoice.paid_late'; }
    $event = new WebhookEvent(['event_id'=>'reconcile_' . hash('sha256',$record['invoice_id'] . ':' . $type),
      'event_type'=>$type, 'version'=>1, 'data'=>$invoice]);
    // apply() performs the same order lock, reverse verification and amount checks.
    return $this->apply($record, $record['environment'], $event, TRUE) === 200;
  }

  private function expectedBinding(array $record, string $environment): array {
    return [
      'invoice_id' => (string) ($record['invoice_id'] ?? ''),
      'project_id' => (string) ($record['project_id'] ?? ''),
      'external_order_id' => (string) ($record['external_order_id'] ?? ''),
      'amount' => (string) ($record['amount'] ?? ''),
      'currency' => (string) ($record['currency'] ?? ''),
      'environment' => (string) ($record['environment'] ?? $environment),
    ];
  }

  private function apply(array $known, string $environment, WebhookEvent $event, bool $reconcile = FALSE): int {
    return $this->store->synchronized($known['order_id'], function () use ($known, $environment, $event, $reconcile): int {
      $current = $this->store->load($known['order_id']);
      $historicalRecord = $this->store->byInvoice($event->invoiceId());
      if ($current !== NULL && ($current['invoice_id'] ?? '') !== $event->invoiceId()
        && (isset($current['history'][$event->invoiceId()])
          || ($historicalRecord !== NULL && ($historicalRecord['invoice_id'] ?? '') === $event->invoiceId()))) {
        return $this->applyPrevious($known['order_id'], $current, $historicalRecord, $environment, $event);
      }
      $record = $current;
      if ($record === NULL || ($record['invoice_id'] ?? '') !== $event->invoiceId()
        || $record['environment'] !== $environment || $record['project_id'] !== $event->projectId()
        || $record['external_order_id'] !== $event->externalOrderId()) { return 409; }
      $action = StatusMapper::invoiceAction($event->type(), $event->status());
      $late = $action === StatusMapper::ACTION_NOTE_PAID_LATE;
      $committed = $this->store->isCommitted($event->id());
      // Old versions committed synthetic paid events even when no native payment existed.
      if ($committed && !($reconcile && !empty($record['review']) && empty($record['credited'])
        && $action === StatusMapper::ACTION_PAYMENT_COMPLETE)) { return 200; }

      $requiresVerifyAction = in_array($action, [
        StatusMapper::ACTION_PAYMENT_COMPLETE,
        StatusMapper::ACTION_FAIL_ORDER,
        StatusMapper::ACTION_CANCEL_ORDER,
        StatusMapper::ACTION_NOTE_PAID_LATE,
      ], TRUE);
      $canShortCircuit = !empty($record['credited'])
        || (!empty($record['review']) && in_array($record['status'], ['paid', 'paid_over'], TRUE)
          && !$late && $action !== StatusMapper::ACTION_PAYMENT_COMPLETE)
        || (!$late && in_array($record['status'], ['underpaid', 'expired', 'cancelled'], TRUE));

      $verifiedExpected = NULL;
      $verifiedInvoice = $event->toArray()['data'];
      if (!$canShortCircuit && $requiresVerifyAction) {
        // Perform outbound HTTPS reverse verification BEFORE opening any SQL transaction.
        $config = $this->clients->configuration($environment);
        if ($config['project_id'] !== $record['project_id']) { return 409; }
        $verifiedExpected = $this->expectedBinding($record, $environment);
        $result = (new InvoiceReverseVerifier($this->clients->create($environment)))->verify($event, $verifiedExpected);
        if (!$result->isVerified()) { return 409; }
        $verifiedInvoice = $result->invoice();
      }

      return $this->store->transaction($known['order_id'], function () use ($known, $environment, $event, $reconcile, $action, $late, $requiresVerifyAction, $verifiedExpected, $verifiedInvoice): int {
        $record = $this->store->load($known['order_id']);
        if ($record === NULL || ($record['invoice_id'] ?? '') !== $event->invoiceId()
          || $record['environment'] !== $environment || $record['project_id'] !== $event->projectId()
          || $record['external_order_id'] !== $event->externalOrderId()) { return 409; }
        $committed = $this->store->isCommitted($event->id());
        if ($committed && !($reconcile && !empty($record['review']) && empty($record['credited'])
          && $action === StatusMapper::ACTION_PAYMENT_COMPLETE)) { return 200; }
        if (!empty($record['credited'])) {
          if (!$committed) { $this->store->commitEvent($event->id()); }
          return 200;
        }
        if (!empty($record['review']) && in_array($record['status'], ['paid', 'paid_over'], TRUE)
          && !$late && $action !== StatusMapper::ACTION_PAYMENT_COMPLETE) { return 200; }
        if (!$late && in_array($record['status'], ['underpaid', 'expired', 'cancelled'], TRUE)) {
          if (!$committed) { $this->store->commitEvent($event->id()); }
          return 200;
        }
        if ($requiresVerifyAction) {
          if ($verifiedExpected === NULL || $this->expectedBinding($record, $environment) !== $verifiedExpected) {
            return 409;
          }
        }
        $order = $this->store->snapshot($record['order_id']);
        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
          $safe = !$order['paid'] && !$order['cancelled'] && $order['gateway_id'] === $record['gateway_id']
            && AmountGuard::isSafeToComplete($record['amount'], $record['currency'], $order['amount'],
              $order['currency'], $event->orderAmount(), $event->orderCurrency());
          if (!$safe) {
            if (empty($record['review'])) { $this->store->note($record['order_id'], 'paymos_manual_review'); }
            $record['review'] = TRUE;
          }
          else {
            $this->store->complete($record, $verifiedInvoice);
            $record['credited'] = TRUE;
            $record['review'] = FALSE;
          }
        }
        elseif ($late && empty($record['late_noted'])) {
          $this->store->note($record['order_id'], 'paymos_paid_late');
          $record['late_noted'] = TRUE;
        }
        if ($action !== StatusMapper::ACTION_IGNORE) { $record['status'] = $event->status(); }
        $this->store->save($record);
        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE && empty($record['credited'])) { return 409; }
        // Native payment + record + permanent dedup commit share one SQL transaction.
        if (!$committed) { $this->store->commitEvent($event->id()); }
        return 200;
      });
    });
  }

  /**
   * A verified event for an invoice this order replaced (48-01 + history table).
   * The current binding and native payment are never touched: a late payment
   * becomes one order note, status events of the closed invoice are acknowledged
   * without effect, and a completion is refused (a closed invoice cannot be paid).
   * Runs inside apply()'s order lock; HTTP verification runs before the SQL transaction.
   */
  private function applyPrevious(string $orderId, array $current, ?array $historicalRecord, string $environment, WebhookEvent $event): int {
    $hasTableRow = $historicalRecord !== NULL && ($historicalRecord['invoice_id'] ?? '') === $event->invoiceId();
    $previous = $hasTableRow ? $historicalRecord : $current['history'][$event->invoiceId()];
    if ($previous['environment'] !== $environment || $previous['project_id'] !== $event->projectId()
      || $previous['external_order_id'] !== $event->externalOrderId()) { return 409; }
    $action = StatusMapper::invoiceAction($event->type(), $event->status());
    if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) { return 409; }
    if ($this->store->isCommitted($event->id())) { return 200; }
    $alreadyNoted = !empty($previous['late_noted']) || !empty($current['history'][$event->invoiceId()]['late_noted']);
    $verifiedExpected = NULL;
    if ($action === StatusMapper::ACTION_NOTE_PAID_LATE && !$alreadyNoted) {
      $config = $this->clients->configuration($environment);
      if ($config['project_id'] !== $previous['project_id']) { return 409; }
      $verifiedExpected = $this->expectedBinding($previous, $environment);
      $result = (new InvoiceReverseVerifier($this->clients->create($environment)))->verify($event, $verifiedExpected);
      if (!$result->isVerified()) { return 409; }
    }
    return $this->store->transaction($orderId, function () use ($orderId, $environment, $event, $action, $verifiedExpected): int {
      $txCurrent = $this->store->load($orderId);
      $txHistorical = $this->store->byInvoice($event->invoiceId());
      $txHasTableRow = $txHistorical !== NULL && ($txHistorical['invoice_id'] ?? '') === $event->invoiceId();
      if ($txCurrent === NULL || ($txCurrent['invoice_id'] ?? '') === $event->invoiceId()
        || (!$txHasTableRow && !isset($txCurrent['history'][$event->invoiceId()]))) { return 409; }
      $txPrevious = $txHasTableRow ? $txHistorical : $txCurrent['history'][$event->invoiceId()];
      if ($txPrevious['environment'] !== $environment || $txPrevious['project_id'] !== $event->projectId()
        || $txPrevious['external_order_id'] !== $event->externalOrderId()) { return 409; }
      if ($this->store->isCommitted($event->id())) { return 200; }
      $txAlreadyNoted = !empty($txPrevious['late_noted']) || !empty($txCurrent['history'][$event->invoiceId()]['late_noted']);
      if ($action !== StatusMapper::ACTION_NOTE_PAID_LATE || $txAlreadyNoted) {
        $this->store->commitEvent($event->id());
        return 200;
      }
      if ($verifiedExpected === NULL || $this->expectedBinding($txPrevious, $environment) !== $verifiedExpected) {
        return 409;
      }
      $this->store->note($txCurrent['order_id'], 'paymos_paid_late');
      if ($txHasTableRow) {
        $txHistorical['late_noted'] = TRUE;
        $txHistorical['status'] = $event->status();
        $this->store->saveHistory($txHistorical);
      }
      else {
        $txCurrent['history'][$event->invoiceId()]['late_noted'] = TRUE;
        $this->store->save($txCurrent);
      }
      $this->store->commitEvent($event->id());
      return 200;
    });
  }
}
