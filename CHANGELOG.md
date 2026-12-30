# Changelog

## [Unreleased]

## [1.3.19] - 2026-12-30

- fix(cms-plugins): align php-sdk floor to ^1.14.2 and add standalone CI to all 11 Tier-1 CMS repos
- chore: rebuild canonical CMS package

## [1.3.18] - 2026-12-30

- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)
- chore: bundle Paymos PHP SDK v1.14.2
- chore: rebuild canonical CMS package

## [1.3.17] - 2026-12-28

- security(plugins): enforce active-environment isolation and strict boolean is_test across 26 packages
- chore: bundle Paymos PHP SDK v1.14.1

## [1.3.16] - 2026-12-27

- chore: bundle Paymos PHP SDK v1.14.0

## [1.3.15] - 2026-12-26

- chore: bundle Paymos PHP SDK v1.13.4

## [1.3.14] - 2026-12-08

- fix(wave4b2): CMS pre-POST create durability, Drupal external refund backoff & uninstall invoice-history guards (BUG-1198)

## [1.3.13] - 2026-12-08

- chore: bundle Paymos PHP SDK v1.13.3
- chore: rebuild canonical CMS package

## [1.3.12] - 2026-11-30

- chore: rebuild canonical CMS package

## [1.3.11] - 2026-11-30

- fix(plugins): fix PHP 8.5 SplObjectStorage deprecation, ruff/mypy python-sdk fallback, and isolated mirror preflight paths
- fix(plugins): harden all 12 CMS plugins, SDKs, and WordPress live CI gate to 10/10
- chore: bundle Paymos PHP SDK v1.13.2
- chore: rebuild canonical CMS package

## [1.3.10] - 2026-11-29

- chore: bundle Paymos PHP SDK v1.13.1
- chore: rebuild canonical CMS package

## [1.3.9] - 2026-11-28

- fix(drupal-commerce): re-read an accepted refund after a temporary read failure

### Fixed
- **Accepted refund stuck after a temporary read failure (`RefundIntentStore`):** When the server accepted the refund but the read right after it answered a temporary 401/403/404, the refund stayed in `refund_read_unavailable` for good. The store now keeps the unverified withdrawal id (`RefundCandidateStoreInterface`), so the next check reads it again and records the refund in Drupal Commerce.
- **PHP SDK floor:** `composer.json` now requires `paymos/php-sdk` `^1.12.0`, the first release with `RefundCandidateStoreInterface`; a Composer install can no longer resolve a 1.11.x SDK that lacks it.

## [1.3.8] - 2026-11-27

- chore: rebuild canonical CMS package

## [1.3.7] - 2026-11-26

- docs(plugins): add 6-language READMEs (EN/zh-CN/ru/es/de/tr) and YouTube walkthrough previews across all 25 Paymos-labs repos
- chore: bundle Paymos PHP SDK v1.13.0

## [1.3.6] - 2026-11-25

- chore: rebuild canonical CMS package

## [1.3.5] - 2026-11-25

- chore: bundle Paymos PHP SDK v1.13.0
- chore: rebuild canonical CMS package

## [1.3.4] - 2026-11-22

- fix(plugins,sdk,ci): fix PrestaShop/Shopware6/CMS locale & scalar bugs, Python webhook digits, atomic mirror pushes, token redaction, and release CI reliability (BUG-1434..1437, BUG-1461..1467, BUG-1478..1481)
- chore: rebuild canonical CMS package

## [1.3.3] - 2026-11-21

- chore: rebuild canonical CMS package

## [1.3.2] - 2026-11-20

- chore: rebuild canonical CMS package

## [1.3.1] - 2026-11-20

- fix(checkout): enforce PHP SDK compatibility across CMS packages
- refactor(checkout): remove product images from invoice products
- chore: bundle Paymos PHP SDK v1.11.1
- chore: rebuild canonical CMS package

## [1.3.0] - 2026-11-16

- docs(sdk,drupal): document invoice products[] and update OpenAPI snapshot
- feat(drupal-commerce): add products[] via InvoiceStore and CheckoutService (11.2)
- chore: bundle Paymos PHP SDK v1.11.0
- chore: rebuild canonical CMS package

## [1.2.13] - 2026-11-16

- chore: rebuild canonical CMS package

## [1.2.12] - 2026-11-15

