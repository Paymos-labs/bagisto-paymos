# Paymos Payments for Bagisto 2.x

Official zero-dependency Laravel / Bagisto 2.x payment package for [Paymos](https://paymos.io) Merchant API v1 Hosted Checkout.

Accept 4 stablecoins (**USDT**, **USDC**, **USD1**, **DAI**) and gold-backed **XAUT** across **13 mainnet deposit networks** while invoicing in any of **45 supported ISO 4217 fiat currencies** or supported crypto assets.

## Features

- **Native Bagisto 2.x integration**: Auto-discovered `PaymosServiceProvider`, `Config/paymentmethods.php`, `Config/system.php` (write-only secret fields), `Payment\Paymos`, `PaymosController`, `Routes/shop-routes.php`, and database migration (`paymos_bagisto_invoices` and `paymos_bagisto_webhook_events`).
- **Zero third-party runtime dependencies**: Requires only PHP `>= 8.1` and core extensions (`ext-curl`, `ext-hash`, `ext-json`, `ext-mbstring`).
- **Canonical HMAC-SHA256 request signing**: Locked to `https://api.paymos.io` over TLS 1.2+ with redirects disabled, RFC 3986 encode-before-sort query canonicalization, empty body hash `""`, and 6-pass route/role/environment enforcement.
- **Fail-closed webhook processing**:
  - Strict HTTP status matrix (`405`, `415` while allowing `application/json; charset=utf-8`, `413` at 1 MiB, `400`, uniform zero-oracle `401`, `409` on concurrent in-progress claim, `200`, `500` with claim rollback).
  - Constant-time `X-Webhook-Signature` verification supporting dual-secret rotation (`webhook_secret` + `previous_webhook_secret`) and configurable replay tolerance (`0..86400` seconds).
  - Mandatory **reverse-verification** (`GET /v1/invoices/{id}`) on all 5 terminal `invoice.*` events (`invoice.paid`, `invoice.paid_over`, `invoice.underpaid`, `invoice.expired`, `invoice.cancelled`), and note-only handling without `GET` or reopening on `invoice.paid_late`.
  - Strict cross-environment isolation (`pk_test_*` Sandbox vs `pk_live_*` Production) with `manual_review` quarantine + deduplication commit on verified mismatches to prevent retry storms.
- **Server-calculated refunds**: Supports `POST /v1/refunds` with `mode = full` or `mode = overpayment`.
- **Linear-time `O(N)` secret redaction**: Prevents credentials and signatures from leaking into logs, order comments, or RFC 9457 `application/problem+json` responses.

## Installation

1. Require the package in your Bagisto 2.x project:

   ```bash
   composer require paymos/bagisto-paymos
   ```

2. Run migrations to create `paymos_bagisto_invoices` and `paymos_bagisto_webhook_events`:

   ```bash
   php artisan migrate
   ```

3. Clear Laravel / Bagisto config and route caches:

   ```bash
   php artisan optimize:clear
   ```

Laravel package auto-discovery registers `Paymos\Bagisto\Providers\PaymosServiceProvider` automatically.

## Configuration

In the Bagisto Admin Panel navigate to **Configure → Sales → Payment Methods → Paymos**:

1. Set **Status** to **Active**.
2. Choose **Environment**:
   - **Sandbox** (`pk_test_*` / `sk_test_*`) for testing
   - **Live Production** (`pk_live_*` / `sk_live_*`) for real payments
3. Enter your **Project ID** (`prj_*`), **Payment API Key**, **Payment API Secret** (write-only), and **Webhook Signing Secret** (`whsec_*`, write-only).
4. Optionally configure **Previous Webhook Signing Secret** during secret rotation, **Webhook Replay Tolerance** (`0..86400` seconds, default `300`), and **Customer Fee Share** (`0..100`%).

## Webhook Setup

Configure your Paymos Merchant Dashboard webhook endpoint to point to:

```text
https://your-store.example/paymos/webhook
```

`shop-routes.php` disables Laravel CSRF middleware on `/paymos/webhook` because every delivery is authenticated via constant-time `X-Webhook-Signature` verification and reverse-verified against `GET /v1/invoices/{id}`. If your application uses custom global CSRF middleware outside Laravel's standard `VerifyCsrfToken`, add `/paymos/webhook` to its exclusion list.

## Running Tests

Zero-dependency standalone runner (PHP 8.1+):

```bash
php tests/run.php
```

PHPUnit:

```bash
composer install
composer test
```

## Support & Security

- Documentation: [https://paymos.io/docs/overview](https://paymos.io/docs/overview)
- Support: [support@paymos.io](mailto:support@paymos.io)
- Security reports: see [SECURITY.md](SECURITY.md)

## License

MIT License — Copyright (c) 2026 Paymos Labs. See [LICENSE](LICENSE).
