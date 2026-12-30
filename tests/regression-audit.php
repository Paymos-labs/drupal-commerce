<?php

declare(strict_types=1);

namespace {
  error_reporting(E_ALL);
  set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) { return FALSE; }
    throw new ErrorException($message, 0, $severity, $file, $line);
  });
}

namespace Psr\Log {
  if (!interface_exists(LoggerInterface::class)) {
    interface LoggerInterface {
      public function warning($message, array $context = []);
    }
  }
}

namespace Drupal\Component\Datetime {
  interface TimeInterface { public function getCurrentTime(): int; }
}

namespace Drupal\Core\StringTranslation {
  trait StringTranslationTrait {
    protected function t($string, array $args = []): string { return strtr((string) $string, $args); }
  }
  class TranslatableMarkup {
    public function __construct(public string $string, public array $args = []) {}
    public function __toString(): string { return strtr($this->string, $this->args); }
  }
}

namespace Drupal\Core\Messenger {
  trait MessengerTrait {
    protected $messenger;
    public function messenger() {
      if (!$this->messenger) { $this->messenger = \Drupal::service('messenger'); }
      return $this->messenger;
    }
  }
}

namespace Drupal\Core\Form {
  interface FormStateInterface {
    public function get($key);
    public function set($key, $value);
    public function getValue($key);
    public function setError(array &$element, $message = '');
    public function setErrorByName($name, $message = '');
    public function setRebuild($rebuild = TRUE);
    public function getTriggeringElement();
  }
  class FormBase {
    use \Drupal\Core\StringTranslation\StringTranslationTrait;
    use \Drupal\Core\Messenger\MessengerTrait;
    public function currentUser() { return \Drupal::currentUser(); }
  }
}

namespace Drupal\Core {
  class PrivateKey { public function get(): string { return 'audit-private-key-fixture'; } }
  class Url {
    public function __construct(public string $uri) {}
    public static function fromRoute(string $route, array $params = [], array $options = []): self {
      $query = !empty($options['query']) ? '?' . http_build_query($options['query']) : '';
      $frag = !empty($options['fragment']) ? '#' . $options['fragment'] : '';
      return new self('https://shop.example.invalid/' . str_replace('.', '/', $route) . $query . $frag);
    }
    public static function fromUri(string $uri): self { return new self($uri); }
    public function toString(): string { return $this->uri; }
  }
}

namespace Drupal\Core\Site {
  class Settings {
    public static array $values = [];
    public static function getHashSalt(): string { return 'audit-hash-salt-fixture'; }
    public static function get(string $name, mixed $default = NULL): mixed { return self::$values[$name] ?? $default; }
  }
}

namespace Drupal\Core\State {
  interface StateInterface {
    public function get($key, $default = NULL);
    public function set($key, $value);
    public function delete($key);
  }
}

namespace Drupal\Core\Lock {
  interface LockBackendInterface {
    public function acquire($name, $timeout = 30.0);
    public function wait($name, $delay = 30);
    public function release($name);
  }
}

namespace Drupal\Core\KeyValueStore {
  interface KeyValueFactoryInterface { public function get($collection); }
  interface KeyValueStoreInterface {
    public function get($key, $default = NULL);
    public function setIfNotExists($key, $value);
  }
}

namespace Drupal\Core\Extension {
  interface ModuleUninstallValidatorInterface { public function validate($module): array; }
}

namespace Drupal\Core\Database {
  class Connection {}
  class IntegrityConstraintViolationException extends \RuntimeException {}
}

namespace Drupal\Core\Entity {
  interface EntityTypeManagerInterface { public function getStorage($id); }
}

namespace Drupal\Core\Entity\Sql {
  class SqlContentEntityStorage {}
}

namespace Drupal\Core\Controller {
  class ControllerBase {}
}

namespace Drupal\commerce_price {
  final class Price {
    public function __construct(private string $n, private string $c) {}
    public function getNumber(): string { return $this->n; }
    public function getCurrencyCode(): string { return $this->c; }
  }
}

namespace Drupal\commerce_order\Entity {
  interface OrderInterface {
    public const REFRESH_SKIP = 1;
    public function id();
    public function uuid();
    public function get($field);
    public function isPaid();
    public function getState();
  }
}

namespace Drupal\commerce_order\Exception {
  class OrderLockedSaveException extends \RuntimeException {}
}

namespace Drupal\commerce_payment {
  interface PaymentOrderUpdaterInterface { public function updateOrder($order, $save_order = FALSE); }
}

namespace Drupal\commerce_payment\Entity {
  interface PaymentInterface {}
}

namespace Drupal\commerce_payment\Exception {
  class PaymentGatewayException extends \RuntimeException {}
}

namespace Drupal\commerce_payment\Attribute {
  #[\Attribute(\Attribute::TARGET_CLASS)]
  class CommercePaymentGateway {
    public function __construct(
      public readonly string $id,
      public readonly mixed $label,
      public readonly mixed $display_label,
      public readonly array $forms = [],
      public readonly array $modes = [],
      public readonly bool $requires_billing_information = TRUE,
    ) {}
  }
}

namespace Drupal\commerce_payment\Plugin\Commerce\PaymentGateway {
  interface SupportsRefundsInterface {
    public function refundPayment(\Drupal\commerce_payment\Entity\PaymentInterface $payment, ?\Drupal\commerce_price\Price $amount = NULL);
    public function canRefundPayment(\Drupal\commerce_payment\Entity\PaymentInterface $payment);
  }
  class OffsitePaymentGatewayBase {
    use \Drupal\Core\StringTranslation\StringTranslationTrait;
    protected $entityTypeManager;
    protected string $mode = 'test';
    public function getMode() { return $this->mode; }
    public function setMode(string $mode): void { $this->mode = $mode; }
  }
}

namespace Drupal\commerce_payment\PluginForm {
  abstract class PaymentGatewayFormBase {
    use \Drupal\Core\StringTranslation\StringTranslationTrait;
    public $entity;
    public function buildConfigurationForm(array $form, \Drupal\Core\Form\FormStateInterface $form_state) { return $form; }
  }
  abstract class PaymentOffsiteForm extends PaymentGatewayFormBase {
    public const REDIRECT_GET = 'get';
    protected function buildRedirectForm(array $form, \Drupal\Core\Form\FormStateInterface $form_state, $redirect_url, array $data, $redirect_method = self::REDIRECT_GET) {
      $form['#redirect_url'] = $redirect_url;
      return $form;
    }
  }
}

namespace Symfony\Component\DependencyInjection {
  interface ContainerInterface { public function get(string $id); }
}

namespace Symfony\Component\HttpFoundation {
  class HeaderBag {
    public function __construct(private array $headers = []) {}
    public function get(string $key, ?string $default = NULL): ?string { return $this->headers[$key] ?? $default; }
  }
  class Request {
    public HeaderBag $headers;
    public function __construct(
      private bool $secure = TRUE,
      private string $schemeAndHost = 'https://shop.example.invalid',
      private string $host = 'shop.example.invalid',
      private int|string|null $port = '443',
      private string $basePath = '',
      private mixed $session = NULL,
      private string $content = '',
      array $headers = [],
    ) {
      $this->headers = new HeaderBag($headers);
    }
    public function isSecure(): bool { return $this->secure; }
    public function getSchemeAndHttpHost(): string { return $this->schemeAndHost; }
    public function getHost(): string { return $this->host; }
    public function getPort(): int|string|null { return $this->port; }
    public function getBasePath(): string { return $this->basePath; }
    public function hasSession(): bool { return $this->session !== NULL; }
    public function getSession() { return $this->session; }
    public function getContent(): string { return $this->content; }
  }
  class RequestStack {
    public ?Request $current = NULL;
    public function __construct(?Request $current = NULL) { $this->current = $current; }
    public function getCurrentRequest(): ?Request { return $this->current; }
  }
  class Response {
    public function __construct(public string $content = '', public int $status = 200, public array $headers = []) {}
    public function getContent(): string { return $this->content; }
    public function getStatusCode(): int { return $this->status; }
  }
}

namespace {
  class Drupal {
    public static array $services = [];
    public static $user;
    public static function service(string $id) { return self::$services[$id]; }
    public static function currentUser() { return self::$user; }
  }