- chore: rebuild canonical CMS package

## [1.2.11] - 2026-11-15

- fix(plugins): guard PHP 8.5 setAccessible deprecations and Drupal SDK path in tests

## [1.2.10] - 2026-11-15

- fix(refunds): decouple refund RBAC from Withdraw and unify 12 CMS refund adapters
- chore: rebuild canonical CMS package

## [1.2.9] - 2026-11-14

- chore: rebuild canonical CMS package

## [1.2.8] - 2026-11-14

- chore: rebuild canonical CMS package

## [1.2.7] - 2026-11-13

- merge: integrate Windows WIP onto origin/main (CMS binding, SDK preview, dashboard, plugins, specs)
- chore: bundle Paymos PHP SDK v1.10.2

## [1.2.6] - 2026-11-13

- chore: rebuild canonical CMS package

## [1.2.5] - 2026-11-13

- fix(plugins,publicweb): SDK webhook credit recipes, CMS recovery, redirects and CSP logs (audit 2026-11-13)
- chore: bundle Paymos PHP SDK v1.10.1
- chore: rebuild canonical CMS package

## [1.2.4] - 2026-11-13

- fix(plugins): unblock WordPress checks and align native recovery tests
- chore: rebuild canonical CMS package

## [1.2.3] - 2026-11-13

- chore: rebuild canonical CMS package

## [1.2.2] - 2026-11-11

- chore: rebuild canonical CMS package

## [1.2.1] - 2026-11-10

- chore: rebuild canonical CMS package

## [1.2.0] - 2026-11-10

- feat(notifications): rewrite all 71 email and 52 Telegram RU templates, lifecycle series, and R01-R34 audit fixes
- chore: bundle Paymos PHP SDK v1.10.0
- chore: rebuild canonical CMS package

## [1.1.10] - 2026-11-08

- chore: rebuild canonical CMS package

## [1.1.9] - 2026-11-08

- chore: rebuild canonical CMS package

## [1.1.8] - 2026-11-07

- chore: rebuild canonical CMS package

## [1.1.7] - 2026-11-06

- fix(cms): align marketplace manifests, refund copy, store links, and release guards
- chore: bundle Paymos PHP SDK v1.9.1
- chore: rebuild canonical CMS package

## [1.1.6] - 2026-11-03

- fix(plugins): update php-sdk pin in PrestaShop/Drupal CI and fix clippy struct_field_names in Rust SDK

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.1.5] - 2026-11-03

- chore: bundle Paymos PHP SDK v1.9.1

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.1.4] - 2026-11-03

- chore: bundle Paymos PHP SDK v1.9.0
- chore: rebuild canonical CMS package

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.1.3] - 2026-11-01

- chore: bundle Paymos PHP SDK v1.8.1
- chore: rebuild canonical CMS package

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.1.2] - 2026-10-30

- fix(plugins): require helper-complete PHP SDK for refunds

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.1.1] - 2026-10-30

- chore: bundle Paymos PHP SDK v1.8.0
- chore: rebuild canonical CMS package

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.1.0] - 2026-10-29

- fix(ton): return friendly addresses with existing webhook schema
- fix(drupal): refuse direct refund state writes on Paymos payments
- feat(drupal): native refund adapter for full and overpayment refunds
- chore: bundle Paymos PHP SDK v1.7.0
- chore: rebuild canonical CMS package

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.0.6] - 2026-10-28

- fix(drupal): publish stable module instructions
- docs(drupal): prepare stable Composer installation and publication

- Released Drupal Commerce 1.0.0 as stable; install with `composer require drupal/commerce_paymos:^1.0`.

## [1.0.5] - 2026-10-27

- chore: rebuild canonical CMS package

- Replaced fixed 1980 package timestamps with reproducible source timestamps so Drupal can discover updated YAML definitions after a cache rebuild.

- Added a buyer return bridge for Drupal Commerce, with static success and failure URLs to copy into the existing Paymos project. Payment verification through webhook/API checks and native Commerce payments remains unchanged.

- Add the alpha Drupal Commerce offsite gateway. Connecting requires a matching Paymos backend with Drupal Commerce registered in its CMS catalog.
- Add project approval, Sandbox/Live gateways, and encrypted credentials.
- Verify signed notifications and invoice details through the API; prevent duplicate payments.
- Check unresolved invoices through cron; block uninstall until resolved.
- Keep Commerce payment records after uninstall. Fulfillment remains with Commerce; no automatic refunds.
- GitHub package version `v1.0.0` does not establish production readiness.

