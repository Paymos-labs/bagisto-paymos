# Paymos für Bagisto 2

[English](README.md) | [简体中文](README.zh-CN.md) | [Русский](README.ru.md) | [Español](README.es.md) | **Deutsch** | [Türkçe](README.tr.md)

Offizielles Paymos-Zahlungsgateway-Paket für **Bagisto 2.x** (Laravel), aufgebaut auf `paymos/php-sdk`.

Akzeptieren Sie **4 Stablecoins (`USDT`, `USDC`, `USD1`, `DAI`)** sowie das **goldgedeckte `XAUT`** auf **13 Mainnet-Netzwerken** und rechnen Sie Bestellungen in **45 unterstützten Fiat-Währungen** oder unterstützten Krypto-Assets ab. Nach On-Chain-Bestätigung prüft das Modul die Rechnung per Rückwärtsabfrage gegen Paymos, erstellt die Bagisto-Rechnung und setzt die Bestellung automatisch auf `processing`.

## Voraussetzungen

- Bagisto 2.x (Laravel 10 / 11 / 12)
- PHP 8.1–8.4 mit den Erweiterungen `curl`, `hash`, `json`, `mbstring`, `openssl` und `pdo`
- Eine **HTTPS**-Shop-URL (`APP_URL`) — unverschlüsseltes HTTP wird abgelehnt
- Ein Paymos-Konto mit ausgewähltem Zielprojekt im Paymos-Dashboard

Admin- und Checkout-Texte werden in 6 Sprachen ausgeliefert: Englisch (`en`), Russisch (`ru`), Deutsch (`de`), Spanisch (`es`), Türkisch (`tr`) und Chinesisch (vereinfacht) (`zh-Hans`).

## Installation

1. Paket in Ihrem Bagisto-2.x-Projekt über Composer hinzufügen:

   ```bash
   composer require paymos/bagisto-paymos
   ```

2. Migrationen ausführen, um die 5 isolierten Paymos-Tabellen (`paymos_bagisto_settings`, `paymos_bagisto_webhook_events`, `paymos_bagisto_invoice_snapshots`, `paymos_bagisto_refund_intents`, `paymos_bagisto_refund_observations`) anzulegen:

   ```bash
   php artisan migrate
   ```

3. Laravel-Caches leeren:

   ```bash
   php artisan optimize:clear
   ```

Die Laravel-Paket-Auto-Discovery registriert `Paymos\Bagisto\Providers\PaymosServiceProvider`, Routen, Migrationen und den 10-Minuten-Abgleich automatisch.

## One-Click Connect

1. Öffnen Sie im Bagisto-Admin **Configure → Sales → Payment Methods → Paymos**, aktivieren Sie die Zahlungsart, wählen Sie den **Modus** (`Sandbox` oder `Live`) und speichern Sie.
2. Öffnen Sie das gewünschte Projekt im Paymos-Dashboard.
3. Starten Sie One-Click Connect im Bagisto-Admin (`/admin/paymos/connect`) und bestätigen Sie den Shop im Paymos-Tab.

Eine einzige Bestätigung richtet **Sandbox** und **Live** atomar ein und registriert den signierten Webhook-Endpunkt dieses Bagisto-Shops:

```text
https://<your-bagisto-store>/paymos/webhook
```

Die Bagisto-Einstellungen enthalten ausschließlich `title`, `description`, `active`, `mode` (`sandbox` / `live`) und `sort` — niemals manuelle Felder für API-Schlüssel, API-Secret, Projekt-ID oder Webhook-Secret.

## Geheimnisspeicherung und Schlüsselrotation

Zugangsdaten für Sandbox und Live sowie temporäre Device-Flow-Daten werden in einem authentifizierten **AES-256-GCM**-Umschlag (`AesGcmEnvelope`) mit Laravels `config('app.key')` verschlüsselt und in `paymos_bagisto_settings` abgelegt. Bei einer Rotation von `APP_KEY` über Laravels `APP_PREVIOUS_KEYS` entschlüsselt `CredentialStore` bestehende Umschläge transparent mit dem vorherigen Schlüssel und versiegelt sie automatisch unter dem neuen `app.key`. Geheimnisse erscheinen niemals in HTML, Logs, Debug-Ausgaben oder API-Antworten.