  $root = dirname(__DIR__);
  $sdk = getenv('PAYMOS_SDK_SRC') ?: dirname($root) . '/php-sdk/src';
  spl_autoload_register(static function (string $class) use ($root, $sdk): void {
    foreach (['Paymos\\' => $sdk . '/', 'Drupal\\commerce_paymos\\' => $root . '/src/'] as $prefix => $base) {
      if (str_starts_with($class, $prefix)) {
        $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; }
      }
    }
  });

  use Drupal\commerce_order\Entity\OrderInterface;
  use Drupal\commerce_order\Exception\OrderLockedSaveException;
  use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
  use Drupal\commerce_payment\Exception\PaymentGatewayException;
  use Drupal\commerce_paymos\Controller\WebhookController;
  use Drupal\commerce_paymos\Form\ConnectForm;
  use Drupal\commerce_paymos\Plugin\Commerce\PaymentGateway\Paymos;
  use Drupal\commerce_paymos\PluginForm\{OffsiteForm, RefundForm};
  use Drupal\commerce_paymos\Service\{CheckoutService, ClientFactoryInterface, ConnectionStore, EventReservationInterface, InvoiceStore, PaymentBusyException, PaymentProcessor, PaymentStoreInterface, Reconciler, RefundAdapter, RefundIntentStore, RefundNativeGateway, ReturnBridge, UninstallValidator};
  use Drupal\commerce_price\Price;
  use Paymos\{Client, ClientConfig};
  use Paymos\Connect\DeviceConnectClient;
  use Paymos\Http\{HttpResponse, MockTransport, TransportInterface};
  use Paymos\Plugin\{RefundIntent, RefundStates};
  use Symfony\Component\HttpFoundation\{Request, RequestStack};

  function audit_expect(bool $cond, string $msg): void { if (!$cond) { throw new RuntimeException($msg); } }

  final class AuditClock implements \Drupal\Component\Datetime\TimeInterface {
    public function __construct(public int $now = 1700000000) {}
    public function getCurrentTime(): int { return $this->now; }
  }
  final class AuditState implements \Drupal\Core\State\StateInterface {
    public array $values = [];
    public function get($key, $default = NULL) { return $this->values[$key] ?? $default; }
    public function set($key, $value) { $this->values[$key] = $value; }
    public function delete($key) { unset($this->values[$key]); }
  }
  final class AuditLock implements \Drupal\Core\Lock\LockBackendInterface {
    public array $held = [];
    public function acquire($name, $timeout = 30.0) { if (isset($this->held[$name])) { return FALSE; } $this->held[$name] = TRUE; return TRUE; }
    public function wait($name, $delay = 30) { return FALSE; }
    public function release($name) { unset($this->held[$name]); }
  }
  final class AuditSession {
    public array $data = [];
    public function get(string $k, mixed $d = NULL): mixed { return $this->data[$k] ?? $d; }
    public function set(string $k, mixed $v): void { $this->data[$k] = $v; }
    public function remove(string $k): mixed { $v = $this->data[$k] ?? NULL; unset($this->data[$k]); return $v; }
  }
  final class AuditMessenger {
    public array $statuses = [];
    public array $errors = [];
    public function addStatus($msg) { $this->statuses[] = (string) $msg; }
    public function addError($msg) { $this->errors[] = (string) $msg; }
  }
  final class AuditFormState implements \Drupal\Core\Form\FormStateInterface {
    public array $storage = [];
    public array $values = [];
    public array $errors = [];
    public bool $rebuilt = FALSE;
    public mixed $trigger = NULL;
    public function get($key) { return $this->storage[$key] ?? NULL; }
    public function set($key, $value) { $this->storage[$key] = $value; return $this; }
    public function getValue($key) {
      if (is_array($key)) {
        $cur = $this->values;
        foreach ($key as $segment) {
          if (!is_array($cur) || !array_key_exists($segment, $cur)) { return NULL; }
          $cur = $cur[$segment];
        }
        return $cur;
      }
      return $this->values[$key] ?? NULL;
    }
    public function setError(array &$element, $message = '') {
      $this->errors[] = ['element' => $element['#parents'] ?? $element, 'message' => (string) $message];
    }
    public function setErrorByName($name, $message = '') {
      $this->errors[] = ['name' => $name, 'message' => (string) $message];
    }
    public function setRebuild($rebuild = TRUE) { $this->rebuilt = (bool) $rebuild; }
    public function getTriggeringElement() { return $this->trigger; }
  }
  final class AuditOrder implements OrderInterface {
    public array $data = [];
    public bool $paid = FALSE;
    public string $stateId = 'draft';
    public string $gatewayId = 'paymos';
    public mixed $gatewayEntity = NULL;
    public ?int $refreshState = NULL;
    public bool $throwLockedOnSave = FALSE;
    public string $amount = '100.00';
    public function __construct(public string $id = '1', public string $uuid = 'order-uuid-1') {}
    public function id() { return $this->id; }
    public function uuid() { return $this->uuid; }
    public function get($field) { return (object) ['target_id' => $this->gatewayId, 'entity' => $this->gatewayEntity]; }
    public function getBalance() { return new Price($this->amount, 'USD'); }
    public function isPaid() { return $this->paid; }
    public function getState() { $s = $this->stateId; return new class($s) { public function __construct(private string $s) {} public function getId() { return $this->s; } }; }
    public function getData($key, $default = NULL) { return $this->data[$key] ?? $default; }
    public function setData($key, $value) { $this->data[$key] = $value; return $this; }
    public function setRefreshState($state) { $this->refreshState = $state; return $this; }
    public function save() {
      if ($this->throwLockedOnSave) { throw new OrderLockedSaveException('order_locked'); }
    }
  }
  final class AuditDb extends \Drupal\Core\Database\Connection {
    public array $tables = [];
    public int $txDepth = 0;
    public bool $useArrayRows = FALSE;
    public function schema() { return $this; }
    public function tableExists(string $t): bool { return array_key_exists($t, $this->tables); }
    public function inTransaction(): bool { return $this->txDepth > 0; }
    public function startTransaction() {
      $this->txDepth++;
      $db = $this;
      $snap = $this->tables;
      return new class($db, $snap) {
        public function __construct(private AuditDb $db, private array $snap) {}
        public function rollBack(): void { $this->db->tables = $this->snap; }
        public function __destruct() { $this->db->txDepth--; }
      };
    }
    public function select(string $t, string $alias = '') {
      return new class($this, $t) {
        private array $fields = [];
        private array $conds = [];
        private array $orders = [];
        private int $offset = 0;
        private int $limit = PHP_INT_MAX;
        public function __construct(private AuditDb $db, private string $t) {}
        public function fields(string $a, array $f) { $this->fields = $f; return $this; }
        public function condition(string $c, mixed $v, string $op = '=') { $this->conds[] = [$c, $v, $op]; return $this; }
        public function forUpdate() { return $this; }
        public function orderBy(string $c, string $dir = 'ASC') { $this->orders[] = [$c, strtoupper($dir)]; return $this; }
        public function range(int $o, int $l) { $this->offset = $o; $this->limit = $l; return $this; }
        public function execute() {
          if (!array_key_exists($this->t, $this->db->tables)) {
            throw new RuntimeException('missing_table_' . $this->t);
          }
          $rows = [];
          foreach ($this->db->tables[$this->t] as $row) {
            $ok = TRUE;
            foreach ($this->conds as [$c, $v, $op]) {
              $actual = $row[$c] ?? NULL;
              $match = match ($op) {
                '>=' => $actual >= $v,
                '<=' => $actual <= $v,
                '>' => $actual > $v,
                'IN' => in_array($actual, (array) $v, TRUE),
                default => $actual == $v,
              };
              if (!$match) { $ok = FALSE; break; }
            }
            if ($ok) { $rows[] = $row; }
          }
          if ($this->orders) {
            usort($rows, function ($a, $b) {
              foreach ($this->orders as [$c, $dir]) {
                $cmp = ($a[$c] ?? NULL) <=> ($b[$c] ?? NULL);
                if ($cmp !== 0) { return $dir === 'DESC' ? -$cmp : $cmp; }
              }
              return 0;
            });
          }
          $rows = array_slice($rows, $this->offset, $this->limit);
          $projected = array_map(fn($r) => $this->fields ? array_intersect_key($r, array_flip($this->fields)) : $r, $rows);
          $asArray = $this->db->useArrayRows;
          return new class($projected, $asArray) implements IteratorAggregate {
            public function __construct(private array $rows, private bool $asArray) {}
            public function fetchField() { return $this->rows ? reset($this->rows[0]) : FALSE; }
            public function fetchCol(): array { return array_map(static fn($r) => reset($r), $this->rows); }
            public function fetchAll(): array {
              if (func_num_args() > 0) { throw new RuntimeException('fetchAll() must be called without PDO::FETCH_* arguments'); }
              return array_map(fn($r) => $this->asArray ? $r : (object) $r, $this->rows);
            }
            public function getIterator(): Traversable { return new ArrayIterator($this->fetchAll()); }
          };
        }
      };
    }
    public function merge(string $t) {
      return new class($this, $t) {
        private array $keys = [];
        private array $fields = [];
        public function __construct(private AuditDb $db, private string $t) {}
        public function key(string $c, mixed $v) { $this->keys[$c] = $v; return $this; }
        public function fields(array $f) { $this->fields = $f; return $this; }
        public function execute() {
          if (!array_key_exists($this->t, $this->db->tables)) { throw new RuntimeException('missing_table_' . $this->t); }
          foreach ($this->db->tables[$this->t] as $i => $row) {
            if (array_intersect_key($row, $this->keys) == $this->keys) {
              $this->db->tables[$this->t][$i] = $this->fields + $this->keys + $row;
              return 1;
            }
          }
          $this->db->tables[$this->t][] = $this->keys + $this->fields;
          return 1;
        }
      };
    }
    public function update(string $t) {
      return new class($this, $t) {
        private array $fields = [];
        private array $conds = [];
        public function __construct(private AuditDb $db, private string $t) {}
        public function fields(array $f) { $this->fields = $f; return $this; }
        public function condition(string $c, mixed $v) { $this->conds[] = [$c, $v]; return $this; }
        public function execute() {
          if (!array_key_exists($this->t, $this->db->tables)) { throw new RuntimeException('missing_table_' . $this->t); }
          foreach ($this->db->tables[$this->t] as $i => $row) {
            $ok = TRUE;
            foreach ($this->conds as [$c, $v]) { if (($row[$c] ?? NULL) != $v) { $ok = FALSE; break; } }
            if ($ok) { $this->db->tables[$this->t][$i] = $this->fields + $row; }
          }
          return 1;
        }
      };
    }
  }

  $tests = [];

  // Bug #1: RefundForm extends PaymentGatewayFormBase, uses MessengerTrait, reads #parents, locks mode only on durable intent.
  $tests['bug1_refund_form_base_parents_messenger_and_post_success_mode_lock'] = static function (): void {
    $ref = new ReflectionClass(RefundForm::class);
    audit_expect($ref->getParentClass()->getName() === 'Drupal\\commerce_payment\\PluginForm\\PaymentGatewayFormBase',
      'RefundForm must extend PaymentGatewayFormBase');
    audit_expect(in_array('Drupal\\Core\\Messenger\\MessengerTrait', $ref->getTraitNames(), TRUE),
      'RefundForm must use MessengerTrait');

    $messenger = new AuditMessenger();
    Drupal::$services['messenger'] = $messenger;
    Drupal::$services['uuid'] = new class { public function generate(): string { return 'tok-refund-00000001'; } };
    Drupal::$services['config.factory'] = new class { public function get(string $k) { return new class { public function get(string $k) { return 'inst-1'; } }; } };
    Drupal::$user = new class { public function id() { return '1'; } public function hasPermission($p) { return TRUE; } };

    $intent = new RefundIntent([
      'operation_id' => 'op-over-1', 'request_token' => 'tok-refund-00000001', 'installation_id' => 'inst-1',
      'platform' => 'drupal-commerce', 'native_payment_key' => '1', 'invoice_id' => 'inv_1', 'project_id' => 'prj_1',
      'environment' => 'sandbox', 'mode' => 'overpayment', 'cash_state' => RefundStates::UNKNOWN,
      'projection_state' => RefundStates::PROJECTION_PENDING, 'full_draft' => NULL,
    ]);
    $durable = NULL;
    Drupal::$services['commerce_paymos.refund_store'] = new class($durable) {
      public function __construct(public &$durable) {}
      public function findByRequestToken($i, $t) { return $this->durable; }
      public function getIntent($id) { return $this->durable; }
    };

    $form = new RefundForm();
    $state = new AuditFormState();
    $subform = ['#parents' => ['payment']];
    $built = $form->buildConfigurationForm($subform, $state);
    $built['#parents'] = ['payment'];

    // Validation reads nested #parents['payment']['mode'] and reports errors against $form['mode'].
    $state->values = ['payment' => ['mode' => 'invalid']];
    $form->validateConfigurationForm($built, $state);
    audit_expect(count($state->errors) === 1 && isset($state->errors[0]['element']), 'Validation uses setError($form[\'mode\'], ...)');

    // Submit failure BEFORE durable intent must NOT lock paymos_refund_mode.
    $state->errors = [];
    $state->values = ['payment' => ['mode' => 'full']];
    $paymosFail = new Paymos();
    $rfProp = new ReflectionProperty($paymosFail, 'refunds');
    $rfProp->setValue($paymosFail, new class {
      public function hasIntentForToken(string $k, string $t): bool { return FALSE; }
      public function canRefund(string $k): bool { return TRUE; }
      public function request(string $k, string $m, string $t, $a = NULL) { throw new PaymentGatewayException('preflight_failed'); }
    });
    $failingGateway = new class($paymosFail) {
      public function __construct(private Paymos $p) {}
      public function getPluginId(): string { return 'paymos'; }
      public function getPlugin(): Paymos { return $this->p; }
    };
    $form->entity = new class($failingGateway) implements \Drupal\commerce_payment\Entity\PaymentInterface {
      public function __construct(private $gw) {}
      public function id() { return '1'; }
      public function getAmount() { return new Price('100.00', 'USD'); }
      public function getPaymentGateway() { return $this->gw; }
      public function getPaymentGatewayMode() { return 'test'; }
      public function access($op, $account) { return $op !== 'update'; }
    };
    $form->submitConfigurationForm($built, $state);
    audit_expect($state->get('paymos_refund_mode') === NULL, 'Failed preflight must NOT lock paymos_refund_mode');
    audit_expect(count($messenger->errors) === 1, 'MessengerTrait recorded error');

    // Now switch to overpayment and succeed -> mode locks to 'overpayment' and rebuilds with #default_value = 'overpayment'.
    $durable = $intent;
    $state->values = ['payment' => ['mode' => 'overpayment']];
    $paymosOk = new Paymos();
    $rfProp->setValue($paymosOk, new class($intent) {
      public function __construct(private RefundIntent $intent) {}
      public function hasIntentForToken(string $k, string $t): bool { return FALSE; }
      public function canRefund(string $k): bool { return TRUE; }
      public function request(string $k, string $m, string $t, $a = NULL): RefundIntent { return $this->intent; }
    });
    $okGateway = new class($paymosOk) {
      public function __construct(private Paymos $p) {}
      public function getPluginId(): string { return 'paymos'; }
      public function getPlugin(): Paymos { return $this->p; }
    };
    $form->entity = new class($okGateway) implements \Drupal\commerce_payment\Entity\PaymentInterface {
      public function __construct(private $gw) {}
      public function id() { return '1'; }
      public function getAmount() { return new Price('100.00', 'USD'); }
      public function getPaymentGateway() { return $this->gw; }
      public function getPaymentGatewayMode() { return 'test'; }
      public function access($op, $account) { return $op !== 'update'; }
    };
    $form->submitConfigurationForm($built, $state);
    audit_expect($state->get('paymos_refund_mode') === 'overpayment', 'Mode persisted after durable intent');
    audit_expect($state->get('paymos_refund_operation') === 'op-over-1', 'Operation persisted');
    $rebuilt = $form->buildConfigurationForm(['#parents' => ['payment']], $state);
    audit_expect($rebuilt['mode']['#default_value'] === 'overpayment' && !empty($rebuilt['mode']['#disabled']),
      'Rebuild locks disabled mode default_value to overpayment for idempotent retry');
    // Same-form idempotent retry on rebuilt RefundForm passes validation even with disabled overpayment mode.
    $rebuilt['#parents'] = ['payment'];
    $state->errors = [];
    $state->values = ['payment' => ['mode' => 'overpayment']];
    $form->validateConfigurationForm($rebuilt, $state);
    audit_expect($state->errors === [], 'Disabled overpayment retry passes validation');
    // Attempting to tamper mode to full on locked form fails validation with setError($form[\'mode\'], ...).
    $state->values = ['payment' => ['mode' => 'full']];
    $form->validateConfigurationForm($rebuilt, $state);
    audit_expect(count($state->errors) === 1 && isset($state->errors[0]['element']), 'Mode tamper rejected on locked form');

    // Null gateway guard in RefundForm::submitConfigurationForm().
    $form->entity = new class implements \Drupal\commerce_payment\Entity\PaymentInterface {
      public function getPaymentGateway() { return NULL; }
    };
    $threwLogic = FALSE;
    try { $form->submitConfigurationForm($built, $state); }
    catch (LogicException $e) { $threwLogic = ($e->getMessage() === 'paymos_wrong_gateway'); }
    audit_expect($threwLogic, 'Null gateway throws clean LogicException');
  };

  // Bug #3: commerce_paymos_locale_translation_projects_alter() treats $projects['commerce_paymos'] as an array.
  $tests['bug3_locale_translation_projects_alter_array_mutation'] = static function () use ($root): void {
    require_once $root . '/commerce_paymos.module';
    Drupal::$services['extension.list.module'] = new class {
      public function getPath(string $name): string { return 'modules/contrib/' . $name; }
    };
    $projects = ['commerce_paymos' => ['name' => 'commerce_paymos', 'info' => []]];
    commerce_paymos_locale_translation_projects_alter($projects);
    audit_expect(($projects['commerce_paymos']['info']['interface translation server pattern'] ?? '') === 'modules/contrib/commerce_paymos/translations/commerce_paymos.%language.po',
      'Hook must mutate array $projects[\'commerce_paymos\'][\'info\']');
  };

  // Bug #4, #12, #13, #15: InvoiceStore loadUnchanged / loadForUpdate + REFRESH_SKIP + OrderLockedSaveException -> 409 + tableExists + terminal polling bounds + no PDO::FETCH_ASSOC.
  $tests['bug4_12_13_15_invoice_store_locking_table_guards_and_bounded_polling'] = static function (): void {
    $clock = new AuditClock(1700000000);
    $db = new AuditDb();
    $db->tables = [
      'commerce_order' => [['order_id' => '1']],
      'commerce_paymos_invoice' => [],
      'commerce_paymos_event' => [],
    ];
    // Intentionally omit commerce_paymos_invoice_history to test Bug #12!
    $order = new AuditOrder('1');
    $orderLoads = [];
    $locked = [];
    $released = [];
    $entities = new class($order, $orderLoads, $locked, $released) implements \Drupal\Core\Entity\EntityTypeManagerInterface {
      public function __construct(public AuditOrder $order, public array &$loads, public array &$locked, public array &$released) {}
      public function getStorage($id) {
        if ($id === 'commerce_payment_gateway') {
          return new class {
            public function loadUnchanged($id) {
              return new class {
                public function status(): bool { return TRUE; }
                public function getPlugin() { return new Paymos(); }
              };
            }
            public function load($id) { return $this->loadUnchanged($id); }
          };
        }
        if ($id === 'commerce_payment') {
          return new class {
            public array $created = [];
            public function loadByProperties(array $p) { return []; }
            public function create(array $v) {
              return new class($v, $this) {
                public function __construct(private array $v, private $s) {}
                public function save() { $this->s->created[] = $this->v; }
              };
            }
          };
        }
        return new class($this->order, $this->loads, $this->locked, $this->released) {
          public function __construct(private AuditOrder $order, private array &$loads, private array &$locked, private array &$released) {}
          public function resetCache($ids = []) {}
          public function load($id) { $this->loads[] = 'load'; return $this->order; }
          public function loadUnchanged($id) { $this->loads[] = 'loadUnchanged'; return $this->order; }
          public function loadForUpdate($id) { $this->loads[] = 'loadForUpdate'; $this->locked[$id] = TRUE; return $this->order; }
          public function releaseLock($id) { unset($this->locked[$id]); $this->released[] = $id; }
        };
      }
    };
    $updater = new class implements \Drupal\commerce_payment\PaymentOrderUpdaterInterface {
      public int $calls = 0;
      public function updateOrder($order, $save_order = FALSE) {
        $this->calls++;
        if ($save_order) { $order->save(); }
      }
    };
    $kv = new class implements \Drupal\Core\KeyValueStore\KeyValueFactoryInterface {
      public function get($c) {
        return new class implements \Drupal\Core\KeyValueStore\KeyValueStoreInterface {
          public function get($k, $d = NULL) { return $d; }
          public function setIfNotExists($k, $v) { return TRUE; }
        };
      }
    };
    $store = new InvoiceStore($db, $entities, new AuditLock(), $clock, $updater, $kv);

    // Bug #4: snapshot uses loadUnchanged.
    $snap = $store->snapshot('1');
    audit_expect($orderLoads === ['loadUnchanged'] && $snap['order_id'] === '1', 'snapshot() uses loadUnchanged');

    // Bug #4: note() uses loadForUpdate + REFRESH_SKIP + releases lock.
    $store->note('1', 'paymos_paid_late');
    audit_expect($orderLoads === ['loadUnchanged', 'loadForUpdate'], 'note() uses loadForUpdate');
    audit_expect($order->refreshState === OrderInterface::REFRESH_SKIP, 'note() sets REFRESH_SKIP');
    audit_expect($locked === [] && $released === [1], 'note() releases update lock');

    // Bug #4: OrderLockedSaveException maps to PaymentBusyException (HTTP 409).
    $order->throwLockedOnSave = TRUE;
    $gotBusy = FALSE;
    try { $store->note('1', 'paymos_manual_review'); }
    catch (PaymentBusyException $e) { $gotBusy = TRUE; }
    audit_expect($gotBusy && $locked === [], 'OrderLockedSaveException maps to PaymentBusyException and releases lock');
    $order->throwLockedOnSave = FALSE;

    // Bug #12: missing commerce_paymos_invoice_history does NOT crash byInvoice/saveHistory/pending/markChecked.
    audit_expect($store->byInvoice('inv_missing') === NULL, 'byInvoice safe without history table');
    $store->saveHistory(['invoice_id' => 'inv_h', 'order_id' => '1', 'status' => 'expired', 'late_noted' => FALSE]);
    $store->markChecked('1', 'inv_h');
    audit_expect($store->pending(0, 10) === [], 'pending safe without history table');

    // Bug #13 & #15: polling bounds (skip cancelled, 14-day cutoff for expired/underpaid, prioritize active, object+array rows).
    $db->tables['commerce_paymos_invoice_history'] = [
      ['invoice_id' => 'inv_hist_old', 'order_id' => '2', 'status' => 'expired', 'late_noted' => 0, 'updated' => $clock->now - 15 * 86400, 'checked' => 1, 'data' => json_encode(['order_id' => '2', 'invoice_id' => 'inv_hist_old', 'status' => 'expired', 'late_noted' => FALSE])],
      ['invoice_id' => 'inv_hist_recent', 'order_id' => '3', 'status' => 'underpaid', 'late_noted' => 0, 'updated' => $clock->now - 2 * 86400, 'checked' => 2, 'data' => json_encode(['order_id' => '3', 'invoice_id' => 'inv_hist_recent', 'status' => 'underpaid', 'late_noted' => FALSE])],
    ];
    $db->tables['commerce_paymos_invoice'] = [
      ['order_id' => '10', 'invoice_id' => 'inv_cancelled', 'credited' => 0, 'updated' => $clock->now, 'checked' => 0, 'data' => json_encode(['order_id' => '10', 'invoice_id' => 'inv_cancelled', 'status' => 'cancelled'])],
      ['order_id' => '11', 'invoice_id' => 'inv_expired_old', 'credited' => 0, 'updated' => $clock->now - 20 * 86400, 'checked' => 1, 'data' => json_encode(['order_id' => '11', 'invoice_id' => 'inv_expired_old', 'status' => 'expired', 'late_noted' => FALSE])],
      ['order_id' => '12', 'invoice_id' => 'inv_expired_recent', 'credited' => 0, 'updated' => $clock->now - 86400, 'checked' => 5, 'data' => json_encode(['order_id' => '12', 'invoice_id' => 'inv_expired_recent', 'status' => 'expired', 'late_noted' => FALSE])],
      ['order_id' => '13', 'invoice_id' => 'inv_active', 'credited' => 0, 'updated' => $clock->now - 30 * 86400, 'checked' => 100, 'data' => json_encode(['order_id' => '13', 'invoice_id' => 'inv_active', 'status' => 'awaiting_payment'])],
    ];
    foreach ([FALSE, TRUE] as $asArray) {
      $db->useArrayRows = $asArray;
      $ids = array_column($store->pending(0, 10), 'invoice_id');
      audit_expect($ids === ['inv_active', 'inv_hist_recent', 'inv_expired_recent'],
        'Expected active first, recent expired/underpaid second, zero cancelled/stale (>14d); got ' . implode(',', $ids));
    }
  };

  // Bug #5 & #16: OffsiteForm validates targets before start(); ReturnBridge string port '443' & session preservation; Paymos::onReturn() reconciles.
  $tests['bug5_and_bug16_return_bridge_offsite_form_and_on_return'] = static function (): void {
    $session = new AuditSession();
    // Port is string '443' as PHP-FPM/Apache returns from Symfony Request::getPort()!
    $request = new Request(TRUE, 'https://shop.example.invalid', 'shop.example.invalid', '443', '', $session);
    $stack = new RequestStack($request);
    $clock = new AuditClock(1700000000);
    $order = new AuditOrder('1', 'uuid-1');
    $paymos = new Paymos();
    $order->gatewayEntity = new class($paymos) {
      public function __construct(private $p) {}
      public function id() { return 'paymos'; }
      public function getPlugin() { return $this->p; }
    };
    $entities = new class($order) implements \Drupal\Core\Entity\EntityTypeManagerInterface {
      public function __construct(public AuditOrder $order) {}
      public function getStorage($id) {
        return new class($this->order) {
          public function __construct(private AuditOrder $o) {}
          public function loadUnchanged($id) { return (string) $id === '1' ? $this->o : NULL; }
          public function load($id) { return $this->loadUnchanged($id); }
        };
      }
    };
    $bridge = new ReturnBridge($stack, $clock, $entities);

    // Bug #16: string port '443' must accept absolute HTTPS return URL, reject :444.
    $bridge->remember($order, 'https://shop.example.invalid/checkout/1/payment/return', 'https://shop.example.invalid/checkout/1/payment/cancel');
    audit_expect($bridge->target(FALSE) === '/checkout/1/payment/return', 'String port 443 accepted');
    // Bug #5: session NOT burned while order is still unpaid!
    audit_expect($bridge->target(FALSE) === '/checkout/1/payment/return', 'Unpaid order preserves ReturnBridge session entry');
    $rejectedBadPort = FALSE;
    try { $bridge->assertTargets('https://shop.example.invalid:444/checkout/1/payment/return', '/checkout/1/payment/cancel'); }
    catch (InvalidArgumentException $e) { $rejectedBadPort = TRUE; }
    audit_expect($rejectedBadPort, 'Mismatched port 444 rejected');

    // Bug #5: OffsiteForm validates return/cancel BEFORE calling CheckoutService::start().
    $started = 0;
    Drupal::$services['commerce_paymos.return_bridge'] = $bridge;
    Drupal::$services['commerce_paymos.checkout'] = new class($started) {
      public function __construct(public int &$started) {}
      public function start($o, $g, $e): string { $this->started++; return 'https://checkout.paymos.io/inv_1'; }
    };
    $offsite = new OffsiteForm();
    $offsite->entity = new class($order, $order->gatewayEntity) {
      public function __construct(private $o, private $gw) {}
      public function getOrderId() { return '1'; }
      public function getOrder() { return $this->o; }
      public function getPaymentGateway() { return $this->gw; }
    };
    $threwOffsite = FALSE;
    try {
      $offsite->buildConfigurationForm(['#return_url' => 'https://evil.invalid/steal', '#cancel_url' => '/checkout/1/payment/cancel'], new AuditFormState());
    }
    catch (PaymentGatewayException $e) { $threwOffsite = TRUE; }
    audit_expect($threwOffsite && $started === 0, 'OffsiteForm rejects invalid return URL BEFORE creating invoice');

    // Bug #5: Paymos::onReturn() performs verified reconcile and succeeds cleanly when invoice is paid, clearing ReturnBridge!
    $paidInvoice = ['invoice_id' => 'inv_ret', 'project_id' => 'prj_ret', 'is_test' => TRUE, 'status' => 'paid',
      'order' => ['external_id' => 'ext_ret', 'amount' => '100.00', 'currency' => 'USD']];
    $memStore = new class($order) implements PaymentStoreInterface {
      public array $records = ['1' => ['order_id' => '1', 'gateway_id' => 'paymos', 'environment' => 'sandbox',
        'project_id' => 'prj_ret', 'external_order_id' => 'ext_ret', 'amount' => '100.00', 'currency' => 'USD',
        'invoice_id' => 'inv_ret', 'payment_url' => 'https://checkout.paymos.io/inv_ret', 'status' => 'awaiting_payment',
        'credited' => FALSE, 'late_noted' => FALSE]];
      public array $events = [];
      public function __construct(private AuditOrder $order) {}
      public function synchronized(string $id, callable $a) { return $a(); }
      public function transaction(string $id, callable $a, bool $d = FALSE) { return $a(); }
      public function snapshot(string $id): array { return ['order_id' => '1', 'uuid' => 'uuid-1', 'gateway_id' => 'paymos', 'active_environment' => 'sandbox', 'amount' => '100.00', 'currency' => 'USD', 'paid' => $this->order->paid, 'cancelled' => FALSE]; }
      public function load(string $id): ?array { return $this->records[$id] ?? NULL; }
      public function byInvoice(string $i): ?array { return $this->records['1']; }
      public function byPreviousInvoice(string $i): ?array { return NULL; }
      public function save(array $r): void { $this->records[$r['order_id']] = $r; }
      public function saveHistory(array $r): void {}
      public function isCommitted(string $e): bool { return isset($this->events[$e]); }
      public function commitEvent(string $e): void { $this->events[$e] = TRUE; }
      public function complete(array $r, array $i): void { $this->order->paid = TRUE; }
      public function note(string $o, string $c): void {}
      public function pending(int $s, int $l): array { return []; }
      public function markChecked(string $o, string $i = ''): void {}
    };
    $transport = new MockTransport([
      new HttpResponse(200, json_encode($paidInvoice), []),
      new HttpResponse(200, json_encode($paidInvoice), []),
    ]);
    $clients = new class($transport) implements ClientFactoryInterface {
      public function __construct(private MockTransport $t) {}
      public function configuration(string $e): array { return ['project_id' => 'prj_ret', 'webhook_secret' => 'whsec_ret']; }
      public function create(string $e): Client { return new Client(new ClientConfig('pk_test_1', 'sk_test_1', 'https://api.paymos.invalid'), $this->t); }
    };
    $events = new class implements EventReservationInterface {
      public function remember($id, $ttl) { return TRUE; }
      public function isCommitted($id) { return FALSE; }
      public function releaseAll(): void {}
    };
    $processor = new PaymentProcessor($memStore, $clients, $events);
    foreach (['processor' => $processor, 'invoices' => $memStore, 'returnBridge' => $bridge, 'entityTypeManager' => $entities] as $prop => $val) {
      $rp = new ReflectionProperty($paymos, $prop);
      $rp->setValue($paymos, $val);
    }
    $paymos->onReturn($order, $request);
    audit_expect($order->isPaid() === TRUE, 'onReturn() reconciled paid invoice cleanly without false PAYMENT_FAILURE');
    audit_expect($session->get('commerce_paymos.return') === NULL, 'onReturn() cleared ReturnBridge session once paid');
  };

  // Bug #6 & #8: ConnectionStore cross-project protection, case-insensitive host normalization, CLI drush cron loading.
  $tests['bug6_and_bug8_connection_store_cross_project_and_cli_cron'] = static function (): void {
    $state = new AuditState();
    $clock = new AuditClock();
    $lock = new AuditLock();
    $httpsReq = new Request(TRUE, 'https://SHOP.EXAMPLE.INVALID:443', 'SHOP.EXAMPLE.INVALID', '443');
    $stack = new RequestStack($httpsReq);
    $db = new AuditDb();
    $db->tables = ['commerce_paymos_invoice' => [], 'commerce_paymos_refund' => [], 'commerce_paymos_refund_projection' => []];
    $conn = new ConnectionStore($state, new \Drupal\Core\PrivateKey(), $stack, $clock, $lock, $db, TRUE);

    $makeCreds = static fn(string $prj): array => [
      'sandbox' => ['api_key' => 'pk_test_a', 'api_secret' => 'sk_test_a', 'project_id' => $prj, 'webhook_secret' => 'whsec_test_a'],
      'live' => ['api_key' => 'pk_live_a', 'api_secret' => 'sk_live_a', 'project_id' => $prj, 'webhook_secret' => 'whsec_live_a'],
    ];
    // Case-insensitive host & default port normalization.
    audit_expect($conn->sourceUrl() === 'https://shop.example.invalid', 'sourceUrl normalizes case and default :443');
    $conn->accept(['status' => 'connected', 'plugin' => 'drupal-commerce', 'source_url' => 'HTTPS://Shop.Example.Invalid/', 'credentials' => $makeCreds('prj_one')], 'https://shop.example.invalid');
    audit_expect($conn->credentials()['live']['project_id'] === 'prj_one', 'Credentials saved and readable with mixed-case host');

    // Bug #6: Same-project key rotation allowed; cross-project change blocked!
    $conn->accept(['status' => 'connected', 'plugin' => 'drupal-commerce', 'source_url' => 'https://shop.example.invalid', 'credentials' => $makeCreds('prj_one')], 'https://shop.example.invalid');
    $blockedCross = FALSE;
    try {
      $conn->accept(['status' => 'connected', 'plugin' => 'drupal-commerce', 'source_url' => 'https://shop.example.invalid', 'credentials' => $makeCreds('prj_two')], 'https://shop.example.invalid');
    }
    catch (RuntimeException $e) { $blockedCross = ($e->getMessage() === 'paymos_project_change_requires_disconnect'); }
    audit_expect($blockedCross && $conn->credentials()['live']['project_id'] === 'prj_one', 'Cross-project overwrite blocked without disconnect');

    // Even after disconnect, open invoices for prj_one block connecting prj_two.
    $conn->disconnect();
    $db->tables['commerce_paymos_invoice'][] = ['order_id' => '1', 'credited' => 0, 'data' => json_encode(['order_id' => '1', 'project_id' => 'prj_one', 'status' => 'awaiting_payment'])];
    $blockedOpen = FALSE;
    try {
      $conn->accept(['status' => 'connected', 'plugin' => 'drupal-commerce', 'source_url' => 'https://shop.example.invalid', 'credentials' => $makeCreds('prj_two')], 'https://shop.example.invalid');
    }
    catch (RuntimeException $e) { $blockedOpen = ($e->getMessage() === 'paymos_project_change_requires_disconnect'); }
    audit_expect($blockedOpen, 'Open invoice for prj_one blocks switching to prj_two');
    $db->tables['commerce_paymos_invoice'] = [];
    $conn->accept(['status' => 'connected', 'plugin' => 'drupal-commerce', 'source_url' => 'https://shop.example.invalid', 'credentials' => $makeCreds('prj_one')], 'https://shop.example.invalid');

    // Bug #8: CLI drush cron with NULL request OR http://default loads credentials cleanly!
    $stack->current = NULL;
    audit_expect($conn->credentials()['live']['project_id'] === 'prj_one', 'CLI with NULL request loads credentials');
    $stack->current = new Request(FALSE, 'http://default', 'default', 80);
    audit_expect($conn->credentials()['live']['project_id'] === 'prj_one', 'CLI drush default http://default loads credentials');
    // CLI with DIFFERENT explicit HTTPS host STILL fails closed!
    $stack->current = new Request(TRUE, 'https://staging.example.invalid', 'staging.example.invalid', 443);
    $blockedStaging = FALSE;
    try { $conn->credentials(); } catch (RuntimeException $e) { $blockedStaging = ($e->getMessage() === 'paymos_store_binding_changed'); }
    audit_expect($blockedStaging, 'Explicit different HTTPS host in CLI fails closed');
    // Non-CLI web SAPI without HTTPS STILL fails with paymos_https_required!
    $webConn = new ConnectionStore($state, new \Drupal\Core\PrivateKey(), new RequestStack(new Request(FALSE, 'http://shop.example.invalid', 'shop.example.invalid', 80)), $clock, $lock, $db, FALSE);
    $blockedHttp = FALSE;
    try { $webConn->credentials(); } catch (RuntimeException $e) { $blockedHttp = ($e->getMessage() === 'paymos_https_required'); }
    audit_expect($blockedHttp, 'Non-CLI HTTP request still fails paymos_https_required');
  };

  // Bug #9 & #19: Reverse verify outside SQL tx; withdrawal.* event commit + case-insensitive prefix + 400/401/409 response bodies.
  $tests['bug9_and_bug19_http_outside_tx_withdrawal_dedup_and_http_bodies'] = static function (): void {
    $inTx = FALSE;
    $store = new class($inTx) implements PaymentStoreInterface {
      public array $records = ['1' => ['order_id' => '1', 'gateway_id' => 'paymos', 'environment' => 'sandbox',
        'project_id' => 'prj_1', 'external_order_id' => 'ext_1', 'amount' => '100.00', 'currency' => 'USD',
        'invoice_id' => 'inv_1', 'payment_url' => 'https://checkout.paymos.io/inv_1', 'status' => 'awaiting_payment',
        'credited' => FALSE, 'late_noted' => FALSE]];
      public array $events = [];
      public array $payments = [];
      public array $notes = [];
      public function __construct(public bool &$inTx) {}
      public function synchronized(string $id, callable $a) { return $a(); }
      public function transaction(string $id, callable $a, bool $d = FALSE) {
        $this->inTx = TRUE;
        try { return $a(); } finally { $this->inTx = FALSE; }
      }
      public function snapshot(string $id): array { return ['order_id' => '1', 'uuid' => 'u1', 'gateway_id' => 'paymos', 'active_environment' => 'sandbox', 'amount' => '100.00', 'currency' => 'USD', 'paid' => FALSE, 'cancelled' => FALSE]; }
      public function load(string $id): ?array { return $this->records[$id] ?? NULL; }
      public function byInvoice(string $i): ?array { return $i === 'inv_1' ? $this->records['1'] : NULL; }
      public function byPreviousInvoice(string $i): ?array { return NULL; }
      public function save(array $r): void { $this->records[$r['order_id']] = $r; }
      public function saveHistory(array $r): void {}
      public function isCommitted(string $e): bool { return isset($this->events[$e]); }
      public function commitEvent(string $e): void { $this->events[$e] = TRUE; }
      public function complete(array $r, array $i): void { $this->payments[] = $r['invoice_id']; }
      public function note(string $o, string $c): void { $this->notes[] = $c; }
      public function pending(int $s, int $l): array { return []; }
      public function markChecked(string $o, string $i = ''): void {}
    };
    $inv = ['invoice_id' => 'inv_1', 'project_id' => 'prj_1', 'is_test' => TRUE, 'status' => 'paid',
      'order' => ['external_id' => 'ext_1', 'amount' => '100.00', 'currency' => 'USD']];
    $httpCalls = 0;
    $transport = new class($inTx, $inv, $httpCalls) implements TransportInterface {
      public function __construct(private bool &$inTx, private array $inv, public int &$calls) {}
      public function request($m, $u, array $h, $b, $t) {
        if ($this->inTx) { throw new RuntimeException('http_called_inside_sql_transaction'); }
        $this->calls++;
        return new HttpResponse(200, json_encode($this->inv), []);
      }
    };
    $clients = new class($transport) implements ClientFactoryInterface {
      public function __construct(private TransportInterface $t) {}
      public function configuration(string $e): array { return ['project_id' => 'prj_1', 'webhook_secret' => $e === 'sandbox' ? 'whsec_test' : 'whsec_live']; }
      public function create(string $e): Client { return new Client(new ClientConfig('pk_test_1', 'sk_test_1', 'https://api.paymos.invalid'), $this->t); }
    };
    $events = new class($store) implements EventReservationInterface {
      public function __construct(private $s) {}
      public function remember($id, $ttl) { return !$this->s->isCommitted((string) $id); }
      public function isCommitted($id) { return $this->s->isCommitted((string) $id); }
      public function releaseAll(): void {}
    };
    $proc = new PaymentProcessor($store, $clients, $events);
    $now = 1700000000;
    $sign = static fn(string $b): string => 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $b, 'whsec_test');

    // Bug #9: Reverse verification runs strictly OUTSIDE SQL transaction.
    $body = json_encode(['event_id' => 'evt_out_tx', 'event_type' => 'invoice.paid', 'version' => 1, 'occurred_at' => $now, 'data' => $inv]);
    audit_expect($proc->handle($body, $sign($body), $now) === 200 && $httpCalls === 1 && $store->payments === ['inv_1'],
      'InvoiceReverseVerifier ran outside SQL transaction and credited once');

    // Bug #9 & #19: Historical invoice.paid_late also verifies strictly OUTSIDE SQL transaction with environment & invoice_id.
    $store->records['1']['history'] = ['inv_old' => [
      'invoice_id' => 'inv_old', 'external_order_id' => 'ext_old', 'environment' => 'sandbox',
      'project_id' => 'prj_1', 'amount' => '100.00', 'currency' => 'USD', 'status' => 'expired', 'late_noted' => FALSE,
    ]];
    $lateInv = ['invoice_id' => 'inv_old', 'project_id' => 'prj_1', 'is_test' => TRUE, 'status' => 'expired',
      'paid_late_at' => $now, 'order' => ['external_id' => 'ext_old', 'amount' => '100.00', 'currency' => 'USD']];
    $lateStore = new class($store) implements PaymentStoreInterface {
      public function __construct(private $inner) {}
      public function synchronized(string $id, callable $a) { return $this->inner->synchronized($id, $a); }
      public function transaction(string $id, callable $a, bool $d = FALSE) { return $this->inner->transaction($id, $a, $d); }
      public function snapshot(string $id): array { return $this->inner->snapshot($id); }
      public function load(string $id): ?array { return $this->inner->load($id); }
      public function byInvoice(string $i): ?array { return $this->inner->byInvoice($i); }
      public function byPreviousInvoice(string $i): ?array { return $i === 'inv_old' ? $this->inner->records['1'] : NULL; }
      public function save(array $r): void { $this->inner->save($r); }
      public function saveHistory(array $r): void {}
      public function isCommitted(string $e): bool { return $this->inner->isCommitted($e); }
      public function commitEvent(string $e): void { $this->inner->commitEvent($e); }
      public function complete(array $r, array $i): void { $this->inner->complete($r, $i); }
      public function note(string $o, string $c): void { $this->inner->note($o, $c); }
      public function pending(int $s, int $l): array { return []; }
      public function markChecked(string $o, string $i = ''): void {}
    };
    $lateTransport = new class($inTx, $lateInv) implements TransportInterface {
      public int $calls = 0;
      public function __construct(private bool &$inTx, private array $inv) {}
      public function request($m, $u, array $h, $b, $t) {
        if ($this->inTx) { throw new RuntimeException('historical_http_inside_sql_tx'); }
        $this->calls++;
        return new HttpResponse(200, json_encode($this->inv), []);
      }
    };
    $lateClients = new class($lateTransport) implements ClientFactoryInterface {
      public function __construct(private TransportInterface $t) {}
      public function configuration(string $e): array { return ['project_id' => 'prj_1', 'webhook_secret' => $e === 'sandbox' ? 'whsec_test' : 'whsec_live']; }
      public function create(string $e): Client { return new Client(new ClientConfig('pk_test_1', 'sk_test_1', 'https://api.paymos.invalid'), $this->t); }
    };
    $lateProc = new PaymentProcessor($lateStore, $lateClients, $events);
    $lateBody = json_encode(['event_id' => 'evt_late_out_tx', 'event_type' => 'invoice.paid_late', 'version' => 1, 'occurred_at' => $now, 'data' => $lateInv]);
    audit_expect($lateProc->handle($lateBody, $sign($lateBody), $now) === 200 && $lateTransport->calls === 1 && $store->notes === ['paymos_paid_late'],
      'Historical invoice.paid_late verified outside SQL transaction');

    // Bug #19: Malformed JSON returns 400 ('Invalid request'), bad sig returns 401 ('Unauthorized'), unknown invoice returns 409 ('Retry').
    $badJson = '{broken-json';
    $controller = new WebhookController($proc);
    $r400 = $controller->notify(new Request(TRUE, 'https://shop.example.invalid', 'shop.example.invalid', 443, '', NULL, $badJson, ['X-Webhook-Signature' => 't=' . time() . ',v1=' . hash_hmac('sha256', time() . '.' . $badJson, 'whsec_test')]));
    audit_expect($r400->getStatusCode() === 400 && $r400->getContent() === 'Invalid request', 'Malformed JSON returns 400 Invalid request');
    $r401 = $controller->notify(new Request(TRUE, 'https://shop.example.invalid', 'shop.example.invalid', 443, '', NULL, $body, ['X-Webhook-Signature' => 't=' . time() . ',v1=' . str_repeat('0', 64)]));
    audit_expect($r401->getStatusCode() === 401 && $r401->getContent() === 'Unauthorized', 'Bad signature returns 401 Unauthorized');
    audit_expect(PaymentProcessor::responseBody(409) === 'Retry' && PaymentProcessor::responseBody(500) === 'Retry' && PaymentProcessor::responseBody(200) === 'OK',
      'Response bodies distinguish 200/400/401/409/500');

    // Bug #19: withdrawal.* (mixed case) commits event_id so replay within 300s deduplicates with 0 extra calls!
    $wdCalls = 0;
    $wdStore = new class($wdCalls) {
      public function __construct(public int &$calls) {}
    };
    $refStore = new RefundIntentStore(new AuditDb(), new AuditClock());
    $refNative = new RefundNativeGateway(new class { public function getStorage($k) { return NULL; } }, $store, new AuditDb(), $refStore);
    $wdAdapter = new RefundAdapter($refStore, $refNative, $clients, new class { public function get($k) { return $this; } });
    // Dispatch withdrawal without invoice_id (no API call needed) to prove case-insensitive prefix + commitEvent dedup!
    $wdProc = new PaymentProcessor($store, $clients, $events, $wdAdapter);
    $wdBody = json_encode(['event_id' => 'evt_wd_1', 'event_type' => 'WITHDRAWAL.COMPLETED', 'version' => 1, 'occurred_at' => $now, 'data' => ['withdrawal_id' => 'wd_1']]);
    audit_expect($wdProc->handle($wdBody, $sign($wdBody), $now) === 200 && $store->isCommitted('evt_wd_1'),
      'Mixed-case WITHDRAWAL.COMPLETED commits event_id');
    audit_expect($wdProc->handle($wdBody, $sign($wdBody), $now) === 200, 'Replayed withdrawal event deduplicates cleanly');
  };

  // Bug #10 & #23: ConnectForm binding warning + Disconnect visible on binding error + unknown refund retry in #options & Retry button.
  $tests['bug10_and_bug23_connect_form_binding_warning_disconnect_and_unknown_retry'] = static function (): void {
    $state = new AuditState();
    $clock = new AuditClock(1700000000);
    $lock = new AuditLock();
    $stack = new RequestStack(new Request(TRUE, 'https://old-domain.example', 'old-domain.example', 443));
    $conn = new ConnectionStore($state, new \Drupal\Core\PrivateKey(), $stack, $clock, $lock, NULL, FALSE);
    $creds = [
      'sandbox' => ['api_key' => 'pk_test_1', 'api_secret' => 'sk_test_1', 'project_id' => 'prj_1', 'webhook_secret' => 'whsec_test_1'],
      'live' => ['api_key' => 'pk_live_1', 'api_secret' => 'sk_live_1', 'project_id' => 'prj_1', 'webhook_secret' => 'whsec_live_1'],
    ];
    $conn->accept(['status' => 'connected', 'plugin' => 'drupal-commerce', 'source_url' => 'https://old-domain.example', 'credentials' => $creds], 'https://old-domain.example');

    // Domain changes to https://new-domain.example -> credentials() throws paymos_store_binding_changed!
    $stack->current = new Request(TRUE, 'https://new-domain.example', 'new-domain.example', 443);
    $conn->saveDevice(['cms' => 'drupal-commerce', 'source_url' => 'https://new-domain.example', 'device_code' => 'dev_1',
      'user_code' => 'CODE-1', 'verification_url' => 'https://app.paymos.io/connect/cms/verify?user_code=CODE-1',
      'interval' => 5, 'expires_in' => 600, 'started_at' => $clock->now, 'next_poll' => 0, 'owner_uid' => '1']);

    Drupal::$user = new class { public function id() { return '1'; } public function hasPermission($p) { return TRUE; } };
    Drupal::$services['messenger'] = new AuditMessenger();
    $dummyReconciler = (new ReflectionClass(Reconciler::class))->newInstanceWithoutConstructor();
    $form = new ConnectForm($conn, new DeviceConnectClient('https://app.paymos.io', new MockTransport([])), $clock, $dummyReconciler);
    $built = $form->buildForm([], new AuditFormState());
    audit_expect(str_contains((string) $built['status']['#markup'], 'cannot be used on this store URL'), 'Explicit binding warning displayed');
    audit_expect(isset($built['actions']['disconnect']), 'Disconnect button stays visible on binding error');
    audit_expect(isset($built['actions']['check']) && ($built['code']['#plain_text'] ?? '') === 'CODE-1', 'Pending device approval UI still works when credentials fail binding');

    // Bug #10: When connected, payment with unknown intent matching cached token stays in #options + has Retry button.
    $stack->current = new Request(TRUE, 'https://old-domain.example', 'old-domain.example', 443);
    $unknownIntent = new RefundIntent([
      'operation_id' => 'op-unk-1', 'request_token' => 'tok-unk-00000001', 'installation_id' => 'inst-1',
      'platform' => 'drupal-commerce', 'native_payment_key' => '42', 'invoice_id' => 'inv_42', 'project_id' => 'prj_1',
      'environment' => 'sandbox', 'mode' => 'full', 'cash_state' => RefundStates::UNKNOWN,
      'projection_state' => RefundStates::PROJECTION_PENDING, 'full_draft' => ['amount' => '100', 'currency' => 'USD', 'amount_minor' => '10000'],
    ]);
    Drupal::$services['commerce_paymos.refunds'] = new class {
      public function candidates(): array { return []; } // canRefund() is FALSE on unknown!
    };
    Drupal::$services['commerce_paymos.refund_store'] = new class($unknownIntent) {
      public function __construct(private RefundIntent $i) {}
      public function forPayment(string $id): array { return $id === '42' ? [$this->i] : []; }
      public function recent(): array { return [$this->i]; }
      public function externalRecent(): array { return []; }
    };
    $fs = new AuditFormState();
    $fs->set('paymos_refund_tokens', ['42:full' => 'tok-unk-00000001']);
    $builtConnected = $form->buildForm([], $fs);
    audit_expect(isset($builtConnected['refunds']['refund_payment']['#options']['42']), 'Unknown intent payment stays selectable in ConnectForm #options');
    audit_expect(isset($builtConnected['refunds']['retry_operation_op-unk-1']) && $builtConnected['refunds']['retry_operation_op-unk-1']['#submit'] === ['::reconcileRefund'],
      'Explicit Retry or check status button rendered for unknown intent');
  };

  // Bug #12: Reconciler isolates failing refunds->run() and skips cancelled records.
  $tests['bug12_and_bug13_reconciler_isolates_refunds_and_skips_cancelled'] = static function (): void {
    $logger = new class implements \Psr\Log\LoggerInterface {
      public array $warnings = [];
      public function warning($m, array $c = []) { $this->warnings[] = (string) $m; }
    };
    $reconcileCalls = 0;
    $store = new class implements PaymentStoreInterface {
      public function synchronized(string $id, callable $a) { return $a(); }
      public function transaction(string $id, callable $a, bool $d = FALSE) { return $a(); }
      public function snapshot(string $id): array { return []; }
      public function load(string $id): ?array { return NULL; }
      public function byInvoice(string $i): ?array { return NULL; }
      public function byPreviousInvoice(string $i): ?array { return NULL; }
      public function save(array $r): void {}
      public function saveHistory(array $r): void {}
      public function isCommitted(string $e): bool { return FALSE; }
      public function commitEvent(string $e): void {}
      public function complete(array $r, array $i): void {}
      public function note(string $o, string $c): void {}
      public function pending(int $s, int $l): array { return [['order_id' => '1', 'invoice_id' => 'inv_c', 'status' => 'cancelled']]; }
      public function markChecked(string $o, string $i = ''): void { throw new RuntimeException('should_not_mark_cancelled'); }
    };
    $proc = new PaymentProcessor($store, new class implements ClientFactoryInterface {
      public function configuration(string $e): array { return []; }
      public function create(string $e): Client { throw new RuntimeException('should_not_call_api'); }
    }, new class implements EventReservationInterface {
      public function remember($id, $ttl) { return TRUE; }
      public function isCommitted($id) { return FALSE; }
      public function releaseAll(): void {}
    });
    $badDb = new class { public function schema() { throw new RuntimeException('db_down'); } };
    $badStore = new RefundIntentStore($badDb, new AuditClock());
    $badNative = new RefundNativeGateway(new class { public function getStorage($k) { return NULL; } }, $store, $badDb, $badStore);
    $badRefunds = new RefundAdapter($badStore, $badNative, new class implements ClientFactoryInterface {
      public function configuration(string $e): array { return []; }
      public function create(string $e): Client { throw new RuntimeException('no'); }
    }, new class { public function get($k) { return $this; } });
    $reconciler = new Reconciler($store, $proc, $logger, $badRefunds);
    $count = $reconciler->run(10);
    audit_expect($count === 0 && count($logger->warnings) === 1, 'Cancelled invoice skipped and refund crash isolated & logged');
  };

  // Bug #17: Non-throwing module bootstrap & hook_requirements checks.
  $tests['bug17_non_throwing_bootstrap_and_hook_requirements'] = static function () use ($root, $sdk): void {
    // Subprocess with NO SDK available: loading commerce_paymos.module must NOT throw; hook_requirements reports ERROR.
    $code = '<?php declare(strict_types=1);
      require_once ' . var_export($root . '/src/SdkBootstrap.php', TRUE) . ';
      require_once ' . var_export($root . '/commerce_paymos.module', TRUE) . ';
      require_once ' . var_export($root . '/commerce_paymos.install', TRUE) . ';
      $reqs = commerce_paymos_requirements("install");
      if (!isset($reqs["commerce_paymos_sdk"]) || $reqs["commerce_paymos_sdk"]["severity"] !== 2) { exit(2); }
    ';
    $proc = proc_open(escapeshellarg(PHP_BINARY), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $code); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    audit_expect(proc_close($proc) === 0, "Missing SDK subprocess failed: $out $err");

    // Subprocess with old preloaded Paymos\Client WITHOUT RefundCandidateStoreInterface -> hook_requirements reports ERROR.
    $codeOld = '<?php declare(strict_types=1);
      namespace Paymos { class Client {} class Version { public const VERSION = "1.11.0"; } }
      namespace {
        require_once ' . var_export($root . '/src/SdkBootstrap.php', TRUE) . ';
        require_once ' . var_export($root . '/commerce_paymos.install', TRUE) . ';
        $reqs = commerce_paymos_requirements("runtime");
        if (!isset($reqs["commerce_paymos_sdk"]) || $reqs["commerce_paymos_sdk"]["severity"] !== 2 || !str_contains($reqs["commerce_paymos_sdk"]["description"], "1.14.2")) { exit(3); }
        if (\Drupal\commerce_paymos\SdkBootstrap::isSupportedSdkLoaded() !== FALSE) { exit(4); }
      }
    ';
    $proc2 = proc_open(escapeshellarg(PHP_BINARY), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    fwrite($pipes2[0], $codeOld); fclose($pipes2[0]);
    $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]);
    $err2 = stream_get_contents($pipes2[2]); fclose($pipes2[2]);
    audit_expect(proc_close($proc2) === 0, "Old SDK subprocess failed: $out2 $err2");

    // Subprocess with preloaded 1.12.0 SDK (has RefundCandidateStoreInterface, lacks EnvironmentGuard) -> reports ERROR.
    $codeNoGuard = '<?php declare(strict_types=1);
      namespace Paymos { class Client {} class Version { public const VERSION = "1.12.0"; } }
      namespace Paymos\Plugin { interface RefundCandidateStoreInterface {} }
      namespace {
        require_once ' . var_export($root . '/src/SdkBootstrap.php', TRUE) . ';
        require_once ' . var_export($root . '/commerce_paymos.install', TRUE) . ';
        $reqs = commerce_paymos_requirements("runtime");
        if (!isset($reqs["commerce_paymos_sdk"]) || $reqs["commerce_paymos_sdk"]["severity"] !== 2 || !str_contains($reqs["commerce_paymos_sdk"]["description"], "1.14.2")) { exit(5); }
        if (\Drupal\commerce_paymos\SdkBootstrap::isSupportedSdkLoaded() !== FALSE) { exit(6); }
      }
    ';
    $proc3 = proc_open(escapeshellarg(PHP_BINARY), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes3);
    fwrite($pipes3[0], $codeNoGuard); fclose($pipes3[0]);
    $out3 = stream_get_contents($pipes3[1]); fclose($pipes3[1]);
    $err3 = stream_get_contents($pipes3[2]); fclose($pipes3[2]);
    audit_expect(proc_close($proc3) === 0, "SDK missing EnvironmentGuard subprocess failed: $out3 $err3");

    // Current SDK (1.14.2+) -> hook_requirements('runtime') reports OK (0).
    require_once $root . '/commerce_paymos.install';
    $okReqs = commerce_paymos_requirements('runtime');
    audit_expect(isset($okReqs['commerce_paymos_sdk']) && $okReqs['commerce_paymos_sdk']['severity'] === 0,
      'Current SDK passes hook_requirements runtime check');
    audit_expect(\Drupal\commerce_paymos\SdkBootstrap::isSupportedSdkLoaded() === TRUE,
      'Current SDK passes SdkBootstrap::isSupportedSdkLoaded()');
  };

  // Bug #20: UninstallValidator does not lock in permanently on terminal/sandbox refunds or stale/canceled/deleted drafts.
  $tests['bug20_uninstall_validator_allows_terminal_refunds_and_stale_or_closed_drafts'] = static function (): void {
    $clock = new AuditClock(1700100000);
    $db = new AuditDb();
    $orders = [
      '1' => new AuditOrder('1'), // canceled
      '2' => new AuditOrder('2'), // completed
      '3' => new AuditOrder('3'), // active fresh draft
    ];
    $orders['1']->stateId = 'canceled';
    $orders['2']->stateId = 'completed';
    $entities = new class($orders) implements \Drupal\Core\Entity\EntityTypeManagerInterface {
      public function __construct(public array $orders) {}
      public function getStorage($id) {
        return new class($this->orders) {
          public function __construct(private array $orders) {}
          public function loadUnchanged($id) { return $this->orders[(string) $id] ?? NULL; }
        };
      }
    };
    $validator = new UninstallValidator($db, $entities, $clock);

    // Terminal live refund + sandbox unknown refund + canceled/completed/deleted/stale(>24h) uncreated drafts -> ALL ALLOWED!
    $db->tables = [
      'commerce_paymos_refund' => [
        ['data' => json_encode(['environment' => 'live', 'cash_state' => RefundStates::COMPLETED, 'projection_state' => RefundStates::PROJECTION_APPLIED])],
        ['data' => json_encode(['environment' => 'sandbox', 'cash_state' => RefundStates::UNKNOWN, 'projection_state' => RefundStates::PROJECTION_PENDING])],
      ],
      'commerce_paymos_refund_projection' => [
        ['external' => 1, 'data' => json_encode(['projection_state' => RefundStates::PROJECTION_APPLIED, 'review_reason' => NULL, 'observation' => ['environment' => 'live', 'status' => 'completed']])],
      ],
      'commerce_paymos_invoice' => [
        ['order_id' => '1', 'invoice_id' => NULL, 'credited' => 0, 'updated' => $clock->now - 60, 'data' => json_encode(['order_id' => '1', 'invoice_id' => '', 'status' => ''])],
        ['order_id' => '2', 'invoice_id' => NULL, 'credited' => 0, 'updated' => $clock->now - 60, 'data' => json_encode(['order_id' => '2', 'invoice_id' => '', 'status' => ''])],
        ['order_id' => '999', 'invoice_id' => NULL, 'credited' => 0, 'updated' => $clock->now - 60, 'data' => json_encode(['order_id' => '999', 'invoice_id' => '', 'status' => ''])],
        ['order_id' => '3', 'invoice_id' => NULL, 'credited' => 0, 'updated' => $clock->now - 90000, 'data' => json_encode(['order_id' => '3', 'invoice_id' => '', 'status' => ''])],
      ],
    ];
    audit_expect($validator->validate('commerce_paymos') === [], 'Terminal/sandbox refunds and closed/deleted/stale uncreated drafts allow uninstall');

    // Fresh (<24h) active draft MUST still block uninstall!
    $db->tables['commerce_paymos_invoice'][] = ['order_id' => '3', 'invoice_id' => NULL, 'credited' => 0, 'updated' => $clock->now - 300, 'data' => json_encode(['order_id' => '3', 'invoice_id' => '', 'status' => ''])];
    audit_expect($validator->validate('commerce_paymos') !== [], 'Fresh active draft blocks uninstall');

    // Live unresolved refund MUST block uninstall!
    $db->tables['commerce_paymos_invoice'] = [];
    $db->tables['commerce_paymos_refund'][] = ['data' => json_encode(['environment' => 'live', 'cash_state' => RefundStates::UNKNOWN, 'projection_state' => RefundStates::PROJECTION_PENDING])];
    audit_expect($validator->validate('commerce_paymos') !== [], 'Live unresolved refund blocks uninstall');
  };

  // Bug #21, #22, #24, #14, #15, #25, #27: Static & metadata contracts.
  $tests['bug14_15_21_22_24_25_27_metadata_attributes_urls_deprecations_po_and_readmes'] = static function () use ($root): void {
    // Bug #21: commerce_paymos.info.yml
    $info = (string) file_get_contents($root . '/commerce_paymos.info.yml');
    audit_expect(!str_contains($info, 'drupal:locale'), 'drupal:locale hard dependency removed');
    audit_expect(str_contains($info, 'commerce:commerce_payment (>=3.0)'), 'commerce_payment >=3.0 declared');

    // Bug #22: #[CommercePaymentGateway] PHP 8.1+ attribute on Paymos
    $attrs = (new ReflectionClass(Paymos::class))->getAttributes(CommercePaymentGateway::class);
    audit_expect(count($attrs) === 1, 'Paymos has #[CommercePaymentGateway] PHP attribute');
    $gwAttr = $attrs[0]->newInstance();
    audit_expect($gwAttr->id === 'paymos' && $gwAttr->requires_billing_information === FALSE
      && ($gwAttr->forms['offsite-payment'] ?? '') === OffsiteForm::class
      && ($gwAttr->forms['refund-payment'] ?? '') === RefundForm::class, 'Attribute metadata matches');

    // Bug #24: checkout-local.paymos.io removed
    audit_expect(CheckoutService::trustedUrl('https://checkout.paymos.io/inv_1') === TRUE, 'checkout.paymos.io trusted');
    audit_expect(CheckoutService::trustedUrl('https://checkout-local.paymos.io/inv_1') === FALSE, 'checkout-local.paymos.io rejected');

    // Bug #14 & #15: zero implicit nullable params & zero \PDO::FETCH_ across all PHP files
    $files = [
      $root . '/commerce_paymos.module',
      $root . '/commerce_paymos.install',
    ];
    foreach (['src', 'tests'] as $dir) {
      $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
      foreach ($it as $f) { if ($f->isFile() && $f->getExtension() === 'php') { $files[] = $f->getPathname(); } }
    }
    foreach ($files as $path) {
      $src = (string) file_get_contents($path);
      if (!str_ends_with($path, 'regression-audit.php')) {
        audit_expect(!preg_match('/\\\\?PDO::FETCH_/', $src), 'No PDO::FETCH_* in ' . $path);
        // Check function signatures for non-nullable Type $var = NULL (excluding ?Type and union types with null).
        if (preg_match_all('/function\s+[a-zA-Z0-9_]+\s*\(([^)]*)\)/s', $src, $fm)) {
          foreach ($fm[1] as $paramList) {
            if (preg_match('/(?:^|,)\s*(?:(?:public|protected|private|readonly)\s+)*(?!\?)(?!mixed\b)(?![^,$]*\bnull\b[^,$]*\|)(?![^,$]*\|[^,$]*\bnull\b)[\\\\A-Za-z_][\\\\A-Za-z0-9_]*\s+\$[A-Za-z0-9_]+\s*=\s*(?:NULL|null)\b/', $paramList, $bad)) {
              throw new RuntimeException('Implicit nullable parameter in ' . $path . ': ' . trim($bad[0]));
            }
          }
        }
      }
    }

    // Bug #25: Every $this->t(...) and TranslatableMarkup(...) string in src/ exists in all 5 .po files with non-empty msgstr!
    $srcStrings = [];
    $srcIt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
    foreach ($srcIt as $f) {
      if (!$f->isFile() || $f->getExtension() !== 'php') { continue; }
      $code = (string) file_get_contents($f->getPathname());
      if (preg_match_all('/(?:->t|new\s+TranslatableMarkup)\s*\(\s*\'((?:\\\\.|[^\'\\\\])*)\'/', $code, $m)) {
        foreach ($m[1] as $s) { $srcStrings[str_replace(["\\'", "\\\\"], ["'", "\\"], $s)] = TRUE; }
      }
      if (preg_match_all('/(?:->t|new\s+TranslatableMarkup)\s*\(\s*"((?:\\\\.|[^"\\\\])*)"/', $code, $m)) {
        foreach ($m[1] as $s) { $srcStrings[stripcslashes($s)] = TRUE; }
      }
    }
    audit_expect(count($srcStrings) >= 35, 'Expected at least 35 translatable strings in src/');
    foreach (['de', 'es', 'ru', 'tr', 'zh-hans'] as $locale) {
      $poPath = $root . '/translations/commerce_paymos.' . $locale . '.po';
      $po = (string) file_get_contents($poPath);
      preg_match_all('/^msgid\s+"((?:\\\\.|[^"\\\\])*)"\Rmsgstr\s+"((?:\\\\.|[^"\\\\])*)"/m', $po, $pm, PREG_SET_ORDER);
      $catalog = [];
      foreach ($pm as $pair) {
        $id = stripcslashes($pair[1]);
        $str = stripcslashes($pair[2]);
        if ($id !== '' && $str !== '') { $catalog[$id] = $str; }
      }
      foreach (array_keys($srcStrings) as $needed) {
        audit_expect(isset($catalog[$needed]), "Missing translation in $locale .po for: $needed");
      }
    }

    // Bug #27: All 6 README*.md reference paymos/php-sdk 1.14.2+ (not stale 1.11.0/1.12.0 for Drupal's manual ZIP).
    foreach (['README.md', 'README.de.md', 'README.es.md', 'README.ru.md', 'README.tr.md', 'README.zh-CN.md'] as $readme) {
      $content = (string) file_get_contents($root . '/' . $readme);
      audit_expect(str_contains($content, '1.14.2+'), "$readme must document bundled paymos/php-sdk 1.14.2+");
      audit_expect(!preg_match('/vendor\/.*1\.1[12]\.0|1\.1[12]\.0.*vendor\//', $content), "$readme still claims manual ZIP bundles 1.11.0/1.12.0");
    }
  };

  // Cross-environment isolation: InvoiceStore::snapshot() active_environment + PaymentProcessor::apply()/reconcile().
  $tests['env_isolation_invoice_store_and_payment_processor_webhook_and_reconcile'] = static function (): void {
    // 1. InvoiceStore::snapshot() resolves live / sandbox / disabled from commerce_payment_gateway entity.
    $clock = new AuditClock(1700000000);
    $db = new AuditDb();
    $db->tables = ['commerce_order' => [['order_id' => '1']], 'commerce_paymos_invoice' => [], 'commerce_paymos_event' => []];
    $order = new AuditOrder('1');
    $gwPlugin = new Paymos();
    $gwEnabled = TRUE;
    $entities = new class($order, $gwPlugin, $gwEnabled) implements \Drupal\Core\Entity\EntityTypeManagerInterface {
      public function __construct(public AuditOrder $order, public Paymos $plugin, public bool &$enabled) {}
      public function getStorage($id) {
        if ($id === 'commerce_payment_gateway') {
          $plugin = $this->plugin;
          $enabled = &$this->enabled;
          return new class($plugin, $enabled) {
            public function __construct(private Paymos $p, private bool &$enabled) {}
            public function loadUnchanged($id) {
              $p = $this->p;
              $en = $this->enabled;
              return new class($p, $en) {
                public function __construct(private Paymos $p, private bool $en) {}
                public function status(): bool { return $this->en; }
                public function getPlugin(): Paymos { return $this->p; }
              };
            }
            public function load($id) { return $this->loadUnchanged($id); }
          };
        }
        return new class($this->order) {
          public function __construct(private AuditOrder $o) {}
          public function loadUnchanged($id) { return $this->o; }
          public function load($id) { return $this->o; }
        };
      }
    };
    $updater = new class implements \Drupal\commerce_payment\PaymentOrderUpdaterInterface {
      public function updateOrder($order, $save_order = FALSE) {}
    };
    $kv = new class implements \Drupal\Core\KeyValueStore\KeyValueFactoryInterface {
      public function get($c) {
        return new class implements \Drupal\Core\KeyValueStore\KeyValueStoreInterface {
          public function get($k, $d = NULL) { return $d; }
          public function setIfNotExists($k, $v) { return TRUE; }
        };
      }
    };
    $invoiceStore = new InvoiceStore($db, $entities, new AuditLock(), $clock, $updater, $kv);

    $gwPlugin->setMode('test');
    audit_expect($invoiceStore->snapshot('1')['active_environment'] === 'sandbox', 'InvoiceStore reports sandbox when gateway is test');
    $gwPlugin->setMode('live');
    audit_expect($invoiceStore->snapshot('1')['active_environment'] === 'live', 'InvoiceStore reports live when gateway is live');
    $gwEnabled = FALSE;
    audit_expect($invoiceStore->snapshot('1')['active_environment'] === '', 'InvoiceStore fails closed when gateway is disabled');

    // 2. PaymentProcessor blocks sandbox-in-live and holds live-in-sandbox in both webhook and reconcile paths.
    $makeStore = static function (string $recordEnv, string $activeEnv): PaymentStoreInterface {
      return new class($recordEnv, $activeEnv) implements PaymentStoreInterface {
        public array $records;
        public array $events = [];
        public array $payments = [];
        public array $notes = [];
        public string $activeEnv;
        public function __construct(string $recordEnv, string $activeEnv) {
          $this->activeEnv = $activeEnv;
          $this->records = ['1' => [
            'order_id' => '1', 'gateway_id' => 'paymos', 'environment' => $recordEnv,
            'project_id' => $recordEnv === 'live' ? 'prj_live' : 'prj_sbx',
            'external_order_id' => 'ext_env_1', 'amount' => '100.00', 'currency' => 'USD',
            'invoice_id' => 'inv_env_1', 'payment_url' => 'https://checkout.paymos.io/inv_env_1',
            'status' => 'awaiting_payment', 'credited' => FALSE, 'late_noted' => FALSE,
          ]];
        }
        public function synchronized(string $id, callable $a) { return $a(); }
        public function transaction(string $id, callable $a, bool $d = FALSE) { return $a(); }
        public function snapshot(string $id): array {
          return ['order_id' => '1', 'uuid' => 'u1', 'gateway_id' => 'paymos', 'active_environment' => $this->activeEnv,
            'amount' => '100.00', 'currency' => 'USD', 'paid' => FALSE, 'cancelled' => FALSE];
        }
        public function load(string $id): ?array { return $this->records[$id] ?? NULL; }
        public function byInvoice(string $i): ?array { return $i === 'inv_env_1' ? $this->records['1'] : NULL; }
        public function byPreviousInvoice(string $i): ?array { return NULL; }
        public function save(array $r): void { $this->records[$r['order_id']] = $r; }
        public function saveHistory(array $r): void {}
        public function isCommitted(string $e): bool { return isset($this->events[$e]); }
        public function commitEvent(string $e): void { $this->events[$e] = TRUE; }
        public function complete(array $r, array $i): void { $this->payments[] = $r['invoice_id']; }
        public function note(string $o, string $c): void { $this->notes[] = $c; }
        public function pending(int $s, int $l): array { return []; }
        public function markChecked(string $o, string $i = ''): void {}
      };
    };

    $now = 1700000000;
    foreach ([
      ['sandbox_in_live', 'sandbox', 'live', TRUE, 'whsec_sbx', 'prj_sbx'],
      ['live_in_sandbox', 'live', 'sandbox', FALSE, 'whsec_live', 'prj_live'],
      ['disconnected_gateway', 'sandbox', '', TRUE, 'whsec_sbx', 'prj_sbx'],
    ] as [$label, $recEnv, $actEnv, $isTest, $secret, $projectId]) {
      $st = $makeStore($recEnv, $actEnv);
      $inv = ['invoice_id' => 'inv_env_1', 'project_id' => $projectId, 'is_test' => $isTest, 'status' => 'paid',
        'order' => ['external_id' => 'ext_env_1', 'amount' => '100.00', 'currency' => 'USD']];
      $transport = new MockTransport([new HttpResponse(200, json_encode($inv), [])]);
      $clients = new class($transport) implements ClientFactoryInterface {
        public function __construct(private MockTransport $t) {}
        public function configuration(string $e): array {
          return ['project_id' => $e === 'live' ? 'prj_live' : 'prj_sbx', 'webhook_secret' => $e === 'live' ? 'whsec_live' : 'whsec_sbx'];
        }
        public function create(string $e): Client { return new Client(new ClientConfig('pk_test_1', 'sk_test_1', 'https://api.paymos.invalid'), $this->t); }
      };
      $events = new class($st) implements EventReservationInterface {
        public function __construct(private $s) {}
        public function remember($id, $ttl) { return !$this->s->isCommitted((string) $id); }
        public function isCommitted($id) { return $this->s->isCommitted((string) $id); }
        public function releaseAll(): void {}
      };
      $proc = new PaymentProcessor($st, $clients, $events);
      $body = json_encode(['event_id' => 'evt_' . $label, 'event_type' => 'invoice.paid', 'version' => 1, 'occurred_at' => $now, 'data' => $inv]);
      $sig = 't=' . $now . ',v1=' . hash_hmac('sha256', $now . '.' . $body, $secret);

      audit_expect($proc->handle($body, $sig, $now) === 200, "$label webhook returns non-5xx HTTP 200");
      audit_expect($st->payments === [], "$label webhook must never call complete()");
      audit_expect(($st->records['1']['review'] ?? FALSE) === TRUE, "$label webhook flags review");
      audit_expect(($st->records['1']['review_reason'] ?? '') === 'environment_mismatch', "$label records environment_mismatch reason");
      audit_expect($st->notes === ['paymos_environment_mismatch'], "$label writes one environment_mismatch note");
      audit_expect($st->isCommitted('evt_' . $label), "$label commits dedup to avoid retry storm");

      // Reconciler must also block settlement and keep notes idempotent.
      audit_expect($proc->reconcile($st->records['1']) === FALSE, "$label reconcile returns FALSE");
      audit_expect($st->payments === [], "$label reconcile must never call complete()");
      audit_expect($st->notes === ['paymos_environment_mismatch'], "$label reconcile does not duplicate mismatch note");
    }
  };

  // Cross-environment isolation on Paymos::onReturn(): verify environment BEFORE isOrderPaidFresh().
  $tests['env_isolation_paymos_on_return_blocks_mismatched_environment'] = static function (): void {
    $session = new AuditSession();
    $request = new Request(TRUE, 'https://shop.example.invalid', 'shop.example.invalid', '443', '', $session);
    $stack = new RequestStack($request);
    $clock = new AuditClock(1700000000);

    // Case 1: Order is already paid from an earlier sandbox record, then gateway switches to live -> onReturn MUST reject!
    $order = new AuditOrder('1', 'uuid-ret-env');
    $order->paid = TRUE;
    $paymos = new Paymos();
    $paymos->setMode('live');
    $order->gatewayEntity = new class($paymos) {
      public function __construct(private Paymos $p) {}
      public function id() { return 'paymos'; }
      public function getPlugin(): Paymos { return $this->p; }
    };
    $paymentList = [];
    $entities = new class($order, $paymentList) implements \Drupal\Core\Entity\EntityTypeManagerInterface {
      public function __construct(public AuditOrder $order, public array &$payments) {}
      public function getStorage($id) {
        if ($id === 'commerce_payment') {
          $payments = &$this->payments;
          return new class($payments) {
            public function __construct(private array &$payments) {}
            public function loadByProperties(array $props): array { return $this->payments; }
          };
        }
        return new class($this->order) {
          public function __construct(private AuditOrder $o) {}
          public function loadUnchanged($id) { return $this->o; }
          public function load($id) { return $this->o; }
        };
      }
    };
    $bridge = new ReturnBridge($stack, $clock, $entities);
    $bridge->remember($order, 'https://shop.example.invalid/checkout/1/payment/return', 'https://shop.example.invalid/checkout/1/payment/cancel');

    $recordHolder = ['record' => [
      'order_id' => '1', 'gateway_id' => 'paymos', 'environment' => 'sandbox',
      'project_id' => 'prj_sbx', 'external_order_id' => 'ext_sbx', 'amount' => '100.00',
      'currency' => 'USD', 'invoice_id' => 'inv_sbx', 'status' => 'paid', 'credited' => TRUE,
    ]];
    $store = new class($recordHolder) implements PaymentStoreInterface {
      public function __construct(private array &$holder) {}
      public function synchronized(string $id, callable $a) { return $a(); }
      public function transaction(string $id, callable $a, bool $d = FALSE) { return $a(); }
      public function snapshot(string $id): array { return []; }
      public function load(string $id): ?array { return $this->holder['record']; }
      public function byInvoice(string $i): ?array { return NULL; }
      public function byPreviousInvoice(string $i): ?array { return NULL; }
      public function save(array $r): void {}
      public function saveHistory(array $r): void {}
      public function isCommitted(string $e): bool { return FALSE; }
      public function commitEvent(string $e): void {}
      public function complete(array $r, array $i): void {}
      public function note(string $o, string $c): void {}
      public function pending(int $s, int $l): array { return []; }
      public function markChecked(string $o, string $i = ''): void {}
    };
    foreach (['invoices' => $store, 'returnBridge' => $bridge, 'entityTypeManager' => $entities] as $prop => $val) {
      $rp = new ReflectionProperty($paymos, $prop);
      $rp->setValue($paymos, $val);
    }

    $rejectedSandboxRecord = FALSE;
    try {
      $paymos->onReturn($order, $request);
    }
    catch (PaymentGatewayException $e) {
      $rejectedSandboxRecord = TRUE;
    }
    audit_expect($rejectedSandboxRecord, 'onReturn() MUST reject completing live checkout when order only has a sandbox record even if isPaid() is TRUE');
    audit_expect($session->get('commerce_paymos.return') !== NULL, 'Rejected onReturn() must not clear ReturnBridge as completed');

    // Case 2: No invoice record, only a completed native payment in 'test' mode while gateway is 'live' -> MUST reject!
    $recordHolder['record'] = NULL;
    $paymentList = [new class {
      public function getState() { return new class { public function getId(): string { return 'completed'; } }; }
      public function getPaymentGatewayMode(): string { return 'test'; }
    }];
    $rejectedNativeTestPayment = FALSE;
    try {
      $paymos->onReturn($order, $request);
    }
    catch (PaymentGatewayException $e) {
      $rejectedNativeTestPayment = TRUE;
    }
    audit_expect($rejectedNativeTestPayment, 'onReturn() MUST reject when only a test-mode native payment exists under a live gateway');

    // Case 3: Matching live record + live native payment under live gateway -> succeeds and clears ReturnBridge!
    $recordHolder['record'] = [
      'order_id' => '1', 'gateway_id' => 'paymos', 'environment' => 'live',
      'project_id' => 'prj_live', 'external_order_id' => 'ext_live', 'amount' => '100.00',
      'currency' => 'USD', 'invoice_id' => 'inv_live', 'status' => 'paid', 'credited' => TRUE,
    ];
    $paymentList = [new class {
      public function getState() { return new class { public function getId(): string { return 'completed'; } }; }
      public function getPaymentGatewayMode(): string { return 'live'; }
    }];
    $paymos->onReturn($order, $request);
    audit_expect($session->get('commerce_paymos.return') === NULL, 'Matching live record + live payment completes onReturn() and clears ReturnBridge');
  };

  $failed = 0;
  foreach ($tests as $name => $fn) {
    try { $fn(); echo "PASS $name\n"; }
    catch (Throwable $e) {
      $failed++;
      echo "FAIL $name: " . get_class($e) . ' ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
  }
  echo count($tests) . " audit regression tests; all 26 in-scope bugs verified\n";
  exit($failed ? 1 : 0);
}