## [1.0.4] - 2026-10-27

- chore: rebuild canonical CMS package

- Replaced fixed 1980 package timestamps with reproducible source timestamps so Drupal can discover updated YAML definitions after a cache rebuild.

- Added a buyer return bridge for Drupal Commerce, with static success and failure URLs to copy into the existing Paymos project. Payment verification through webhook/API checks and native Commerce payments remains unchanged.

- Add the alpha Drupal Commerce offsite gateway. Connecting requires a matching Paymos backend with Drupal Commerce registered in its CMS catalog.
- Add project approval, Sandbox/Live gateways, and encrypted credentials.
- Verify signed notifications and invoice details through the API; prevent duplicate payments.
- Check unresolved invoices through cron; block uninstall until resolved.
- Keep Commerce payment records after uninstall. Fulfillment remains with Commerce; no automatic refunds.
- GitHub package version `v1.0.0` does not establish production readiness.

## [1.0.3] - 2026-10-27

- fix(drupal): preserve reproducibility without hiding ZIP upgrade changes
- chore: rebuild canonical CMS package

- Replaced fixed 1980 package timestamps with reproducible source timestamps so Drupal can discover updated YAML definitions after a cache rebuild.

- Added a buyer return bridge for Drupal Commerce, with static success and failure URLs to copy into the existing Paymos project. Payment verification through webhook/API checks and native Commerce payments remains unchanged.

- Add the alpha Drupal Commerce offsite gateway. Connecting requires a matching Paymos backend with Drupal Commerce registered in its CMS catalog.
- Add project approval, Sandbox/Live gateways, and encrypted credentials.
- Verify signed notifications and invoice details through the API; prevent duplicate payments.
- Check unresolved invoices through cron; block uninstall until resolved.
- Keep Commerce payment records after uninstall. Fulfillment remains with Commerce; no automatic refunds.
- GitHub package version `v1.0.0` does not establish production readiness.

## [1.0.2] - 2026-10-27

- fix(drupal): restore native buyer return using existing CMS bridge pattern

- Added a buyer return bridge for Drupal Commerce, with static success and failure URLs to copy into the existing Paymos project. Payment verification through webhook/API checks and native Commerce payments remains unchanged.

- Add the alpha Drupal Commerce offsite gateway. Connecting requires a matching Paymos backend with Drupal Commerce registered in its CMS catalog.
- Add project approval, Sandbox/Live gateways, and encrypted credentials.
- Verify signed notifications and invoice details through the API; prevent duplicate payments.
- Check unresolved invoices through cron; block uninstall until resolved.
- Keep Commerce payment records after uninstall. Fulfillment remains with Commerce; no automatic refunds.
- GitHub package version `v1.0.0` does not establish production readiness.

## [1.0.1] - 2026-10-27

- fix(drupal): show owner-bound Connect approval code and record live checks
- docs(drupal): record verified GitHub and Drupal.org alpha publication

- Add the alpha Drupal Commerce offsite gateway. Connecting requires a matching Paymos backend with Drupal Commerce registered in its CMS catalog.
- Add project approval, Sandbox/Live gateways, and encrypted credentials.
- Verify signed notifications and invoice details through the API; prevent duplicate payments.
- Check unresolved invoices through cron; block uninstall until resolved.
- Keep Commerce payment records after uninstall. Fulfillment remains with Commerce; no automatic refunds.
- GitHub package version `v1.0.0` does not establish production readiness.

## [1.0.0] - 2026-10-26

- fix(drupal): describe alpha rollout requirements before public release

- Add the alpha Drupal Commerce offsite gateway. Connecting requires a matching Paymos backend with Drupal Commerce registered in its CMS catalog.
- Add project approval, Sandbox/Live gateways, and encrypted credentials.
- Verify signed notifications and invoice details through the API; prevent duplicate payments.
- Check unresolved invoices through cron; block uninstall until resolved.
- Keep Commerce payment records after uninstall. Fulfillment remains with Commerce; no automatic refunds.
- GitHub package version `v1.0.0` does not establish production readiness.

