# Bagisto 2 için Paymos

[English](README.md) | [简体中文](README.zh-CN.md) | [Русский](README.ru.md) | [Español](README.es.md) | [Deutsch](README.de.md) | **Türkçe**

`paymos/php-sdk` üzerine kurulu resmi **Bagisto 2.x** (Laravel) Paymos ödeme ağ geçidi paketidir.

**13 ana ağ** üzerinden **4 stablecoin (`USDT`, `USDC`, `USD1`, `DAI`)** ve **altın destekli `XAUT`** kabul edin; siparişleri **45 desteklenen itibari para birimi** veya desteklenen kripto varlıklarla fiyatlandırın. Zincir üzerindeki ödeme onaylandığında paket faturayı Paymos üzerinde ters doğrulamadan geçirir, Bagisto faturasını oluşturur ve siparişi otomatik olarak `processing` durumuna geçirir.

## Gereksinimler

- Bagisto 2.x (Laravel 10 / 11 / 12)
- `curl`, `hash`, `json`, `mbstring`, `openssl` ve `pdo` uzantıları etkin PHP 8.1–8.4
- **HTTPS** kullanan bir mağaza URL’si (`APP_URL`) — düz HTTP bağlantıları reddedilir
- Paymos panelinde hedef projenin seçili olduğu bir Paymos hesabı

Yönetici ve ödeme metinleri 6 dilde sunulur: İngilizce (`en`), Rusça (`ru`), Almanca (`de`), İspanyolca (`es`), Türkçe (`tr`) ve Basitleştirilmiş Çince (`zh-Hans`).

## Kurulum

1. Paketi Bagisto 2.x projenize Composer ile ekleyin:

   ```bash
   composer require paymos/bagisto-paymos
   ```

2. 5 izole Paymos tablosunu (`paymos_bagisto_settings`, `paymos_bagisto_webhook_events`, `paymos_bagisto_invoice_snapshots`, `paymos_bagisto_refund_intents`, `paymos_bagisto_refund_observations`) oluşturmak için migrasyonları çalıştırın:

   ```bash
   php artisan migrate
   ```

3. Laravel önbelleklerini temizleyin:

   ```bash
   php artisan optimize:clear
   ```

Laravel paket otomatik keşfi `Paymos\Bagisto\Providers\PaymosServiceProvider` sınıfını, rotaları, migrasyonları ve 10 dakikalık zamanlanmış mutabakat görevini otomatik olarak kaydeder.

## Tek Tıkla Bağlantı

1. Bagisto Yönetim Panelinde **Configure → Sales → Payment Methods → Paymos** bölümünü açın, ödeme yöntemini etkinleştirin, **Mod** (`Sandbox` veya `Live`) seçin ve kaydedin.
2. Paymos panelinde hedef projeyi açın.
3. Bagisto yönetici sayfasından (`/admin/paymos/connect`) bağlantıyı başlatın ve açılan Paymos sekmesinde mağazayı onaylayın.

Tek bir onay hem **Sandbox** hem de **Canlı** (Live) ortam bilgilerini atomik olarak oluşturur ve mağazanızın imzalı webhook uç noktasını kaydeder:

```text
https://<your-bagisto-store>/paymos/webhook
```

Bagisto ayarları yalnızca `title`, `description`, `active`, `mode` (`sandbox` / `live`) ve `sort` alanlarını içerir — elle girilen API anahtarı, API gizli anahtarı, proje ID’si veya webhook gizli anahtarı alanı yoktur.

## Gizli bilgi saklama ve anahtar rotasyonu

Sandbox ve Canlı ortam kimlik bilgileri ile geçici cihaz akışı durumu, Laravel’in `config('app.key')` anahtarıyla **AES-256-GCM** zarfında (`AesGcmEnvelope`) mühürlenerek `paymos_bagisto_settings` tablosunda saklanır. Laravel `APP_PREVIOUS_KEYS` ile `APP_KEY` yenilendiğinde `CredentialStore` mevcut zarfları eski anahtarla açıp yeni `app.key` altında otomatik olarak yeniden mühürler. Gizli bilgiler hiçbir zaman HTML, günlük, hata ayıklama çıktısı veya API yanıtlarına yazdırılmaz.

