# Paymos para Bagisto 2

[English](README.md) | [简体中文](README.zh-CN.md) | [Русский](README.ru.md) | **Español** | [Deutsch](README.de.md) | [Türkçe](README.tr.md)

Paquete oficial de pasarela de pago de Paymos para **Bagisto 2.x** (Laravel), construido sobre `paymos/php-sdk`.

Acepte **4 stablecoins (`USDT`, `USDC`, `USD1`, `DAI`)** y **`XAUT` respaldado por oro** en **13 redes principales**, facturando en cualquiera de las **45 divisas fiduciarias compatibles** o en criptoactivos compatibles. Cuando un pago se confirma en la cadena, el paquete verifica la factura directamente contra Paymos, genera la factura en Bagisto y cambia automáticamente el pedido a `processing`.

## Requisitos

- Bagisto 2.x (Laravel 10 / 11 / 12)
- PHP 8.1–8.4 con las extensiones `curl`, `hash`, `json`, `mbstring`, `openssl` y `pdo`
- Una URL de tienda con **HTTPS** (`APP_URL`) — se rechazan las conexiones sobre HTTP sin cifrar
- Una cuenta de Paymos con el proyecto de destino seleccionado en el panel de Paymos

Los textos del panel de administración y del checkout incluyen 6 idiomas: inglés (`en`), ruso (`ru`), alemán (`de`), español (`es`), turco (`tr`) y chino simplificado (`zh-Hans`).

## Instalación

1. Instale el paquete en su proyecto Bagisto 2.x con Composer:

   ```bash
   composer require paymos/bagisto-paymos
   ```

2. Ejecute las migraciones para crear las 5 tablas aisladas de Paymos (`paymos_bagisto_settings`, `paymos_bagisto_webhook_events`, `paymos_bagisto_invoice_snapshots`, `paymos_bagisto_refund_intents`, `paymos_bagisto_refund_observations`):

   ```bash
   php artisan migrate
   ```

3. Limpie las cachés de Laravel:

   ```bash
   php artisan optimize:clear
   ```

El autodescubrimiento de paquetes de Laravel registra automáticamente `Paymos\Bagisto\Providers\PaymosServiceProvider`, las rutas, las migraciones y la conciliación programada cada 10 minutos.

## Conexión en un clic

1. En el panel de Bagisto abra **Configure → Sales → Payment Methods → Paymos**, active el método de pago, elija el **Modo** (`Sandbox` o `Live`) y guarde.
2. Abra el proyecto correspondiente en el panel de Paymos.
3. Inicie la conexión desde el panel de Bagisto (`/admin/paymos/connect`) y apruebe la tienda en la pestaña de Paymos.

Una sola aprobación configura de forma atómica los entornos **Sandbox** y **Producción** (Live) y registra el endpoint de webhook firmado para su tienda Bagisto:

```text
https://<your-bagisto-store>/paymos/webhook
```

Los ajustes de Bagisto solo muestran `title`, `description`, `active`, `mode` (`sandbox` / `live`) y `sort` — nunca campos manuales de clave API, secreto API, ID de proyecto ni secreto de webhook.

## Almacenamiento de secretos y rotación de claves

Las credenciales de Sandbox y Producción, junto con el estado temporal del flujo de dispositivo, se sellan en un sobre autenticado **AES-256-GCM** (`AesGcmEnvelope`) derivado de `config('app.key')` de Laravel y se guardan en `paymos_bagisto_settings`. Al rotar `APP_KEY` mediante `APP_PREVIOUS_KEYS`, `CredentialStore` descifra automáticamente el sobre anterior y vuelve a cifrarlo con la clave activa. Los secretos nunca se exponen en HTML, registros, trazas ni respuestas de API.

## Checkout, webhooks y conciliación

- **Creación de facturas resistente a fallos:** `CheckoutService` guarda un registro `creating` antes de enviar `POST /v1/invoices` y reintenta con los mismos `external_order_id`, importe, divisa, `products[]`, proyecto y entorno si se pierde la respuesta.
- **Sustitución fail-closed:** Cuando cambia el importe, la divisa, el modo o el proyecto — o caduca una factura anterior de Paymos — `InvoiceReplacement::close()` comprueba el cierre de la factura previa antes de crear una nueva.
- **Webhooks firmados (`/paymos/webhook`):** Verificados simultáneamente para Sandbox y Producción con `MultiEnvironmentWebhookVerifier` (HMAC-SHA256 en tiempo constante, rotación dual `v1=`, ventana de 300 segundos) y deduplicación con propiedad controlada en `paymos_bagisto_webhook_events` (`200` en duplicados confirmados, `409` en entregas concurrentes, `401` ante firma inválida o caducada).
- **Aislamiento entre entornos y verificación inversa:** Todos los eventos terminales e `invoice.paid_late` pasan por `EnvironmentGuard`, `InvoiceReverseVerifier` (`GET /v1/invoices/{id}`) y `AmountGuard`. Los pagos del entorno inactivo solo dejan una nota idempotente de revisión manual (`200`) sin liquidar el pedido. `invoice.paid_late` registra solo una nota y nunca reabre pedidos cerrados.
- **Conciliación programada:** Un trabajo de Laravel `Schedule` se ejecuta cada 10 minutos (limitado a 600 s con 30 s de margen), revisa hasta 50 facturas impagadas de las últimas 24 horas y concilia reembolsos pendientes.

## Reembolsos

Los reembolsos `full` y `overpayment` (`paid_over`) calculados por el servidor funcionan mediante `RefundCoordinator` y `RefundDiscovery` en rutas protegidas con autenticación de administrador y CSRF (`/admin/paymos/refunds/*`):

- Cualquier dirección manual, red o importe parcial arbitrario se rechaza antes de llamar a la API; Paymos devuelve los fondos a la dirección `first_sender` verificada del primer depósito confirmado.
- Los cambios locales en Bagisto son asíncronamente seguros: un reembolso `pending`, `processing` o `unknown` nunca cierra el pedido antes de tiempo. Al confirmarse `completed`, un reembolso `full` se proyecta una sola vez en Bagisto y un `overpayment` añade una nota manteniendo el pedido pagado.
- Los reembolsos completos iniciados desde el panel o la API de Paymos pasan las cuatro comprobaciones de aislamiento de entorno y paridad de transacción nativa antes de reflejarse en Bagisto.

## Ejecución de pruebas

Ejecute la suite independiente sobre `paymos/php-sdk` (PHP 8.1–8.4):

```bash
PAYMOS_SDK_SRC=/path/to/php-sdk/src php tests/run.php
```

## Enlaces y licencia

- [Documentación](https://paymos.io/es/docs/overview)
- [Código fuente e incidencias](https://github.com/Paymos-labs/bagisto-paymos)
- [Historial de cambios](CHANGELOG.md)
- [Política de seguridad](SECURITY.md)
- [Soporte](mailto:support@paymos.io)
- Licencia: [MIT](LICENSE) — © 2026 Paymos Labs
