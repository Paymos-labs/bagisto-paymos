# Security Policy

## Supported Versions

Security fixes are released for the latest minor release line of `paymos/bagisto-paymos`.

## Reporting a Vulnerability

Please report security vulnerabilities privately to **security@paymos.io** rather than opening a public GitHub issue.

Include:
- Affected package version and PHP / Laravel / Bagisto versions.
- Reproduction steps or a redacted proof-of-concept payload (never include live credentials).
- Expected impact and suggested remediation, if known.

We acknowledge security reports within 2 business days and coordinate disclosure once a fix is released.

## Security Design Guarantees

- **Official SDK protocol boundary**: All Merchant API v1 requests, HMAC-SHA256 signing, TLS 1.2+ transport (`CURLOPT_FOLLOWLOCATION = false`), One-Click Connect (`DeviceConnectClient`), webhook signature checks, and refund verification delegate exclusively to `paymos/php-sdk` (`^1.14`).
- **Zero manual secret fields & AES-256-GCM storage**: Bagisto configuration contains no manual API key, API secret, project ID, or webhook secret inputs. Provisioned Sandbox and Live credentials are encrypted at rest with `AesGcmEnvelope` using Laravel's `config('app.key')` (with transparent rotation support across `config('app.previous_keys')`) and bound to unique AAD values.
- **Fail-closed webhook authentication & isolation**: `MultiEnvironmentWebhookVerifier` enforces constant-time HMAC-SHA256 verification across Sandbox and Live secrets with dual-`v1=` rotation and a 300-second replay window, paired with owner-fenced reservations in `paymos_bagisto_webhook_events`, `EnvironmentGuard` cross-environment isolation, mandatory `InvoiceReverseVerifier` (`GET /v1/invoices/{id}`), and `AmountGuard` triangulation.
- **Admin + CSRF protected control plane**: Connect (`/admin/paymos/connect/*`) and Refund (`/admin/paymos/refunds/*`) endpoints enforce administrator authentication and CSRF verification, reject unmanaged recipient/network/partial-amount fields before any API call, and enforce 4-condition cross-environment isolation on external refunds.
- **Secret redaction**: `Config::redactSecrets()` and `Config::__debugInfo()` prevent credentials, signing secrets, and authorization headers from leaking into logs, order comments, debug dumps, or HTTP responses.
