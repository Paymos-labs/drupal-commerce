<?php

declare(strict_types=1);

namespace Drupal\commerce_paymos;

/** Supports the same SDK in Composer and dependency-complete manual installs. */
final class SdkBootstrap {
  /** Attempts to load the bundled SDK without throwing during Drupal discovery. */
  public static function tryRegister(): bool {
    if (class_exists(\Paymos\Client::class)) {
      return TRUE;
    }
    $bundled = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($bundled)) {
      return FALSE;
    }
    require_once $bundled;
    return class_exists(\Paymos\Client::class);
  }

  public static function register(): void {
    if (!self::tryRegister()) {
      throw new \RuntimeException('Paymos PHP SDK is missing; install the Composer dependency or the complete release ZIP.');
    }
  }

  /** Checks whether paymos/php-sdk >= 1.14.2 is available. */
  public static function isSupportedSdkLoaded(): bool {
    return self::tryRegister()
      && interface_exists(\Paymos\Plugin\RefundCandidateStoreInterface::class)
      && class_exists(\Paymos\Plugin\EnvironmentGuard::class);
  }

  public static function deviceClient(): \Paymos\Connect\DeviceConnectClient {
    self::register();
    return new \Paymos\Connect\DeviceConnectClient();
  }
}
