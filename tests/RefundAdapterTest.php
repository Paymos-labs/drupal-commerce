<?php

declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
  if (!(error_reporting() & $severity)) { return FALSE; }
  throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once __DIR__ . '/stubs/refund.php';
$root = dirname(__DIR__);
$sdkEnv = getenv('PAYMOS_SDK_SRC');
$sdk = NULL;
foreach (array_filter([
  $sdkEnv !== FALSE && $sdkEnv !== '' ? rtrim($sdkEnv, '/\\') : NULL,
  $root . '/vendor/paymos/php-sdk/src',
  dirname($root) . '/php-sdk/src',
]) as $candidate) {
  if (is_dir($candidate)) {
    $sdk = $candidate;
    break;
  }
}
$sdk = $sdk ?? (dirname($root) . '/php-sdk/src');
spl_autoload_register(static function ($class) use ($root, $sdk) {
  foreach (['Paymos\\' => $sdk . '/', 'Drupal\\commerce_paymos\\' => $root . '/src/'] as $prefix => $directory) {
    if (strpos($class, $prefix) === 0) {
      $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
      if (is_file($file)) { require_once $file; }
    }
  }
});

use Drupal\commerce_paymos\Service\{ClientFactoryInterface, PaymentBusyException, PaymentStoreInterface, RefundAdapter, RefundIntentStore, RefundNativeGateway};
use Paymos\{Client, ClientConfig};
use Paymos\Http\{HttpResponse, TransportInterface};
use Paymos\Plugin\{EffectClaim, RefundIntent, RefundStates, VerifiedRefund};
use PaymosDrupalRefundTest\{Clock, Config, Database, Entities, OrderUpdater, RefundLogger};

function refundExpect($value, $message): void { if (!$value) { throw new RuntimeException($message); } }
function refundThrows(callable $action, string $reason = ''): void {
  try { $action(); } catch (RuntimeException $e) {
    refundExpect($reason === '' || strpos($e->getMessage(),$reason) !== FALSE,'Unexpected refusal: ' . $e->getMessage()); return;
  }
  throw new LogicException('Expected refusal: ' . $reason);
}
final class RefundInvoices implements PaymentStoreInterface {
  public $record = ['order_id'=>'10','gateway_id'=>'paymos','invoice_id'=>'inv_fixture','project_id'=>'prj_fixture',
    'environment'=>'sandbox','amount'=>'100.00','currency'=>'USD','credited'=>TRUE];
  public function byInvoice(string $id): ?array { return $id === 'inv_fixture' ? $this->record : NULL; }
  public function byPreviousInvoice(string $id): ?array { return NULL; }
  public function synchronized(string $id, callable $action) { return $action(); }
  public function transaction(string $id, callable $action, bool $durable = FALSE) { return $action(); }
  public function snapshot(string $id): array { return []; }
  public function load(string $id): ?array { return $this->record; }
  public function save(array $record): void { $this->record = $record; }
  public function saveHistory(array $record): void {}
  public function isCommitted(string $id): bool { return FALSE; }
  public function commitEvent(string $id): void {}
  public function complete(array $record,array $invoice): void { throw new LogicException('Payment completion must not run'); }
  public function note(string $id,string $code): void {}
  public function pending(int $since,int $limit): array { return []; }
  public function markChecked(string $id, string $invoiceId = ''): void {}
}
final class RefundProvider implements TransportInterface {
  public $requests = [];
  public $refunds = [];
  public $timeout = FALSE;
  public $status = 'created';
  public $corrupt = [];
  public $readFailures = [];
  private $db;
  public function __construct($db) { $this->db = $db; }
  public function request($method,$url,array $headers,$body,$timeoutSeconds) {
    refundExpect(!$this->db->inTransaction(),'HTTP inside native transaction');
    $this->requests[] = [$method,$url,$body];
    if ($method === 'POST') {
      $input = json_decode($body,TRUE); $key = $input['external_order_id'];
      refundExpect(array_keys($input) === ['invoice_id','mode','external_order_id'],'Only SDK mode-only wire may be sent');
      $rows = $this->db->tables['commerce_paymos_refund'] ?? [];
      $saved = array_values(array_filter($rows,static function ($row) use ($key) { return $row['external_id'] === $key; }));
      refundExpect(count($saved) === 1 && json_decode($saved[0]['data'],TRUE)['cash_state'] === 'unknown','Committed intent/unknown before HTTP');
      if (!isset($this->refunds[$key])) {
        $completedOver = FALSE;
        foreach ($this->refunds as $refund) { if ($refund['mode'] === 'overpayment' && $refund['status'] === 'completed') { $completedOver = TRUE; } }
        $this->refunds[$key] = ['withdrawal_id'=>'wd_' . (count($this->refunds) + 1),'invoice_id'=>'inv_fixture',
          'project_id'=>'prj_fixture','is_test'=>TRUE,'mode'=>$input['mode'],'external_order_id'=>$key,
          'status'=>$this->status,'amount'=>$input['mode'] === 'overpayment' ? '20' : ($completedOver ? '100' : '120'),
          'currency'=>'USDT','network'=>'TRC20','first_sender'=>'sender_A'];
      }
      if ($this->timeout) { $this->timeout = FALSE; throw new RuntimeException('fixture_timeout_after_cash_acceptance'); }
      return new HttpResponse(201,json_encode($this->refunds[$key]),[]);
    }
    if (strpos($url,'/v1/invoices/') !== FALSE) {
      return new HttpResponse(200,json_encode(['invoice_id'=>'inv_fixture','project_id'=>'prj_fixture','is_test'=>TRUE,'status'=>'paid_over']),[]);
    }
    if ($this->readFailures) { $s = (int) array_shift($this->readFailures); return new HttpResponse($s, json_encode(['type'=>'x','title'=>'x','status'=>$s,'detail'=>'x','code'=>'refund_not_found']), ['content-type'=>'application/problem+json']); }
    foreach ($this->refunds as $refund) {
      if (substr($url,-strlen($refund['withdrawal_id'])) === $refund['withdrawal_id']) {
        return new HttpResponse(200,json_encode($this->corrupt + $refund),[]);
      }
    }
    throw new RuntimeException('fixture_refund_not_found');
  }
  public function setStatus($id,$status): void { foreach ($this->refunds as &$refund) { if ($refund['withdrawal_id'] === $id) { $refund['status'] = $status; } } }
  public function postCount(): int { return count(array_filter($this->requests,static function ($r) { return $r[0] === 'POST'; })); }
}
final class RefundClients implements ClientFactoryInterface {
  public $values = ['project_id'=>'prj_fixture','capabilities'=>['invoice_refunds_v1'],'refund_contract_version'=>1,'refunds_enabled'=>TRUE,'webhook_secret'=>'whsec_fixture'];
  private $provider;
  public function __construct($provider) { $this->provider = $provider; }
  public function configuration(string $environment): array { return array_replace($this->values,['webhook_secret'=>$environment === 'sandbox' ? 'whsec_fixture' : 'whsec_live']); }
  public function create(string $environment): Client { return new Client(new ClientConfig('pk_test_fixture','sk_test_fixture','https://api.paymos.invalid'),$this->provider); }
}
function refundFixture(): array {
  $db = new Database(); $entities = new Entities(); $db->entities = $entities; $clock = new Clock();
  $db->tables['commerce_payment'] = [['payment_id'=>'1','order_id'=>'10']]; $db->tables['commerce_order'] = [['order_id'=>'10']];
  $store = new RefundIntentStore($db,$clock); $provider = new RefundProvider($db); $clients = new RefundClients($provider);
  $invoices = new RefundInvoices(); $updater = new OrderUpdater($db,$entities);
  $native = new RefundNativeGateway($entities,$invoices,$db,$store,$updater);
  $logger = new RefundLogger();
  $adapter = new RefundAdapter($store,$native,$clients,new Config(),$logger);
  return [$adapter,$store,$provider,$entities,$clients,$db,$clock,$native,$invoices,$updater,$logger];
}
function refundToken($digit): string { return 'token-fixture-000000000' . $digit; }

