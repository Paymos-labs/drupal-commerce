<?php

declare(strict_types=1);

namespace Drupal\commerce_paymos\Service;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\PrivateKey;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\commerce_paymos\SdkBootstrap;
use Paymos\Plugin\AesGcmEnvelope;
use Paymos\Plugin\CredentialSet;
use Symfony\Component\HttpFoundation\RequestStack;

/** Stores secrets outside exportable gateway configuration. */
final class ConnectionStore {
  public const CMS = 'drupal-commerce';
  private const KEY = 'commerce_paymos.connection';
  private const DEVICE = 'commerce_paymos.device';
  private const AAD = 'paymos-drupal-commerce-v1';

  private const LOCK = 'commerce_paymos.connect';

  public function __construct(
    private StateInterface $state,
    private PrivateKey $privateKey,
    private RequestStack $requests,
    private TimeInterface $time,
    private ?LockBackendInterface $lock = NULL,
    private mixed $db = NULL,
    private ?bool $isCli = NULL,
  ) { SdkBootstrap::register(); }

  /**
   * Runs $action only while the stored Connect attempt is still the one
   * identified by $deviceCode (48-02). A poll's HTTP request runs outside this
   * lock; another administrator may start a newer attempt meanwhile, and the
   * older poll's result must neither replace that attempt's state nor clear it
   * nor write the older approval's credentials. Every device-state write goes
   * through this lock, so the check and the write are one step.
   */
  public function whileCurrentAttempt(string $deviceCode, callable $action): mixed {
    return $this->locked(function () use ($deviceCode, $action): mixed {
      $current = $this->device();
      if (!$current || !is_string($current['device_code'] ?? NULL) || !hash_equals($current['device_code'], $deviceCode)) {
        throw new \RuntimeException('paymos_connect_attempt_replaced');
      }
      return $action();
    });
  }

  /** Starts a new attempt; it replaces any earlier one. */
  public function startAttempt(array $device): void {
    $this->locked(function () use ($device): void { $this->saveDevice($device); });
  }

  private function locked(callable $action): mixed {
    $lock = $this->lock ?? \Drupal::lock();
    if (!$lock->acquire(self::LOCK, 30.0)) {
      $lock->wait(self::LOCK, 10);
      if (!$lock->acquire(self::LOCK, 30.0)) { throw new \RuntimeException('paymos_connect_busy'); }
    }
    try { return $action(); }
    finally { $lock->release(self::LOCK); }
  }

  /** Normalizes scheme, host casing, default ports, and trailing slashes. */
  public static function normalizeSourceUrl(string $url): string {
    $trimmed = rtrim(trim($url), '/');
    if ($trimmed === '') {
      return '';
    }
    $parts = parse_url($trimmed);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
      return $trimmed;
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    $port = isset($parts['port']) ? (int) $parts['port'] : NULL;
    $portPart = '';
    if ($port !== NULL && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
      $portPart = ':' . $port;
    }
    $path = rtrim((string) ($parts['path'] ?? ''), '/');
    return $scheme . '://' . $host . $portPart . $path;
  }

  private static function isHttpsOrigin(string $url): bool {
    $parts = parse_url($url);
    return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
      && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
  }

  private static function requestHost(object $request): string {
    if (method_exists($request, 'getHost')) {
      return strtolower((string) $request->getHost());
    }
    $host = parse_url((string) $request->getSchemeAndHttpHost(), PHP_URL_HOST);
    return is_string($host) ? strtolower($host) : '';
  }

  private static function configuredCanonicalUrl(): ?string {
    if (!method_exists(Settings::class, 'get')) {
      return NULL;
    }
    $configured = Settings::get('commerce_paymos_canonical_url');
    if (!is_string($configured) || trim($configured) === '') {
      return NULL;
    }
    $normalized = self::normalizeSourceUrl($configured);
    return self::isHttpsOrigin($normalized) ? $normalized : NULL;
  }