## Checkout, Webhooks und Abgleich

- **Absturzsichere Rechnungserstellung:** `CheckoutService` speichert vor `POST /v1/invoices` einen `creating`-Zustand und wiederholt bei verlorener Antwort exakt dieselbe `external_order_id`, denselben Betrag, dieselbe Währung, `products[]`, Projekt und Umgebung.
- **Fail-closed-Ersetzung:** Ändern sich Bestellbetrag, Währung, Modus oder Projekt — oder läuft eine frühere Paymos-Rechnung ab — prüft `InvoiceReplacement::close()`, ob die alte Rechnung geschlossen ist, bevor eine neue erstellt wird.
- **Signierte Webhooks (`/paymos/webhook`):** `MultiEnvironmentWebhookVerifier` prüft Sandbox und Live gleichzeitig (zeitkonstantes HMAC-SHA256, Dual-`v1=`-Rotation, 300-Sekunden-Zeitfenster) mit Owner-fenced-Reservierungen in `paymos_bagisto_webhook_events` (`200` bei Duplikat, `409` bei laufender Verarbeitung, `401` bei ungültiger oder abgelaufener Signatur).
- **Umgebungsisolation und Rückwärtsprüfung:** Abschlussereignisse und `invoice.paid_late` durchlaufen `EnvironmentGuard`, `InvoiceReverseVerifier` (`GET /v1/invoices/{id}`) und `AmountGuard`. Zahlungen aus der inaktiven Umgebung lösen nur eine idempotente Prüfnotiz (`200`) aus und bezahlen die Bestellung nicht. `invoice.paid_late` speichert ausschließlich eine Notiz.
- **Geplanter Abgleich:** Ein Laravel-Schedule-Job läuft alle 10 Minuten (gedrosselt auf 600 s mit 30 s Jitter), prüft bis zu 50 unbezahlte Rechnungen der letzten 24 Stunden und gleicht offene Erstattungen ab.

## Erstattungen

Serverseitig berechnete `full`- und `overpayment`-Erstattungen (`paid_over`) laufen über `RefundCoordinator` und `RefundDiscovery` auf admin- und CSRF-geschützten Routen (`/admin/paymos/refunds/*`):

- Manuelle Empfängeradressen, Netzwerke und beliebige Teilbeträge werden vor jedem API-Aufruf abgelehnt; Paymos sendet ausschließlich an die geprüfte `first_sender`-Adresse der ersten bestätigten Einzahlung zurück.
- Solange eine Erstattung `pending`, `processing` oder `unknown` ist, wird die Bagisto-Bestellung niemals vorzeitig belastet oder geschlossen. Nach bestätigtem `completed` werden `full`-Erstattungen einmalig lokal verbucht und `overpayment`-Erstattungen als Prüfnotiz dokumentiert.
- Externe Voll-Erstattungen aus dem Paymos-Dashboard/API werden erst nach allen vier Prüfungen zur Umgebungsisolation und Transaktionsparität lokal übernommen.

## Tests ausführen

Eigenständige Testsuite mit `paymos/php-sdk` (PHP 8.1–8.4):

```bash
PAYMOS_SDK_SRC=/path/to/php-sdk/src php tests/run.php
```

## Links & Lizenz

- [Dokumentation](https://paymos.io/de/docs/overview)
- [Quellcode & Issues](https://github.com/Paymos-labs/bagisto-paymos)
- [Änderungsprotokoll](CHANGELOG.md)
- [Sicherheitsrichtlinie](SECURITY.md)
- [Support](mailto:support@paymos.io)
- Lizenz: [MIT](LICENSE) — © 2026 Paymos Labs
