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

- **API origin lock**: All Merchant API requests target `https://api.paymos.io` over TLS 1.2+ with HTTP redirects disabled (`CURLOPT_FOLLOWLOCATION = false`) and a 1 MiB response cap.
- **Hosted Checkout URL allowlist**: Redirect targets are strictly validated against `https://checkout.paymos.io/invoice/{id}` and `https://pay.paymos.io/i/{id}` (allowing only safe query strings such as `?returnUrl=...`) bound to the returned `invoice_id`.
- **Fail-closed webhook authentication**: Constant-time `X-Webhook-Signature` verification across primary and optional rotated `whsec_*` secrets with dummy-padding (zero secret-presence oracle, uniform HTTP `401`), configurable replay window (`0..86400`s), 1 MiB body limit, RFC 9112 framing checks, and duplicate JSON key rejection.
- **Mandatory reverse-verification & cross-environment isolation**: Every terminal `invoice.*` event (`paid`, `paid_over`, `underpaid`, `expired`, `cancelled`) is reverse-verified via `GET /v1/invoices/{id}` before mutating Bagisto order state, and cross-environment or amount/currency/project mismatches are quarantined for `manual_review` without completing the order.
- **Secret hygiene**: Admin secret fields (`api_secret`, `webhook_secret`, `previous_webhook_secret`) are marked write-only and all error envelopes / notes pass through the linear-time `O(N)` `Redactor`.
