# Changelog

## Unreleased

### Added

- **`crehler:tpay:migrate-legacy-transaction-ids` — run once after upgrading (also on production).**
  Order transactions paid with the legacy TpayShopwarePayment plugin store the Tpay transaction id
  under `tpay_shopware_payment_transaction_id`, which this plugin and CrehlerPaymentBundle never read
  — so gateway details, refunds, status reconciliation and `crehler:tpay:migrate-refunds` silently
  skip historical orders. The command copies that value into `crehler_payment_gateway_id` for LIVE
  transactions whose payment method uses a Tpay handler. It is idempotent (rows with the new key are
  skipped), keeps the legacy key, batches by primary key (`--batch-size`, default 500) and writes via
  DBAL so no indexers or flows fire. Start with `--dry-run` (counts + 3 sample transaction ids).
  Run it before `crehler:tpay:migrate-refunds`, which relies on `crehler_payment_gateway_id`.
- **`crehler:tpay:migrate-legacy-captures` — run once after `migrate-legacy-transaction-ids`.**
  Historical Tpay transactions have no `order_transaction_capture`, so the admin refund tab shows
  "no capture" and refunds are impossible. The command creates the capture the paid-subscriber
  creates for new payments (state `completed`, transaction amount, Tpay transaction id as external
  reference) for LIVE Tpay transactions in `paid` / `refunded_partially` (`refunded` opt-in via
  `--states`). Idempotent, batched by primary key, DBAL writes, `--dry-run` and `--revert`.
- `crehler:tpay:migrate-refunds --dry-run` — counts and 3 sample transaction ids, without calling
  the Tpay API or writing anything. Behaviour without the option is unchanged.

### Changed

- **Now requires Shopware `~6.7.1` and `crehler/payment-bundle: 6.7.*`.** The 6.7 bundle line itself
  requires `shopware/core: ~6.7.1`, so Shopware 6.6 is no longer supported by this release line.
  Shops on Shopware 6.6 stay on the 6.6.x line of this plugin.
- The payload factory passes the gateway description limit to the bundle's renderer
  (`TransactionDescriptionRenderer::render()`, `maxLengthBytes`).
- **The transaction description is capped at Tpay's 128-byte limit.** The SDK validates
  `description` with `strlen()`, so the limit counts bytes, not characters; an over-long value made
  Tpay reject the transaction outright.

### Fixed

- `crehler:tpay:migrate-legacy-captures --revert` no longer uses `CAST(... AS JSON)`, which MariaDB
  rejects; the marker is matched as a JSON boolean on MySQL and MariaDB alike.
- `crehler:tpay:migrate-legacy-captures` and `crehler:tpay:migrate-legacy-transaction-ids` re-check
  the Tpay payment method (and, for captures, the selected transaction states) in the write
  statement itself, so a transaction changed after its batch was read is left untouched.
- The SDK log adapter also masks `preauthorizedToken`, `tokenValue` and further payer fields, and
  masks Bearer tokens containing `/` (JSON-encoded as `\/`) in full.
- **The payload factory test suite actually runs again.** `TpayTransactionPayloadFactoryTest`
  constructed the factory without its required `TransactionDescriptionRenderer`, so every run died
  with an `ArgumentCountError` — unnoticed because the suite bootstrapped the full Shopware kernel
  (database and plugin install required) and CI runs only php-cs-fixer. The suite is pure unit
  code, so it now boots from `tests/UnitTestBootstrap.php`.
- Added a regression guard pinning `hiddenDescription` to the order transaction id: it is the
  `tr_crc` key `TpayNotificationSubscriber` matches notifications on, and repurposing it would
  silently break payment booking.

## 6.0.2

### Changed

- Now requires `crehler/payment-bundle: ^6.0 >=6.0.1` — the storefront payment poller
  relies on the bundle's 6.0.1 reconcile flow and the shipped pre-compiled storefront
  assets.

### Fixed

- **Admin order "Szczegóły" tab no longer errors for Tpay transactions.**
  `TpayGatewayDetailsProvider::mapLevel()` returned the `GatewayStatusLevel` enum
  instead of its string value, causing a `TypeError` against the `string`-typed
  `GatewayPaymentDetails::$statusLevel` — so the gateway-details panel failed to render
  even though the Tpay API call succeeded.

## 6.0.1

Maintenance release — documentation and release pipeline only, no functional changes.

### Changed

- Documentation site (MkDocs Material) is now published to GitHub Pages from the public
  `crehler/tpay` repository.
- Release workflow hardening: the public mirror ships only the `build.yml` and `docs.yml`
  workflows; internal-only workflows are stripped from the published snapshot.

## 6.0.0

First public release on `crehler/tpay`.

Built on the shared `crehler/payment-bundle` (`^6.0`): the plugin implements only the
Tpay-specific pieces (Open API client, signatures, status mapping) and inherits the
lifecycle, checkout UI, webhooks, sub-methods and transition page from the bundle.

### Features

- **BLIK (layer zero)** — the customer enters the BLIK code in the shop and pays without
  any redirect.
- **Card** — redirect by default, with optional embedded card form in checkout; 3-D Secure
  and saved cards (encrypted tokens, `crehler_tpay_saved_card`).
- **Pay-by-link** — bank selection (sub-methods pulled from the Tpay API), with the option
  to send the customer straight to their bank.
- **Refunds** — full and partial refunds from the Shopware admin order view.
- **Webhook verification** — JWS (`x-jws-signature`) plus MD5 checksum.
- **Admin connection test** and a per-order gateway-details panel ("Szczegóły").

### Requires

- PHP `~8.2 || ~8.3 || ~8.4 || ~8.5`, Shopware `~6.6 || ~6.7`
- `crehler/payment-bundle: ^6.0`
- `tpay-com/tpay-openapi-php: ^2.4`