$refundTests = [];
$refundTests['ton_raw_pin_accepts_friendly_same_account_and_rejects_another'] = static function (): void {
  require_once __DIR__ . '/CmsTonPinContract.php';
  list($adapter, $store) = refundFixture();
  paymos_cms_ton_pin_contract($store, 'drupal', 'fixture-installation', '1');
};
$refundTests['accepted_refund_survives_a_temporary_reverse_read_failure'] = static function () {
  foreach ([401,403,404] as $st) {
    list($adapter,$store,$provider) = refundFixture();
    $provider->readFailures = [$st];
    $over = $adapter->request('1','overpayment',refundToken(1));
    $provider->setStatus('wd_1','completed');
    $adapter->reconcile($over->operationId());
    $after = $store->getIntent($over->operationId());
    refundExpect($after->withdrawalId() === 'wd_1', $st . ': bound after the read recovers, got ' . var_export($after->withdrawalId(), true));
    refundExpect($after->projectionState() === 'applied', $st . ': projected');
  }
};
$refundTests['capability_and_enabled_reject_before_all_http'] = static function () {
  list($adapter,$store,$provider,$entities,$clients) = refundFixture();
  $clients->values['capabilities'] = [];
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1)); },'reconnect');
  refundExpect(!$provider->requests && !$adapter->canRefund('1'),'Capability fails closed');
  $clients->values['capabilities'] = ['invoice_refunds_v1'];
  foreach ([NULL, 2] as $badContractVersion) {
    $clients->values['refund_contract_version'] = $badContractVersion;
    refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1)); },'reconnect');
    refundExpect(!$provider->requests && !$adapter->canRefund('1'),'Contract version !== 1 fails closed');
  }
  $clients->values['refund_contract_version'] = 1;
  $clients->values['refunds_enabled'] = FALSE;
  refundExpect($adapter->canRefund('1'),'Stale refunds_enabled false allows capability-backed UI readiness');
  $intent = $adapter->request('1','overpayment',refundToken(1));
  refundExpect($provider->postCount() === 1 && $intent->cashState() === 'created','Stale refunds_enabled false allows new refund POST');
};
$refundTests['partial_manual_mapping_and_ambiguous_payments_fail_before_http'] = static function () {
  list($adapter,$store,$provider,$entities) = refundFixture();
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1),new \Drupal\commerce_price\Price('50','USD')); },'partial');
  $entities->payments['1']->refunded = '1';
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1)); },'mapping');
  $entities->payments['1']->refunded = '0'; $entities->payments['2'] = new \PaymosDrupalRefundTest\Payment();
  refundThrows(static function () use ($adapter) { $adapter->request('1','overpayment',refundToken(1)); },'mapping');
  refundExpect(!$provider->requests,'No HTTP for unsafe native drafts');
};
$refundTests['unknown_reuses_committed_key_and_blocks_mode_switch'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db,$clock,$native,$invoices) = refundFixture(); $provider->timeout = TRUE;
  $first = $adapter->request('1','full',refundToken(1));
  refundExpect($first->cashState() === 'unknown' && $provider->postCount() === 1,'Unknown preserved');
  refundThrows(static function () use ($adapter) { $adapter->request('1','overpayment',refundToken(1)); },'conflict');
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(2)); },'unresolved');
  $restartedStore = new RefundIntentStore($db,$clock);
  $restarted = new RefundAdapter($restartedStore,new RefundNativeGateway($entities,$invoices,$db,$restartedStore),$clients,new Config());
  $second = $restarted->request('1','full',refundToken(1));
  refundExpect($second->operationId() === $first->operationId() && count($provider->refunds) === 1,'Replay never creates another withdrawal');
};
$refundTests['120_100_over20_then_full100_and_duplicates'] = static function () {
  list($adapter,$store,$provider,$entities) = refundFixture();
  $over = $adapter->request('1','overpayment',refundToken(1));
  refundExpect($entities->payments['1']->saves === 0,'Accepted has no native money effect');
  $provider->setStatus($over->withdrawalId(),'completed'); $adapter->reconcile($over->operationId());
  refundExpect($entities->payments['1']->refunded === '0' && $entities->payments['1']->state === 'completed','Overpayment is cash-only');
  refundExpect(count($entities->orders['10']->data['paymos_refund_notes']) === 1 && $entities->orders['10']->stock === 7,'One note; stock unchanged');
  $adapter->reconcile($over->operationId());
  $full = $adapter->request('1','full',refundToken(2)); $provider->setStatus($full->withdrawalId(),'completed'); $adapter->reconcile($full->operationId());
  refundExpect($over->observation()->principalDecimal() === '20' && $full->observation()->principalDecimal() === '100','Server over20 then remaining full100');
  refundExpect($entities->payments['1']->refunded === '100.00' && $entities->payments['1']->state === 'refunded','Full original native total');
  $adapter->reconcile($full->operationId());
  refundExpect($entities->payments['1']->saves === 1 && $provider->postCount() === 2,'One full write, two modes only');
  refundThrows(static function () use ($adapter) { $adapter->request('1','overpayment',refundToken(3)); });
  $provider->setStatus($over->withdrawalId(),'failed'); $adapter->reconcile($over->operationId());
  refundExpect($entities->payments['1']->refunded === '100.00','Old over failure cannot overwrite full');
};
$refundTests['native_commit_crash_rolls_back_then_recovers_without_second_cash'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db) = refundFixture();
  $intent = $adapter->request('1','full',refundToken(1)); $provider->setStatus($intent->withdrawalId(),'completed'); $db->failProjection = TRUE;
  refundExpect($adapter->reconcile($intent->operationId()) === RefundStates::SHOW_REVIEW,'Crash requires recovery');
  refundExpect($entities->payments['1']->refunded === '0','Native write rolled back with marker');
  $adapter->reconcile($intent->operationId());
  refundExpect($entities->payments['1']->saves === 1 && $provider->postCount() === 1,'Recovery applies once without cash POST');
};
$refundTests['full_reorg_recompletion_reuses_marker_and_preserves_manual_changes'] = static function () {
  list($adapter,$store,$provider,$entities) = refundFixture(); $provider->status = 'completed';
  $intent = $adapter->request('1','full',refundToken(1));
  refundExpect($intent->observation()->principalDecimal() === '120' && $entities->payments['1']->refunded === '100.00','Full crypto120 projects original native100 without allocation');
  $provider->setStatus($intent->withdrawalId(),'signed'); $adapter->reconcile($intent->operationId());
  refundExpect($entities->payments['1']->refunded === '0' && $entities->payments['1']->state === 'completed','Owned mutable full rewound');
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(2)); },'unresolved');
  $provider->setStatus($intent->withdrawalId(),'completed'); $adapter->reconcile($intent->operationId());
  refundExpect($entities->payments['1']->refunded === '100.00' && $provider->postCount() === 1,'Recompletion no cash retry');
  $entities->payments['1']->refunded = '33'; $provider->setStatus($intent->withdrawalId(),'signed'); $adapter->reconcile($intent->operationId());
  refundExpect($entities->payments['1']->refunded === '33' && $store->getIntent($intent->operationId())->projectionState() === 'native_review','Manual changes never overwritten');
};
$refundTests['fresh_get_pins_money_and_write_once_binding'] = static function () {
  list($adapter,$store,$provider,$entities) = refundFixture(); $intent = $adapter->request('1','full',refundToken(1));
  $store->withPaymentLock('1',static function () use ($store,$intent) {
    refundExpect($store->bindWithdrawal($intent->operationId(),'wd_other') === 'conflict','Write-once binding');
  });
  $provider->corrupt = ['amount'=>'101','status'=>'completed']; $adapter->reconcile($intent->operationId());
  refundExpect($store->getIntent($intent->operationId())->projectionState() === 'native_review' && $entities->payments['1']->refunded === '0','Changed GET evidence refuses projection');
};
$refundTests['scoped_callback_ignores_event_money_and_disable_preserves_recovery'] = static function () {
  list($adapter,$store,$provider,$entities,$clients) = refundFixture(); $intent = $adapter->request('1','full',refundToken(1));
  $data = reset($provider->refunds); $data['status'] = 'completed'; $data['amount'] = '999';
  $adapter->callback($data,'sandbox'); refundExpect($entities->payments['1']->refunded === '0','Event is only a GET signal');
  $before = count($provider->requests); $bad = $data; $bad['project_id'] = 'prj_other';
  refundThrows(static function () use ($adapter,$bad) { $adapter->callback($bad,'sandbox'); },'scope');
  refundExpect(count($provider->requests) === $before,'Foreign callbacks rejected before HTTP');
  $clients->values['refunds_enabled'] = FALSE; $provider->setStatus($intent->withdrawalId(),'completed'); $adapter->callback($data,'sandbox');
  refundExpect($entities->payments['1']->refunded === '100.00','New create gate does not disable recovery');
};
$refundTests['effects_lease_fencing_and_backoff_history_sweep'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db,$clock) = refundFixture(); $intent = $adapter->request('1','full',refundToken(1));
  $store->withPaymentLock('1',static function () use ($store,$intent) {
    refundExpect($store->claimEffect($intent->operationId(),'mail',0)->kind() === EffectClaim::CLAIMED,'Committed started');
    refundExpect($store->claimEffect($intent->operationId(),'mail',0)->kind() === EffectClaim::ALREADY_STARTED,'No resend after crash');
  });
  $clock->now += 86401;
  $store->withPaymentLock('1',static function () use ($store,$intent) { $store->schedule($intent->operationId()); });
  refundExpect($store->getIntent($intent->operationId())->projectionState() === 'native_review','Unresolved >24h goes to review');
  $due = $store->listDue((new DateTimeImmutable())->setTimestamp($clock->now + 86401),100,NULL);
  refundExpect(count($due->items()) === 1,'Review stays in historical sweep');
  refundThrows(static function () use ($store,$clock) {
    $store->withPaymentLock('1',static function () use ($clock) { $clock->now += 301; });
  },'lease_lost');
};
$refundTests['external_full_is_review_external_over_is_cash_only_without_post'] = static function () {
  foreach (['full','overpayment'] as $mode) {
    list($adapter,$store,$provider,$entities) = refundFixture();
    $data = ['withdrawal_id'=>'wd_external','invoice_id'=>'inv_fixture','project_id'=>'prj_fixture','is_test'=>TRUE,
      'mode'=>$mode,'external_order_id'=>'dashboard-action','status'=>'completed','amount'=>$mode === 'full' ? '120' : '20',
      'currency'=>'USDT','network'=>'TRC20','first_sender'=>'sender_A'];
    $provider->refunds['external'] = $data; $adapter->callback($data,'sandbox'); $adapter->callback($data,'sandbox');
    refundExpect($provider->postCount() === 0 && $entities->payments['1']->refunded === '0','External signals never create cash or native full');
    if ($mode === 'full') { refundExpect(!$adapter->canRefund('1'),'External full without draft blocks new actions'); }
    else { refundExpect(count($entities->orders['10']->data['paymos_refund_notes']) === 1,'External overpayment note idempotent'); }
  }
};
$refundTests['protected_gateway_rejects_direct_refund'] = static function () {
  $gateway = new \Drupal\commerce_paymos\Plugin\Commerce\PaymentGateway\Paymos();
  refundThrows(static function () use ($gateway) { $gateway->refundPayment(new \PaymosDrupalRefundTest\Payment()); },'payment refund form or the Paymos settings page');
};
$refundTests['native_minor_units_never_round_or_convert_crypto'] = static function () {
  refundExpect(RefundNativeGateway::minor('9007199254740993.01',2) === '900719925474099301','String minor conversion');
  refundThrows(static function () { RefundNativeGateway::minor('1.001',2); },'precision');
};
$refundTests['connect_accept_preserves_sdk_capability_in_encrypted_credentials'] = static function () {
  $state = new class implements \Drupal\Core\State\StateInterface {
    public $data = [];
    public function get($key) { return $this->data[$key] ?? NULL; }
    public function set($key,$value) { $this->data[$key] = $value; }
    public function delete($key) { unset($this->data[$key]); }
  };
  $connection = new \Drupal\commerce_paymos\Service\ConnectionStore($state,new \Drupal\Core\PrivateKey(),new \Symfony\Component\HttpFoundation\RequestStack(),new Clock());
  $credentials = [];
  foreach (['sandbox'=>'test','live'=>'live'] as $environment => $prefix) {
    $credentials[$environment] = ['api_key'=>'pk_' . $prefix . '_fixture','api_secret'=>'sk_' . $prefix . '_fixture',
      'project_id'=>'prj_fixture','webhook_secret'=>'whsec_fixture','capabilities'=>['invoice_refunds_v1'],
      'refunds_enabled'=>TRUE,'refund_contract_version'=>1];
  }
  $connection->accept(['status'=>'connected','plugin'=>'drupal-commerce','source_url'=>'https://shop.example.invalid','credentials'=>$credentials],'https://shop.example.invalid');
  $saved = $connection->credentials();
  foreach ($saved as $values) {
    refundExpect(\Paymos\Plugin\CredentialSet::hasCapability($values,'invoice_refunds_v1') && \Paymos\Plugin\CredentialSet::refundsEnabled($values),'SDK handshake survives encrypted accept/load');
  }
  refundExpect(strpos($state->data['commerce_paymos.connection'],'invoice_refunds_v1') === FALSE,'No plaintext credential envelope');
};
$refundTests['signed_webhook_routes_to_refund_and_invalid_signature_never_calls_http'] = static function () {
  list($adapter,$store,$provider,$entities,$clients) = refundFixture(); $intent = $adapter->request('1','full',refundToken(1));
  $events = new class implements \Drupal\commerce_paymos\Service\EventReservationInterface {
    public function remember($id,$ttl) { return TRUE; }
    public function isCommitted($id) { return FALSE; }
    public function releaseAll(): void {}
  };
  $processor = new \Drupal\commerce_paymos\Service\PaymentProcessor(new RefundInvoices(),$clients,$events,$adapter);
  $provider->setStatus($intent->withdrawalId(),'completed'); $data = reset($provider->refunds); $now = time();
  $body = json_encode(['event_id'=>'evt_refund','event_type'=>'withdrawal.completed','version'=>1,'occurred_at'=>$now,'data'=>$data]);
  $signature = 't=' . $now . ',v1=' . hash_hmac('sha256',$now . '.' . $body,'whsec_fixture');
  $before = count($provider->requests);
  refundExpect($processor->handle($body,'t=' . $now . ',v1=' . str_repeat('0',64),$now) === 401 && count($provider->requests) === $before,'Signature before HTTP');
  refundExpect($processor->handle($body,$signature,$now) === 200 && $entities->payments['1']->state === 'refunded','Existing processor dispatches verified withdrawals');
};
$refundTests['caller_transaction_blocks_new_and_unknown_replay_http'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db) = refundFixture(); $provider->timeout = TRUE;
  $adapter->request('1','full',refundToken(1)); $before = count($provider->requests); $transaction = $db->startTransaction();
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1)); },'committed');
  refundThrows(static function () use ($adapter) { $adapter->request('1','overpayment',refundToken(2)); },'committed');
  refundExpect(count($provider->requests) === $before,'No HTTP inside caller transaction'); unset($transaction);
};
$refundTests['failed_cancelled_require_new_explicit_token_and_unknown_replays_when_disabled'] = static function () {
  foreach (['failed','cancelled'] as $status) {
    list($adapter,$store,$provider,$entities,$clients) = refundFixture(); $provider->status = $status;
    $first = $adapter->request('1','full',refundToken(1)); $adapter->request('1','full',refundToken(1));
    refundExpect($provider->postCount() === 1,'Terminal same token never POSTs again');
    $second = $adapter->request('1','overpayment',refundToken(2));
    refundExpect($second->operationId() !== $first->operationId() && $provider->postCount() === 2,'Definitive outcome permits a new explicit action');
  }
  list($adapter,$store,$provider,$entities,$clients) = refundFixture(); $provider->timeout = TRUE;
  $first = $adapter->request('1','full',refundToken(1)); $clients->values['refunds_enabled'] = FALSE;
  $second = $adapter->request('1','full',refundToken(1));
  refundExpect($first->operationId() === $second->operationId() && count($provider->refunds) === 1,'Disabled create gate preserves unknown same-key replay');
};
$refundTests['over_reorg_during_pending_full_cannot_unlock_or_change_full'] = static function () {
  list($adapter,$store,$provider,$entities) = refundFixture(); $provider->status = 'completed';
  $over = $adapter->request('1','overpayment',refundToken(1)); $provider->status = 'created';
  $full = $adapter->request('1','full',refundToken(2)); $provider->setStatus($over->withdrawalId(),'signed'); $adapter->reconcile($over->operationId());
  refundExpect($entities->payments['1']->refunded === '0' && $store->getIntent($full->operationId())->cashState() === 'created','Old over observes only its own cash');
  refundThrows(static function () use ($adapter) { $adapter->request('1','overpayment',refundToken(3)); },'unresolved');
  $provider->setStatus($full->withdrawalId(),'completed'); $adapter->reconcile($full->operationId());
  $provider->setStatus($over->withdrawalId(),'completed'); $adapter->reconcile($over->operationId());
  refundExpect($entities->payments['1']->saves === 1 && $entities->payments['1']->refunded === '100.00' && $provider->postCount() === 2,'Recompletion preserves full owner');
};
$refundTests['historical_pages_and_immutable_store_conflicts'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db,$clock) = refundFixture(); $provider->status = 'failed';
  $first = $adapter->request('1','full',refundToken(1));
  $adapter->request('1','full',refundToken(2)); $adapter->request('1','full',refundToken(3));
  $now = (new DateTimeImmutable())->setTimestamp($clock->now + 86401);
  $page = $store->listDue($now,2,NULL); $next = $store->listDue($now,2,$page->nextCursor());
  refundExpect(count($page->items()) === 2 && count($next->items()) === 1,'Stable historical keyset pagination');
  $changed = $first->toArray(); $changed['full_draft']['amount_minor'] = '9999'; unset($changed['payload_hash']);
  refundThrows(static function () use ($store,$changed) { $store->createIntent(new RefundIntent($changed)); },'request_conflict');
};
$refundTests['missing_marker_manual_paid_change_and_nontransactional_driver_fail_closed'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db) = refundFixture(); $provider->status = 'completed';
  $intent = $adapter->request('1','full',refundToken(1)); $db->tables['commerce_paymos_refund_projection'] = [];
  $adapter->reconcile($intent->operationId());
  refundExpect($entities->payments['1']->saves === 1 && $store->getIntent($intent->operationId())->projectionState() === 'native_review','Missing marker never creates second native write');
  list($adapter,$store,$provider,$entities) = refundFixture(); $entities->payments['1']->amount = '101';
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1)); },'mapping');
  refundExpect(!$provider->requests,'Manual original paid change fails before cash');
  list($adapter,$store,$provider,$entities,$clients,$db) = refundFixture(); $db->driverName = 'sqlite';
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1)); },'database_unsupported');
  refundExpect(!$provider->requests,'Unsupported row-lock driver fails before HTTP');
  $db->driverName = 'mysql'; $db->engine = 'MyISAM';
  refundThrows(static function () use ($adapter) { $adapter->request('1','full',refundToken(1)); },'transactional_storage');
  refundExpect(!$provider->requests,'Nontransactional native table fails before HTTP');
  $db->engine = 'InnoDB';
  refundExpect($adapter->canRefund('1'),'Prefixed InnoDB tables pass local storage preflight');
};
$refundTests['native_gateway_entry_checks_permissions_and_connection_capability'] = static function () {
  list($adapter,$store,$provider,$entities,$clients) = refundFixture();
  $gateway = new \Drupal\commerce_paymos\Plugin\Commerce\PaymentGateway\Paymos();
  $property = new ReflectionProperty($gateway,'refunds');
  if (\PHP_VERSION_ID < 80100) { $property->setAccessible(TRUE); }
  $property->setValue($gateway,$adapter);
  $payment = $entities->payments['1']; $payment->gateway = new \PaymosDrupalRefundTest\Gateway($gateway);
  $account = new class {
    public $allowed = FALSE;
    public function hasPermission($permission) { return $this->allowed; }
  };
  refundThrows(static function () use ($gateway,$payment,$account) { $gateway->requestRefund($payment,'full',refundToken(1),$account); },'do not have permission to refund this Paymos payment');
  $account->allowed = TRUE; $clients->values['capabilities'] = [];
  refundExpect(!$gateway->canRefundPayment($payment),'Existing gateway capability preflight');
  refundThrows(static function () use ($gateway,$payment,$account) { $gateway->requestRefund($payment,'full',refundToken(1),$account); },'reconnect');
  refundExpect(!$provider->requests,'Native entry refuses missing permission/capability before any HTTP');
  $clients->values['capabilities'] = ['invoice_refunds_v1'];
  $gateway->requestRefund($payment,'full',refundToken(1),$account);
  refundExpect($provider->postCount() === 1,'Protected native entry is connected to coordinator');
};
$refundTests['schema_hook_is_additive_idempotent_and_retains_legacy_bindings'] = static function () {
  require_once dirname(__DIR__) . '/commerce_paymos.install';
  $db = new Database(); $db->tables = ['commerce_paymos_invoice'=>[['order_id'=>'10','invoice_id'=>'inv_fixture']]];
  \Drupal::$database = $db; $before = $db->tables['commerce_paymos_invoice'];
  commerce_paymos_update_10001(); commerce_paymos_update_10001();
  refundExpect($db->tables['commerce_paymos_invoice'] === $before,'Upgrade never rewrites invoice bindings');
  $schema = commerce_paymos_schema();
  foreach (['commerce_paymos_refund','commerce_paymos_refund_projection','commerce_paymos_refund_lock'] as $table) {
    refundExpect(isset($schema[$table]) && $db->tableExists($table),'Install and upgrade expose the same additive schema');
  }
};

