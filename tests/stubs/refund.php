<?php

declare(strict_types=1);

namespace {
  class Drupal {
    public static $database;
    public static function database() { return self::$database; }
  }
}

namespace Psr\Log {
  if (!interface_exists(LoggerInterface::class)) {
    interface LoggerInterface {
      public function warning($message, array $context = []);
    }
  }
}
namespace Drupal\Core\Database {
  class IntegrityConstraintViolationException extends \RuntimeException {}
}
namespace Drupal\Core\Entity\Sql {
  class SqlContentEntityStorage {}
}
namespace Drupal\Core\State {
  interface StateInterface {}
}
namespace Drupal\Core {
  class PrivateKey { public function get() { return 'fixture-installation-private-key'; } }
}
namespace Drupal\Component\Datetime {
  interface TimeInterface {}
}
namespace Drupal\Core\Site {
  class Settings { public static function getHashSalt() { return 'fixture-site-salt'; } }
}
namespace Symfony\Component\HttpFoundation {
  class RequestStack {
    public function getCurrentRequest() {
      return new class {
        public function isSecure() { return TRUE; }
        public function getSchemeAndHttpHost() { return 'https://shop.example.invalid'; }
        public function getBasePath() { return ''; }
      };
    }
  }
}
namespace Drupal\commerce_price {
  final class Price {
    private $number;
    private $currency;
    public function __construct($number,$currency) { $this->number = $number; $this->currency = $currency; }
    public function getNumber() { return $this->number; }
    public function getCurrencyCode() { return $this->currency; }
  }
}
namespace Drupal\commerce_order\Entity {
  interface OrderInterface {
    public const REFRESH_SKIP = 1;
  }
}
namespace Drupal\commerce_order\Exception {
  class OrderLockedSaveException extends \RuntimeException {}
}
namespace Drupal\commerce_payment {
  interface PaymentOrderUpdaterInterface {
    public function updateOrder($order, $save_order = FALSE);
  }
}
namespace Drupal\commerce_payment\Entity {
  interface PaymentInterface {}
}
namespace Drupal\commerce_payment\Exception {
  class PaymentGatewayException extends \RuntimeException {}
}
namespace Drupal\commerce_payment\Plugin\Commerce\PaymentGateway {
  interface SupportsRefundsInterface {
    public function refundPayment(\Drupal\commerce_payment\Entity\PaymentInterface $payment, ?\Drupal\commerce_price\Price $amount = NULL);
    public function canRefundPayment(\Drupal\commerce_payment\Entity\PaymentInterface $payment);
  }
  class OffsitePaymentGatewayBase {
    protected $parentEntity;
    public function getMode() { return 'test'; }
  }
}
namespace PaymosDrupalRefundTest {
  use Drupal\Core\Database\IntegrityConstraintViolationException;
  use Drupal\commerce_price\Price;

