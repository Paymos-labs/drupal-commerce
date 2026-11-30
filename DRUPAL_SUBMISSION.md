# Drupal.org publication record

- Project: https://www.drupal.org/project/commerce_paymos
- Source mirror: https://git.drupalcode.org/project/commerce_paymos
- Branch: `1.x` (automated stable semver tags via `publish-stores.sh`)
- Composer identity: `drupal/commerce_paymos`
- GitHub mirror & manual ZIP releases: https://github.com/Paymos-labs/drupal-commerce/releases

Compatibility and dependency floor:
- Drupal: `^10.3 || ^11`
- Drupal Commerce: `^3.0` (`commerce:commerce_payment (>=3.0)`)
- PHP: `^8.1` (tested through PHP 8.5)
- Paymos PHP SDK: `paymos/php-sdk:^1.12.0` (resolved by Composer on Drupal.org installs; bundled in `vendor/` in the separate GitHub manual release ZIP)

Note: Drupal.org Git releases must never contain a vendored `vendor/` directory. Connecting a store requires a matching Paymos backend with `drupal-commerce` registered in its CMS catalog.