$refundTests['drupal_sources_contain_no_placeholder_copy'] = static function () {
  $marker = 'TODO' . '-COPY';
  $srcDir = dirname(__DIR__) . '/src';
  $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS));
  $checked = 0;
  foreach ($iterator as $file) {
    if (!$file->isFile()) { continue; }
    $checked++;
    $contents = (string)file_get_contents($file->getPathname());
    refundExpect(strpos($contents,$marker) === FALSE,'Placeholder copy found in ' . $file->getPathname());
  }
  refundExpect($checked >= 6,'Expected Drupal Commerce source files to be scanned');
  list($adapter,$store,$provider,$entities) = refundFixture();
  $over = $adapter->request('1','overpayment',refundToken(1));
  $provider->setStatus($over->withdrawalId(),'completed');
  $adapter->reconcile($over->operationId());
  $note = reset($entities->orders['10']->data['paymos_refund_notes']);
  refundExpect(($note['code'] ?? '') === 'paymos_overpayment_refund','Overpayment note uses clean production code');
};

$refundTests['bug2_real_commerce_access_null_gateway_and_unknown_retry'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db,$clock,$native) = refundFixture();
  $gateway = new \Drupal\commerce_paymos\Plugin\Commerce\PaymentGateway\Paymos();
  $property = new ReflectionProperty($gateway,'refunds');
  $property->setValue($gateway,$adapter);
  $payment = $entities->payments['1'];
  $payment->gateway = new \PaymosDrupalRefundTest\Gateway($gateway);
  $account = new class {
    public $allowed = TRUE;
    public $refundAllowed = TRUE;
    public function hasPermission($permission) { return $this->allowed && $permission === 'administer commerce_payment'; }
  };
  // Verify stub truly models Commerce 3.x where access('update') is ALWAYS FALSE.
  refundExpect($payment->access('update', $account) === FALSE, 'Commerce 3.x payment update access must be FALSE');
  // Custom hook denying 'refund' must block new intents.
  $account->refundAllowed = FALSE;
  refundThrows(static function () use ($gateway,$payment,$account) {
    $gateway->requestRefund($payment,'full',refundToken(1),$account);
  }, 'do not have permission to refund this Paymos payment');
  $account->refundAllowed = TRUE;
  // Null gateway must throw PaymentGatewayException cleanly (not fatal null dereference).
  $payment->missingGateway = TRUE;
  refundThrows(static function () use ($gateway,$payment,$account) {
    $gateway->requestRefund($payment,'full',refundToken(1),$account);
  }, 'do not have permission to refund this Paymos payment');
  refundThrows(static function () use ($native) { $native->mapping('1'); }, 'mapping');
  $payment->missingGateway = FALSE;
  // Timeout -> unknown intent -> same-token retry succeeds even though canRefundPayment() is FALSE!
  $provider->timeout = TRUE;
  $first = $gateway->requestRefund($payment,'full',refundToken(1),$account);
  refundExpect($first->cashState() === 'unknown' && !$gateway->canRefundPayment($payment), 'Unknown intent disables new refunds');
  $second = $gateway->requestRefund($payment,'full',refundToken(1),$account);
  refundExpect($second->operationId() === $first->operationId() && $second->cashState() === 'created', 'Same-token retry recovers unknown intent');
};