  public function sourceUrl(): string {
    $request = $this->requests->getCurrentRequest();
    if ($request && $request->isSecure()) {
      $host = self::requestHost($request);
      if ($host !== '' && $host !== 'default') {
        return self::normalizeSourceUrl($request->getSchemeAndHttpHost() . $request->getBasePath());
      }
    }
    $configured = self::configuredCanonicalUrl();
    if ($configured !== NULL) {
      return $configured;
    }
    throw new \RuntimeException('paymos_https_required');
  }

  public function hasStoredConnection(): bool {
    $envelope = $this->state->get(self::KEY);
    return is_string($envelope) && $envelope !== '';
  }

  public function boundProjectId(): ?string {
    $envelope = $this->state->get(self::KEY);
    if (!is_string($envelope) || $envelope === '') {
      return NULL;
    }
    try {
      $data = AesGcmEnvelope::open($envelope, $this->material(), self::AAD);
      $environments = $data['environments'] ?? [];
      if (is_array($environments)) {
        foreach (['live', 'sandbox'] as $env) {
          if (isset($environments[$env]['project_id']) && is_string($environments[$env]['project_id'])
            && $environments[$env]['project_id'] !== '') {
            return $environments[$env]['project_id'];
          }
        }
      }
    }
    catch (\Throwable $e) {
      return NULL;
    }
    return NULL;
  }

  private function material(): string {
    return $this->privateKey->get() . "\n" . Settings::getHashSalt();
  }

  /** @return array<string, array<string, string>> */
  public function credentials(): array {
    $envelope = $this->state->get(self::KEY);
    if (!is_string($envelope) || $envelope === '') {
      return [];
    }
    $data = AesGcmEnvelope::open($envelope, $this->material(), self::AAD);
    $storedSource = self::normalizeSourceUrl((string) ($data['source_url'] ?? ''));
    if (($data['plugin'] ?? '') !== self::CMS || !self::isHttpsOrigin($storedSource)) {
      throw new \RuntimeException('paymos_store_binding_changed');
    }
    $request = $this->requests->getCurrentRequest();
    $isCli = $this->isCli ?? (PHP_SAPI === 'cli');
    $host = $request ? self::requestHost($request) : '';
    $hasRealHttpsRequest = $request !== NULL && $request->isSecure() && $host !== '' && $host !== 'default';
    if ($hasRealHttpsRequest) {
      $currentSource = self::normalizeSourceUrl($request->getSchemeAndHttpHost() . $request->getBasePath());
      if ($storedSource !== $currentSource) {
        throw new \RuntimeException('paymos_store_binding_changed');
      }
    }
    elseif ($isCli && ($request === NULL || $host === '' || $host === 'default')) {
      $configured = self::configuredCanonicalUrl();
      if ($configured !== NULL && $storedSource !== $configured) {
        throw new \RuntimeException('paymos_store_binding_changed');
      }
    }
    else {
      if ($storedSource !== $this->sourceUrl()) {
        throw new \RuntimeException('paymos_store_binding_changed');
      }
    }
    return CredentialSet::normalize($data['environments'] ?? []);
  }

  public function accept(array $result, string $expectedSource): void {
    $normalizedExpected = self::normalizeSourceUrl($expectedSource);
    $normalizedResultSource = self::normalizeSourceUrl((string) ($result['source_url'] ?? ''));
    if (($result['status'] ?? '') !== 'connected'
      || ($result['plugin'] ?? '') !== self::CMS
      || $normalizedResultSource !== $normalizedExpected
      || $normalizedExpected !== $this->sourceUrl()) {
      throw new \RuntimeException('paymos_connect_binding_mismatch');
    }
    $credentials = CredentialSet::normalize($result['credentials'] ?? []);
    if (!isset($credentials['sandbox'], $credentials['live'])
      || $credentials['sandbox']['project_id'] !== $credentials['live']['project_id']) {
      throw new \RuntimeException('paymos_connect_incomplete');
    }
    $newProjectId = $credentials['live']['project_id'];
    $boundProjectId = $this->boundProjectId();
    if ($boundProjectId !== NULL && $boundProjectId !== $newProjectId) {
      throw new \RuntimeException('paymos_project_change_requires_disconnect');
    }
    $this->assertNoForeignProjectRecords($newProjectId);
    $data = ['plugin' => self::CMS, 'source_url' => $normalizedExpected, 'environments' => $credentials];
    $this->state->set(self::KEY, AesGcmEnvelope::seal($data, $this->material(), self::AAD));
    $this->clearDevice();
  }