## Ödeme, webhook’lar ve mutabakat

- **Çökmeye dayanıklı fatura oluşturma:** `CheckoutService`, `POST /v1/invoices` çağrısından önce `creating` kaydını saklar ve yanıt kaybolursa aynı `external_order_id`, tutar, para birimi, `products[]`, proje ve ortamla isteği yeniden oynatır.
- **Güvenli durdurmalı (fail-closed) yenileme:** Sipariş tutarı, para birimi, mod veya proje değiştiğinde ya da önceki fatura süresi dolduğunda, yeni fatura oluşturulmadan önce `InvoiceReplacement::close()` eski faturanın kapandığını doğrular.
- **İmzalı webhook’lar (`/paymos/webhook`):** `MultiEnvironmentWebhookVerifier` ile Sandbox ve Canlı ortamlarında eşzamanlı doğrulanır (sabit zamanlı HMAC-SHA256, çift `v1=` rotasyonu, 300 saniyelik pencere) ve `paymos_bagisto_webhook_events` içinde sahip-kilitli tekilleştirme uygulanır (`200` yinelenen, `409` eşzamanlı işleniyor, `401` geçersiz/eski imza).
- **Ortam izolasyonu ve ters doğrulama:** Nihai olaylar ve `invoice.paid_late`, `EnvironmentGuard`, `InvoiceReverseVerifier` (`GET /v1/invoices/{id}`) ve `AmountGuard` kontrollerinden geçer. Etkin olmayan ortamdaki ödemeler siparişi ödemeden yalnızca idempotent manuel inceleme notu (`200`) kaydeder. `invoice.paid_late` yalnızca not ekler ve kapalı siparişleri yeniden açmaz.
- **Zamanlanmış mutabakat:** 10 dakikalık Laravel `Schedule` görevi (600 sn sınır, 30 sn tolerans) son 24 saate ait en fazla 50 ödenmemiş faturayı tarar ve bekleyen iadeleri mutabık kılar.

## İadeler

Sunucu tarafından hesaplanan `full` ve `overpayment` (`paid_over`) iadeleri yönetici ve CSRF korumalı rotalar (`/admin/paymos/refunds/*`) üzerinden `RefundCoordinator` ve `RefundDiscovery` ile yürütülür:

- Elle girilen alıcı adresi, ağ veya keyfi kısmi tutarlar herhangi bir API çağrısından önce reddedilir; Paymos fonları ilk onaylı yatırmanın doğrulanmış `first_sender` adresine gönderir.
- İade `pending`, `processing` veya `unknown` durumundayken Bagisto siparişi erken kapatılmaz. Paymos `completed` onayını verdiğinde `full` iade Bagisto’ya tam bir kez işlenir, `overpayment` iadesi ise siparişi ödenmiş tutarak bir denetim notu ekler.
- Paymos paneli veya API üzerinden dışarıdan başlatılan tam iadeler, dört ortam izolasyonu ve yerel işlem paritesi kontrolünün tümünden geçmeden Bagisto’ya yansıtılmaz.

## Testleri çalıştırma

`paymos/php-sdk` ile bağımsız test paketini çalıştırın (PHP 8.1–8.4):

```bash
PAYMOS_SDK_SRC=/path/to/php-sdk/src php tests/run.php
```

## Bağlantılar ve Lisans

- [Dokümantasyon](https://paymos.io/tr/docs/overview)
- [Kaynak kodu ve sorunlar](https://github.com/Paymos-labs/bagisto-paymos)
- [Değişiklik günlüğü](CHANGELOG.md)
- [Güvenlik Politikası](SECURITY.md)
- [Destek](mailto:support@paymos.io)
- Lisans: [MIT](LICENSE) — © 2026 Paymos Labs