$refundTests['bug4_and_bug7_sync_order_updater_load_for_update_and_lock_mapping'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db,$clock,$native,$invoices,$updater) = refundFixture();
  $provider->status = 'completed';
  $intent = $adapter->request('1','full',refundToken(1));
  refundExpect(count($updater->calls) === 1, 'Full refund synchronously updates order');
  refundExpect($updater->calls[0]['save'] === TRUE && $updater->calls[0]['in_transaction'] === TRUE, 'OrderUpdater runs with save=TRUE inside SQL transaction');
  refundExpect($updater->calls[0]['refresh_state'] === \Drupal\commerce_order\Entity\OrderInterface::REFRESH_SKIP, 'Order mutation sets REFRESH_SKIP');
  refundExpect($entities->orders['10']->paid === FALSE, 'Order is unpaid after full refund');
  refundExpect($entities->lockedOrders === [] && in_array(10, $entities->releasedLocks, TRUE), 'loadForUpdate lock released in finally');
  // Verify read-only snapshot used loadUnchanged rather than plain load().
  $loadMethods = array_column($entities->orderLoads, 0);
  refundExpect(in_array('loadUnchanged', $loadMethods, TRUE) && !in_array('load', $loadMethods, TRUE), 'Snapshots use loadUnchanged without triggering OrderRefresh');
  // Reorg rewind also synchronously calls OrderUpdater inside SQL tx.
  $provider->setStatus($intent->withdrawalId(), 'signed');
  $adapter->reconcile($intent->operationId());
  refundExpect(count($updater->calls) === 2 && $updater->calls[1]['in_transaction'] === TRUE && $entities->orders['10']->paid === TRUE, 'Reorg rewind synchronously updates order back to paid');
  // OrderLockedSaveException during sync maps to PaymentBusyException and does NOT quarantine to NATIVE_REVIEW (Bug #4 + #11).
  $entities->orders['10']->throwLockedOnSave = TRUE;
  $provider->setStatus($intent->withdrawalId(), 'completed');
  $gotBusy = FALSE;
  try { $adapter->reconcile($intent->operationId()); }
  catch (PaymentBusyException $e) { $gotBusy = TRUE; }
  refundExpect($gotBusy, 'OrderLockedSaveException maps to PaymentBusyException');
  refundExpect($store->getIntent($intent->operationId())->projectionState() !== RefundStates::NATIVE_REVIEW, 'Transient OrderLockedSaveException must NOT quarantine to NATIVE_REVIEW');
  refundExpect($entities->lockedOrders === [], 'Order lock released even after OrderLockedSaveException');
  // Transient non-deterministic RuntimeException (e.g., DB disconnect during sync) must ALSO re-throw without quarantining!
  $entities->orders['10']->throwLockedOnSave = FALSE;
  $entities->orders['10']->throwTransientOnSave = TRUE;
  $gotTransient = FALSE;
  try { $adapter->reconcile($intent->operationId()); }
  catch (RuntimeException $e) { $gotTransient = ($e->getMessage() === 'mysql_server_has_gone_away'); }
  refundExpect($gotTransient, 'Transient DB RuntimeException re-thrown from reconcile()');
  refundExpect($store->getIntent($intent->operationId())->projectionState() !== RefundStates::NATIVE_REVIEW, 'Transient DB RuntimeException must NOT quarantine to NATIVE_REVIEW');
};