  private function assertNoForeignProjectRecords(string $newProjectId): void {
    if ($this->db === NULL || !method_exists($this->db, 'schema')) {
      return;
    }
    $schema = $this->db->schema();
    if ($schema->tableExists('commerce_paymos_invoice')) {
      $rows = $this->db->select('commerce_paymos_invoice', 'i')->fields('i', ['data'])
        ->condition('credited', 0)->execute()->fetchCol();
      foreach ($rows as $raw) {
        $record = json_decode((string) $raw, TRUE, 512, JSON_THROW_ON_ERROR);
        if (!in_array($record['status'] ?? '', ['expired', 'underpaid', 'cancelled'], TRUE)
          && !empty($record['project_id']) && $record['project_id'] !== $newProjectId) {
          throw new \RuntimeException('paymos_project_change_requires_disconnect');
        }
      }
    }
    if ($schema->tableExists('commerce_paymos_refund')) {
      $rows = $this->db->select('commerce_paymos_refund', 'r')->fields('r', ['data'])->execute()->fetchCol();
      foreach ($rows as $raw) {
        $record = json_decode((string) $raw, TRUE, 512, JSON_THROW_ON_ERROR);
        if (RefundIntentStore::isUnresolvedIntentData($record)
          && !empty($record['project_id']) && $record['project_id'] !== $newProjectId) {
          throw new \RuntimeException('paymos_project_change_requires_disconnect');
        }
      }
    }
    if ($schema->tableExists('commerce_paymos_refund_projection')) {
      $rows = $this->db->select('commerce_paymos_refund_projection', 'p')->fields('p', ['data'])
        ->condition('external', 1)->execute()->fetchCol();
      foreach ($rows as $raw) {
        $record = json_decode((string) $raw, TRUE, 512, JSON_THROW_ON_ERROR);
        $projectId = $record['observation']['project_id'] ?? '';
        if (RefundIntentStore::isUnresolvedExternalData($record)
          && $projectId !== '' && $projectId !== $newProjectId) {
          throw new \RuntimeException('paymos_project_change_requires_disconnect');
        }
      }
    }
  }

  public function saveDevice(array $device): void {
    if (($device['cms'] ?? '') !== self::CMS
      || self::normalizeSourceUrl((string) ($device['source_url'] ?? '')) !== $this->sourceUrl()) {
      throw new \RuntimeException('paymos_device_binding_mismatch');
    }
    $this->state->set(self::DEVICE, AesGcmEnvelope::seal($device, $this->material(), self::AAD . ':device'));
  }

  public function device(): ?array {
    $envelope = $this->state->get(self::DEVICE);
    if (!is_string($envelope) || $envelope === '') { return NULL; }
    $device = AesGcmEnvelope::open($envelope, $this->material(), self::AAD . ':device');
    if ($this->time->getCurrentTime() >= (int)($device['started_at'] ?? 0) + (int)($device['expires_in'] ?? 0)) {
      $this->clearDevice();
      return NULL;
    }
    return $device;
  }

  public function clearDevice(): void {
    $this->state->delete(self::DEVICE);
  }

  public function disconnect(): void {
    $this->state->delete(self::KEY);
    $this->clearDevice();
  }
}
