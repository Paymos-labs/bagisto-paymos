# Changelog

All notable changes to **Paymos Payments for Bagisto 2.x** (`paymos/bagisto-paymos`) will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.1] - 2026-12-29

- fix(commercial-plugins): use ZipArchive::OPSYS_UNIX in sylius, bagisto, and billmanager release workflows

## [1.1.0] - 2026-12-29

- feat(commercial-plugins): refactor 6 commercial plugins onto paymos/php-sdk with One-Click Connect and refunds

## [1.0.0] - 2026-12-29

### Added
- Zero-dependency Paymos Merchant API v1 PHP 8.1+ core (`Constants`, `PaymosException`, `Redactor`, `Signer`, `PaymosClient`) with canonical 45-fiat / 4-stablecoin / gold-backed `XAUT` / 13-deposit vs 11-withdrawal network catalog and 20/20 conformance vector parity.
- Fail-closed webhook subsystem (`ProblemDetails`, `WebhookVerifier`, `StateStoreInterface`, `FileStateStore`, `WebhookProcessor`) with strict HTTP status matrix, constant-time dual-secret rotation, zero secret-presence oracle, atomic `flock(LOCK_EX)` claim-before-dispatch deduplication, mandatory `GET /v1/invoices/{id}` reverse-verification for terminal `invoice.*` events, note-only `invoice.paid_late` handling, and cross-environment isolation.
- Native Bagisto 2.x / Laravel package (`PaymosServiceProvider`, `Config/paymentmethods.php`, `Config/system.php`, `Payment\Paymos`, `PaymosController`, `Routes/shop-routes.php`, and migration `2026_12_29_000001_create_paymos_tables.php`).
- Standalone zero-dependency test runner (`tests/run.php`), PHPUnit configuration, and PHP 8.1–8.4 CI workflow.