$refundTests['bug8_and_bug11_no_backoff_burn_on_binding_error_and_atomic_schedule'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db,$clock,$native,$invoices,$updater,$logger) = refundFixture();
  $intent = $adapter->request('1','full',refundToken(1));
  $checksBefore = (int) $store->getIntent($intent->operationId())->toArray()['checks'];
  $clock->now += 120;
  // Simulate paymos_https_required during CLI cron run.
  $throwingClients = new class implements ClientFactoryInterface {
    public function configuration(string $environment): array { throw new RuntimeException('paymos_https_required'); }
    public function create(string $environment): Client { throw new RuntimeException('paymos_https_required'); }
  };
  $cliAdapter = new RefundAdapter($store, $native, $throwingClients, new Config(), $logger);
  $cliAdapter->run();
  $checksAfter = (int) $store->getIntent($intent->operationId())->toArray()['checks'];
  refundExpect($checksAfter === $checksBefore, 'CLI binding error must not burn refund backoff checks');
  refundExpect(count($logger->warnings) >= 1, 'CLI binding error logs a clear warning');
  // Verify schedule() writes both data and due atomically inside a transaction.
  $store->withPaymentLock('1', static function () use ($store, $intent, $db): void {
    $beforeDue = $db->tables['commerce_paymos_refund'][0]['due'];
    $store->schedule($intent->operationId());
    $afterDue = $db->tables['commerce_paymos_refund'][0]['due'];
    refundExpect($afterDue > $beforeDue && !$db->inTransaction(), 'schedule() commits due atomically');
  });
};

