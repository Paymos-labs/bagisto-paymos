# Paymos for Bagisto 2

**English** | [简体中文](README.zh-CN.md) | [Русский](README.ru.md) | [Español](README.es.md) | [Deutsch](README.de.md) | [Türkçe](README.tr.md)

Official Paymos payment gateway package for **Bagisto 2.x** (Laravel), built on `paymos/php-sdk`.

Accept **4 stablecoins (`USDT`, `USDC`, `USD1`, `DAI`)** and **gold-backed `XAUT`** across **13 mainnet deposit networks**, invoicing in any of **45 supported fiat currencies** or supported crypto assets. When an on-chain payment confirms, the package reverse-verifies the invoice against Paymos, creates the Bagisto invoice, and moves the order to `processing` automatically.

## Requirements

- Bagisto 2.x (Laravel 10 / 11 / 12)
- PHP 8.1–8.4 with `curl`, `hash`, `json`, `mbstring`, `openssl`, and `pdo` extensions
- An **HTTPS** store URL (`APP_URL`) — connecting over plain HTTP is rejected
- A Paymos account with the target project selected in the Paymos dashboard

Admin and checkout strings ship in 6 locales: English (`en`), Russian (`ru`), German (`de`), Spanish (`es`), Turkish (`tr`), and Simplified Chinese (`zh-Hans`).

## Installation

1. Require the package in your Bagisto 2.x project:

   ```bash
   composer require paymos/bagisto-paymos
   ```

2. Run migrations to create the 5 isolated Paymos tables (`paymos_bagisto_settings`, `paymos_bagisto_webhook_events`, `paymos_bagisto_invoice_snapshots`, `paymos_bagisto_refund_intents`, `paymos_bagisto_refund_observations`):

   ```bash
   php artisan migrate
   ```

3. Clear Laravel caches:

   ```bash
   php artisan optimize:clear
   ```

Laravel package auto-discovery registers `Paymos\Bagisto\Providers\PaymosServiceProvider`, routes, migrations, and the 10-minute reconciliation schedule automatically.

## One-Click Connect

1. In Bagisto Admin, open **Configure → Sales → Payment Methods → Paymos**, set **Status** to active, choose **Mode** (`Sandbox` or `Live`), and save.
2. Open the target project in your Paymos dashboard.
3. Start One-Click Connect from your Bagisto admin (`/admin/paymos/connect`) and approve the installation in the Paymos tab.

One approval provisions both **Sandbox** and **Live** credentials atomically and registers the signed webhook endpoint for this Bagisto store:

```text
https://<your-bagisto-store>/paymos/webhook
```

Bagisto settings expose only `title`, `description`, `active`, `mode` (`sandbox` / `live`), and `sort` — never manual API key, API secret, project ID, or webhook secret fields.

## Secret storage and key rotation

Provisioned Sandbox and Live credentials and temporary device-flow state are sealed inside an authenticated **AES-256-GCM** envelope (`AesGcmEnvelope`) keyed from Laravel's `config('app.key')` and stored in `paymos_bagisto_settings`. When you rotate `APP_KEY` using Laravel's `APP_PREVIOUS_KEYS`, `CredentialStore` transparently decrypts existing envelopes with the previous key and re-seals them under the active `app.key`. Secrets are never emitted to HTML, logs, debug traces, or API responses.

## Checkout, webhooks, and reconciliation

- **Crash-safe invoice creation:** `CheckoutService` persists a `creating` snapshot before calling `POST /v1/invoices` and replays the exact same `external_order_id`, amount, currency, `products[]`, project, and environment if a response is lost.
- **Fail-closed replacement:** When the order amount, currency, mode, or project changes — or a previous Paymos invoice expires — `InvoiceReplacement::close()` verifies the old invoice is closed before creating a replacement. Paid, payable, or unreachable prior invoices block replacement for manual review.
- **Signed webhooks (`/paymos/webhook`):** Verified simultaneously across Sandbox and Live via `MultiEnvironmentWebhookVerifier` (constant-time HMAC-SHA256, dual-`v1=` rotation, 300-second replay window) with owner-fenced reservations in `paymos_bagisto_webhook_events` (`200` on committed duplicate, `409` on concurrent in-flight delivery, `401` on bad/stale signature).
- **Cross-environment isolation and reverse verification:** Every terminal event and `invoice.paid_late` is checked via `EnvironmentGuard` (`is_test` parity + active mode match; inactive-environment payments record an idempotent manual-review note with HTTP `200` without settling the order), `InvoiceReverseVerifier` (`GET /v1/invoices/{id}`), and `AmountGuard` triangulation. `invoice.paid_late` records a note only and never reopens or settles closed orders.
- **Scheduled reconciliation:** `PaymosServiceProvider` schedules a 10-minute job (throttled to 600 s with 30 s jitter) sweeping up to 50 unpaid Paymos invoices from the last 24 hours and reconciling pending refunds.

## Refunds

Server-calculated `full` and `overpayment` (`paid_over`) refunds are managed through `RefundCoordinator` and `RefundDiscovery` on admin+CSRF protected routes (`/admin/paymos/refunds/*`):

- Arbitrary recipient addresses, networks, and partial amounts are rejected before any API call; Paymos returns funds to the verified `first_sender` address recorded on the original deposit.
- Local order updates are strictly async-safe: pending, processing, or unknown refunds never debit or close the Bagisto order prematurely. Once Paymos confirms `completed`, `full` refunds project once into Bagisto and `overpayment` refunds add an audit note while keeping the order paid.
- Externally created Dashboard/API full refunds pass all four cross-environment isolation and native-transaction parity checks before projecting locally.

## Testing

Run the standalone test suite against `paymos/php-sdk` (PHP 8.1–8.4):

```bash
PAYMOS_SDK_SRC=/path/to/php-sdk/src php tests/run.php
```

## Links & License

- [Documentation](https://paymos.io/docs/overview)
- [Source & Issues](https://github.com/Paymos-labs/bagisto-paymos)
- [Changelog](CHANGELOG.md)
- [Security Policy](SECURITY.md)
- [Support](mailto:support@paymos.io)
- License: [MIT](LICENSE) — © 2026 Paymos Labs