  final class Clock implements \Drupal\Component\Datetime\TimeInterface {
    public $now;
    public function __construct() { $this->now = time(); }
    public function getCurrentTime() { return $this->now; }
  }
  final class Result {
    private $rows;
    public function __construct($rows) { $this->rows = array_values($rows); }
    public function fetchField() { return $this->rows ? reset($this->rows[0]) : FALSE; }
    public function fetchCol() { return array_map(static function ($row) { return reset($row); },$this->rows); }
    public function fetchAll() { return array_map(static function ($row) { return (object)$row; },$this->rows); }
  }
  class Conditions {
    protected $conditions = [];
    private $or;
    public function __construct($or = FALSE) { $this->or = $or; }
    public function condition($field,$value = NULL,$operator = '=') { $this->conditions[] = [$field,$value,$operator]; return $this; }
    public function matches($row) {
      $results = [];
      foreach ($this->conditions as $condition) {
        list($field,$value,$operator) = $condition;
        if ($field instanceof self) { $results[] = $field->matches($row); continue; }
        $actual = $row[$field] ?? NULL;
        switch ($operator) {
          case '>': $ok = $actual > $value; break;
          case '<=': $ok = $actual <= $value; break;
          case '>=': $ok = $actual >= $value; break;
          default: $ok = $actual == $value;
        }
        $results[] = $ok;
      }
      return $this->or ? in_array(TRUE,$results,TRUE) : !in_array(FALSE,$results,TRUE);
    }
  }
  final class Query extends Conditions {
    private $db;
    private $table;
    private $kind;
    private $columns = [];
    private $values = [];
    private $keys = [];
    private $orders = [];
    private $offset = 0;
    private $limit = PHP_INT_MAX;
    public function __construct($db,$table,$kind) { parent::__construct(); $this->db = $db; $this->table = $table; $this->kind = $kind; }
    public function fields($alias,$columns = NULL) {
      if (is_array($alias)) { $this->values = $alias; }
      else { $this->columns = $columns; }
      return $this;
    }
    public function key($field,$value) { $this->keys[$field] = $value; return $this; }
    public function forUpdate() { return $this; }
    public function orderBy($column,$direction = 'ASC') { $this->orders[] = $column; return $this; }
    public function range($offset,$limit) { $this->offset = $offset; $this->limit = $limit; return $this; }
    public function orConditionGroup() { return new Conditions(TRUE); }
    public function andConditionGroup() { return new Conditions(); }
    public function execute() {
      if ($this->kind === 'insert' || $this->kind === 'merge') {
        $values = $this->keys + $this->values; $table = $this->db->tables[$this->table] ?? [];
        $unique = [['operation_id'],['event_id'],['payment_key']];
        if ($this->table === 'commerce_paymos_refund') { $unique = [['operation_id'],['installation_id','request_token'],['external_id'],['withdrawal_id']]; }
        if ($this->table === 'commerce_paymos_refund_projection') { $unique = [['operation_id']]; }
        foreach ($table as $index => $row) {
          if ($this->kind === 'merge' && array_intersect_key($row,$this->keys) === $this->keys) {
            $this->db->tables[$this->table][$index] = $values + $row; return 1;
          }
          foreach ($unique as $columns) {
            $same = TRUE;
            foreach ($columns as $column) { if (!isset($values[$column]) || ($row[$column] ?? NULL) !== $values[$column]) { $same = FALSE; } }
            if ($same) { throw new IntegrityConstraintViolationException('fixture_unique'); }
          }
        }
        if ($this->db->failProjection && $this->table === 'commerce_paymos_refund_projection') {
          $this->db->failProjection = FALSE; throw new \RuntimeException('fixture_projection_crash');
        }
        $this->db->tables[$this->table][] = $values; return 1;
      }
      $rows = []; $changed = 0;
      foreach ($this->db->tables[$this->table] ?? [] as $index => $row) {
        if (!$this->matches($row)) { continue; }
        if ($this->kind === 'update') { $this->db->tables[$this->table][$index] = $this->values + $row; $changed++; }
        elseif ($this->kind === 'delete') { unset($this->db->tables[$this->table][$index]); $changed++; }
        else { $rows[] = $row; }
      }
      if ($this->kind !== 'select') { return $changed; }
      usort($rows,function ($a,$b) { foreach ($this->orders as $field) { $cmp = $a[$field] <=> $b[$field]; if ($cmp) { return $cmp; } } return 0; });
      $rows = array_slice($rows,$this->offset,$this->limit);
      return new Result(array_map(function ($row) { return array_intersect_key($row,array_flip($this->columns)); },$rows));
    }
  }
  final class Transaction {
    private $db;
    private $before;
    private $rolledBack = FALSE;
    public function __construct($db) {
      $this->db = $db; $this->before = serialize([$db->tables,$db->entities->payments,$db->entities->orders]); $db->depth++;
    }
    public function rollBack() {
      list($this->db->tables,$this->db->entities->payments,$this->db->entities->orders) = unserialize($this->before);
      $this->rolledBack = TRUE;
    }
    public function __destruct() { $this->db->depth--; }
  }
  final class Database {
    public $tables = ['commerce_paymos_refund'=>[], 'commerce_paymos_refund_projection'=>[], 'commerce_paymos_refund_lock'=>[]];
    public $depth = 0;
    public $entities;
    public $failProjection = FALSE;
    public $driverName = 'pgsql';
    public $engine = 'InnoDB';
    public function select($table,$alias) { return new Query($this,$table,'select'); }
    public function insert($table) { return new Query($this,$table,'insert'); }
    public function merge($table) { return new Query($this,$table,'merge'); }
    public function update($table) { return new Query($this,$table,'update'); }
    public function delete($table) { return new Query($this,$table,'delete'); }
    public function startTransaction() { return new Transaction($this); }
    public function inTransaction() { return $this->depth > 0; }
    public function driver() { return $this->driverName; }
    public function getPrefix() { return 'shop_'; }
    public function query($sql,$parameters) {
      if (strpos($parameters[':table'],'shop_commerce_') !== 0 || strpos($parameters[':table'],'"') !== FALSE) {
        throw new \RuntimeException('fixture_invalid_mysql_table_name');
      }
      return new Result([['ENGINE'=>$this->engine]]);
    }
    public $changedFields = [];
    public $droppedIndexes = [];
    public function schema() { return $this; }
    public function tableExists($table) { return array_key_exists($table,$this->tables); }
    public function createTable($table,$definition) { $this->tables[$table] = []; }
    public function fieldExists($table, $field) { return array_key_exists($table, $this->tables); }
    public function indexExists($table, $index) { return array_key_exists($table, $this->tables); }
    public function dropIndex($table, $index) { $this->droppedIndexes[] = [$table, $index]; }
    public function changeField($table, $field, $fieldNew, $spec, $keysNew = []) {
      $this->changedFields[$table . '.' . $field] = ['spec' => $spec, 'keys' => $keysNew];
    }
  }
  final class StateValue {
    private $value;
    public function __construct($value) { $this->value = $value; }
    public function getId() { return $this->value; }
  }
  final class Gateway {
    private $plugin;
    public function __construct($plugin = NULL) { $this->plugin = $plugin; }
    public function id() { return 'paymos'; }
    public function getPluginId() { return 'paymos'; }
    public function getPlugin() { return $this->plugin; }
  }
  final class Payment implements \Drupal\commerce_payment\Entity\PaymentInterface {
    public $gateway;
    public $missingGateway = FALSE;
    public $amount = '100.00';
    public $refunded = '0';
    public $state = 'completed';
    public $saves = 0;
    public function id() { return '1'; }
    public function uuid() { return 'native-payment-uuid'; }
    public function getOrderId() { return '10'; }
    public function getAmount() { return new Price($this->amount,'USD'); }
    public function getRefundedAmount() { return new Price($this->refunded,'USD'); }
    public function getRemoteId() { return 'inv_fixture'; }
    public function getPaymentGateway() { return $this->missingGateway ? NULL : ($this->gateway ?: new Gateway()); }
    public function getPaymentGatewayId() { return 'paymos'; }
    public function getPaymentGatewayMode() { return 'test'; }
    public function getState() { return new StateValue($this->state); }
    public function setRefundedAmount($price) { $this->refunded = $price->getNumber(); return $this; }
    public function setState($state) { $this->state = $state; return $this; }
    public function save() { $this->saves++; }
    /** Models real Drupal Commerce 3.x PaymentAccessControlHandler ('update' is ALWAYS FALSE!). */
    public function access($op, $account) {
      if ($op === 'update') { return FALSE; }
      if (!$account || empty($account->allowed) || !$account->hasPermission('administer commerce_payment')) {
        return FALSE;
      }
      if ($op === 'view') { return TRUE; }
      if ($op === 'refund') {
        if (property_exists($account, 'refundAllowed') && !$account->refundAllowed) { return FALSE; }
        $gateway = $this->getPaymentGateway();
        $plugin = $gateway ? $gateway->getPlugin() : NULL;
        return $plugin && method_exists($plugin, 'canRefundPayment') ? (bool) $plugin->canRefundPayment($this) : TRUE;
      }
      return FALSE;
    }
  }
  final class Order implements \Drupal\commerce_order\Entity\OrderInterface {
    public $data = [];
    public $stock = 7;
    public $state = 'completed';
    public $paid = TRUE;
    public $refreshState = NULL;
    public $throwLockedOnSave = FALSE;
    public $throwTransientOnSave = FALSE;
    public function id() { return '10'; }
    public function uuid() { return 'native-order-uuid'; }
    public function isPaid() { return $this->paid; }
    public function getTotalPrice() { return new Price('100.00','USD'); }
    public function getData($key,$default) { return $this->data[$key] ?? $default; }
    public function setData($key,$value) { $this->data[$key] = $value; return $this; }
    public function setRefreshState($state) { $this->refreshState = $state; return $this; }
    public function save() {
      if ($this->throwLockedOnSave) {
        throw new \Drupal\commerce_order\Exception\OrderLockedSaveException('order_locked');
      }
      if ($this->throwTransientOnSave) {
        throw new \RuntimeException('mysql_server_has_gone_away');
      }
    }
  }
  final class OrderUpdater implements \Drupal\commerce_payment\PaymentOrderUpdaterInterface {
    public $calls = [];
    private $db;
    private $entities;
    public function __construct($db, $entities) { $this->db = $db; $this->entities = $entities; }
    public function updateOrder($order, $save_order = FALSE) {
      $payment = $this->entities->payments['1'] ?? NULL;
      $this->calls[] = [
        'order_id' => (string) $order->id(),
        'save' => (bool) $save_order,
        'in_transaction' => $this->db->inTransaction(),
        'refresh_state' => $order->refreshState,
        'payment_state' => $payment ? $payment->state : NULL,
      ];
      if ($payment) {
        $order->paid = ($payment->state === 'completed');
      }
      if ($save_order) {
        $order->save();
      }
    }
  }
  final class Storage extends \Drupal\Core\Entity\Sql\SqlContentEntityStorage {
    private $entities;
    private $kind;
    public function __construct($entities,$kind) { $this->entities = $entities; $this->kind = $kind; }
    public function resetCache($ids = []) {}
    public function load($id) {
      if ($this->kind === 'commerce_currency') { return new class { public function getFractionDigits() { return 2; } }; }
      if ($this->kind === 'commerce_order') { $this->entities->orderLoads[] = ['load', (string) $id]; }
      $map = $this->kind === 'commerce_payment' ? $this->entities->payments : $this->entities->orders;
      return $map[$id] ?? NULL;
    }
    public function loadUnchanged($id) {
      if ($this->kind === 'commerce_order') { $this->entities->orderLoads[] = ['loadUnchanged', (string) $id]; }
      $map = $this->kind === 'commerce_payment' ? $this->entities->payments : $this->entities->orders;
      return $map[$id] ?? NULL;
    }
    public function loadForUpdate($id) {
      if ($this->entities->throwLockedOnLoadForUpdate) {
        throw new \Drupal\commerce_order\Exception\OrderLockedSaveException('load_for_update_locked');
      }
      $this->entities->orderLoads[] = ['loadForUpdate', (string) $id];
      $this->entities->lockedOrders[(int) $id] = TRUE;
      return $this->entities->orders[(string) $id] ?? NULL;
    }
    public function releaseLock($id) {
      unset($this->entities->lockedOrders[(int) $id]);
      $this->entities->releasedLocks[] = (int) $id;
    }
    public function loadByProperties($properties) { return $this->entities->payments; }
  }
  final class Entities {
    public $payments;
    public $orders;
    public $orderLoads = [];
    public $lockedOrders = [];
    public $releasedLocks = [];
    public $throwLockedOnLoadForUpdate = FALSE;
    public function __construct() { $this->payments = ['1'=>new Payment()]; $this->orders = ['10'=>new Order()]; }
    public function getStorage($kind) { return new Storage($this,$kind); }
  }
  final class Config {
    public function get($key) { return $key === 'uuid' ? 'installation-fixture-uuid' : $this; }
  }
  final class RefundLogger implements \Psr\Log\LoggerInterface {
    public $warnings = [];
    public function warning($message, array $context = []) { $this->warnings[] = [$message, $context]; }
  }
}