$refundTests['bug12_refund_store_handles_missing_tables_before_updb'] = static function () {
  $db = new Database(); $db->tables = []; $clock = new Clock();
  $store = new RefundIntentStore($db, $clock);
  refundExpect($store->listDue(new DateTimeImmutable(), 10, NULL)->items() === [], 'listDue returns empty before updb');
  refundExpect($store->externalDue(new DateTimeImmutable(), 10) === [], 'externalDue returns empty before updb');
  refundExpect($store->forPayment('1') === [], 'forPayment returns empty before updb');
  refundExpect($store->findByRequestToken('inst', 'tok') === NULL, 'findByRequestToken returns NULL before updb');
  refundExpect($store->marker('op') === NULL, 'marker returns NULL before updb');
  refundExpect(!$store->hasUnresolvedRefunds(), 'hasUnresolvedRefunds returns FALSE before updb');
};

$refundTests['bug20_has_unresolved_refunds_allows_terminal_and_sandbox'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db) = refundFixture();
  // Sandbox unresolved intent must not lock merchant out permanently.
  $provider->timeout = TRUE;
  $adapter->request('1','full',refundToken(1));
  refundExpect(!$store->hasUnresolvedRefunds(), 'Sandbox refund does not block disconnect');
  // Live unresolved intent MUST block disconnect.
  $row = json_decode($db->tables['commerce_paymos_refund'][0]['data'], TRUE);
  $row['environment'] = 'live';
  $db->tables['commerce_paymos_refund'][0]['data'] = json_encode($row);
  refundExpect($store->hasUnresolvedRefunds(), 'Live unknown refund blocks disconnect');
  // Once live intent reaches completed + applied (terminal), disconnect is allowed.
  $row['cash_state'] = RefundStates::COMPLETED;
  $row['projection_state'] = RefundStates::PROJECTION_APPLIED;
  $db->tables['commerce_paymos_refund'][0]['data'] = json_encode($row);
  refundExpect(!$store->hasUnresolvedRefunds(), 'Terminal live refund allows disconnect');
  // Live NATIVE_REVIEW still blocks.
  $row['projection_state'] = RefundStates::NATIVE_REVIEW;
  $db->tables['commerce_paymos_refund'][0]['data'] = json_encode($row);
  refundExpect($store->hasUnresolvedRefunds(), 'Live native_review blocks disconnect');
};

$refundTests['bug26_schema_big_timestamps_and_update_10003'] = static function () {
  require_once dirname(__DIR__) . '/commerce_paymos.install';
  $schema = commerce_paymos_schema();
  refundExpect(($schema['commerce_paymos_invoice']['fields']['updated']['size'] ?? '') === 'big', 'invoice.updated is big int');
  refundExpect(($schema['commerce_paymos_invoice']['fields']['checked']['size'] ?? '') === 'big', 'invoice.checked is big int');
  refundExpect(($schema['commerce_paymos_event']['fields']['committed']['size'] ?? '') === 'big', 'event.committed is big int');
  refundExpect(($schema['commerce_paymos_invoice_history']['fields']['updated']['size'] ?? '') === 'big', 'history.updated is big int');
  refundExpect(($schema['commerce_paymos_invoice_history']['fields']['checked']['size'] ?? '') === 'big', 'history.checked is big int');
  $db = new Database();
  $db->tables = ['commerce_paymos_invoice' => [], 'commerce_paymos_event' => [], 'commerce_paymos_invoice_history' => []];
  \Drupal::$database = $db;
  commerce_paymos_update_10003();
  commerce_paymos_update_10003();
  foreach (['commerce_paymos_invoice.updated', 'commerce_paymos_invoice.checked', 'commerce_paymos_event.committed',
    'commerce_paymos_invoice_history.updated', 'commerce_paymos_invoice_history.checked'] as $col) {
    refundExpect(($db->changedFields[$col]['spec']['size'] ?? '') === 'big', 'update_10003 widens ' . $col);
  }
};

$refundTests['bug1198_external_observation_failure_defers_instead_of_starving_batch'] = static function () {
  list($adapter,$store,$provider,$entities,$clients,$db,$clock) = refundFixture();
  $staleChecked = $clock->now - 90000;
  $makeObs = static function (string $wdr, string $inv): string {
    return json_encode([
      'observation' => [
        'withdrawal_id' => $wdr,
        'invoice_id' => $inv,
        'project_id' => 'prj_1',
        'environment' => 'sandbox',
        'mode' => 'overpayment',
        'external_order_id' => 'ext_' . $wdr,
        'status' => 'created',
        'is_final' => FALSE,
        'amount' => '5.00',
        'currency' => 'USDT',
        'network' => 'TRC20',
        'recipient' => 'TFirst',
        'observed_at' => 1700000000,
      ],
    ], JSON_THROW_ON_ERROR);
  };
  $db->tables['commerce_paymos_refund_projection'] = [
    [
      'operation_id' => 'external-' . sha1('wdr_broken'),
      'payment_key' => '1',
      'external' => 1,
      'checked' => $staleChecked,
      'data' => $makeObs('wdr_broken', 'inv_missing_broken'),
    ],
    [
      'operation_id' => 'external-' . sha1('wdr_healthy'),
      'payment_key' => '1',
      'external' => 1,
      'checked' => $staleChecked + 10,
      'data' => $makeObs('wdr_healthy', 'inv_1'),
    ],
  ];

  // With limit = 1, the broken row runs first, fails, and MUST be deferred so
  // the next tick reaches wdr_healthy instead of starving on wdr_broken forever.
  $adapter->run(1);
  $dueAfter = $store->externalDue((new DateTimeImmutable())->setTimestamp($clock->now), 1);
  refundExpect(count($dueAfter) === 1 && ($dueAfter[0]['observation']['withdrawal_id'] ?? '') === 'wdr_healthy',
    'Failed external refund observation must defer so healthy observations behind it are not starved.');
};

$refundTests['r5_a7_09_foreign_invoice_refund_webhook_commits_200_and_scope_errors_map_to_400'] = static function () {
  list($adapter, $store, $provider, $entities, $clients, $db, $clock, $native) = refundFixture();
  refundExpect($native->findPaymentForInvoice('inv_fixture') === '1', 'Known invoice resolves local payment key');
  refundExpect($native->findPaymentForInvoice('inv_foreign_other_store') === NULL, 'Unknown foreign invoice returns NULL');

  $committedEvents = [];
  $invoiceStore = new class($committedEvents) implements PaymentStoreInterface {
    public $committed;
    public function __construct(&$committed) { $this->committed = &$committed; }
    public function byInvoice(string $id): ?array { return NULL; }
    public function byPreviousInvoice(string $id): ?array { return NULL; }
    public function synchronized(string $id, callable $action) { return $action(); }
    public function transaction(string $id, callable $action, bool $durable = FALSE) { return $action(); }
    public function snapshot(string $id): array { return []; }
    public function load(string $id): ?array { return NULL; }
    public function save(array $record): void {}
    public function saveHistory(array $record): void {}
    public function isCommitted(string $id): bool { return isset($this->committed[$id]); }
    public function commitEvent(string $id): void { $this->committed[$id] = TRUE; }
    public function complete(array $record, array $invoice): void {}
    public function note(string $id, string $code): void {}
    public function pending(int $since, int $limit): array { return []; }
    public function markChecked(string $id, string $invoiceId = ''): void {}
  };
  $events = new class($committedEvents) implements \Drupal\commerce_paymos\Service\EventReservationInterface {
    public $committed;
    public function __construct(&$committed) { $this->committed = &$committed; }
    public function remember($id, $ttl) { return !isset($this->committed[$id]); }
    public function isCommitted($id) { return isset($this->committed[$id]); }
    public function releaseAll(): void {}
  };
  $processor = new \Drupal\commerce_paymos\Service\PaymentProcessor($invoiceStore, $clients, $events, $adapter);

  $now = time();
  $sign = static function (array $payload) use ($now): array {
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    return [$body, 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $body, 'whsec_fixture')];
  };

  // 1. Unknown foreign invoice_id on withdrawal.completed -> commits dedup and returns HTTP 200 with 0 API calls
  [$foreignBody, $foreignSig] = $sign([
    'event_id' => 'evt_drupal_foreign_001',
    'event_type' => 'withdrawal.completed',
    'version' => 1,
    'occurred_at' => $now,
    'data' => [
      'withdrawal_id' => 'wd_foreign_001',
      'invoice_id' => 'inv_foreign_other_store',
      'project_id' => 'prj_fixture',
      'is_test' => TRUE,
      'mode' => 'full',
      'external_order_id' => 'other-store-refund-1',
    ],
  ]);
  refundExpect($processor->handle($foreignBody, $foreignSig, $now) === 200, 'R5-A7-09: unknown foreign invoice refund webhook must return 200');
  refundExpect(isset($committedEvents['evt_drupal_foreign_001']), 'R5-A7-09: foreign refund event must be committed');
  refundExpect($provider->requests === [], 'R5-A7-09: foreign refund webhook must issue 0 API requests');

  // 2. Scope missing & scope conflict (wrong is_test / wrong project_id) map to HTTP 400 (NOT 500)
  [$missingModeBody, $missingModeSig] = $sign([
    'event_id' => 'evt_drupal_scope_missing',
    'event_type' => 'withdrawal.completed',
    'version' => 1,
    'occurred_at' => $now,
    'data' => [
      'withdrawal_id' => 'wd_scope_1',
      'invoice_id' => 'inv_fixture',
      'project_id' => 'prj_fixture',
      'is_test' => TRUE,
      'external_order_id' => 'ext-scope-1',
    ],
  ]);
  refundExpect($processor->handle($missingModeBody, $missingModeSig, $now) === 400, 'R5-A7-09: refund_callback_scope_missing must map to HTTP 400');

  [$wrongEnvBody, $wrongEnvSig] = $sign([
    'event_id' => 'evt_drupal_scope_conflict_env',
    'event_type' => 'withdrawal.completed',
    'version' => 1,
    'occurred_at' => $now,
    'data' => [
      'withdrawal_id' => 'wd_scope_2',
      'invoice_id' => 'inv_fixture',
      'project_id' => 'prj_fixture',
      'is_test' => FALSE,
      'mode' => 'full',
      'external_order_id' => 'ext-scope-2',
    ],
  ]);
  refundExpect($processor->handle($wrongEnvBody, $wrongEnvSig, $now) === 400, 'R5-A7-09: refund_callback_scope_conflict (is_test) must map to HTTP 400');

  [$wrongProjBody, $wrongProjSig] = $sign([
    'event_id' => 'evt_drupal_scope_conflict_proj',
    'event_type' => 'withdrawal.completed',
    'version' => 1,
    'occurred_at' => $now,
    'data' => [
      'withdrawal_id' => 'wd_scope_3',
      'invoice_id' => 'inv_fixture',
      'project_id' => 'prj_other',
      'is_test' => TRUE,
      'mode' => 'full',
      'external_order_id' => 'ext-scope-3',
    ],
  ]);
  refundExpect($processor->handle($wrongProjBody, $wrongProjSig, $now) === 400, 'R5-A7-09: refund_callback_scope_conflict (project_id) must map to HTTP 400');

  // 3. Ambiguous duplicate local payments for the same remote_id (refund_native_mapping_conflict) maps to HTTP 400
  $entities->payments['2'] = new \PaymosDrupalRefundTest\Payment();
  [$dupMappingBody, $dupMappingSig] = $sign([
    'event_id' => 'evt_drupal_mapping_conflict',
    'event_type' => 'withdrawal.completed',
    'version' => 1,
    'occurred_at' => $now,
    'data' => [
      'withdrawal_id' => 'wd_dup_map',
      'invoice_id' => 'inv_fixture',
      'project_id' => 'prj_fixture',
      'is_test' => TRUE,
      'mode' => 'full',
      'external_order_id' => 'ext-dup-map',
    ],
  ]);
  refundExpect($processor->handle($dupMappingBody, $dupMappingSig, $now) === 400, 'R5-A7-09: refund_native_mapping_conflict must map to HTTP 400');
  refundExpect($provider->requests === [], 'R5-A7-09: rejected scope/mapping webhooks must issue 0 API requests');
};

$failed = 0;
foreach ($refundTests as $name => $test) {
  try { $test(); echo "PASS $name\n"; }
  catch (Throwable $e) { $failed++; echo 'FAIL ' . $name . ': ' . get_class($e) . ' ' . $e->getMessage() . "\n"; }
}
echo count($refundTests) . ' refund service tests; native Drupal package NOT claimed' . "\n";
exit($failed ? 1 : 0);
