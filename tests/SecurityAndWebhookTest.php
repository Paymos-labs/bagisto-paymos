<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Tests;

use Illuminate\Http\Request;
use Paymos\Bagisto\Http\Controllers\PaymosController;
use Paymos\Bagisto\Internal\CallbackProcessor;
use Paymos\Bagisto\Internal\Config;
use Paymos\Bagisto\Internal\ConnectHandler;
use Paymos\Bagisto\Internal\CredentialStore;
use Paymos\Bagisto\Internal\InMemoryDbDriver;
use Paymos\Bagisto\Internal\PdoEventStore;
use Paymos\Bagisto\Internal\SnapshotStore;
use Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use PHPUnit\Framework\TestCase;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;

final class SecurityAndWebhookTest extends TestCase
{
    private const SANDBOX_API_KEY = 'pk_test_bagisto_key_001';
    private const SANDBOX_API_SECRET = 'sk_test_bagisto_secret_001';
    private const SANDBOX_PROJECT_ID = 'prj_sandbox_bagisto_001';
    private const SANDBOX_WEBHOOK_SECRET = 'whsec_sandbox_bagisto_secret_001';

    private const LIVE_API_KEY = 'pk_live_bagisto_key_001';
    private const LIVE_API_SECRET = 'sk_live_bagisto_secret_001';
    private const LIVE_PROJECT_ID = 'prj_live_bagisto_001';
    private const LIVE_WEBHOOK_SECRET = 'whsec_live_bagisto_secret_001';

    private const NOW = 1767000000;

    protected function setUp(): void
    {
        BagistoTestRegistry::reset();
    }

    public function testZeroCustomProtocolFilesAndStrictSdkComposerContract(): void
    {
        $root = dirname(__DIR__);

        $forbiddenPaths = [
            'src/Client',
            'src/Webhook',
            'tests/fixtures/contract.json',
            'tests/ConformanceVectorsTest.php',
            'src/Client/Constants.php',
            'src/Client/Signer.php',
            'src/Client/PaymosClient.php',
            'src/Webhook/WebhookVerifier.php',
            'src/Webhook/WebhookProcessor.php',
            'src/Webhook/FileStateStore.php',
            'src/Webhook/ProblemDetails.php',
        ];
        foreach ($forbiddenPaths as $rel) {
            self::assertFalse(file_exists($root . '/' . $rel), 'Forbidden v1 legacy path still exists: ' . $rel);
        }

        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        self::assertTrue(is_array($composer));
        self::assertArrayNotHasKey('version', $composer);
        self::assertSame('https://paymos.io', $composer['homepage'] ?? null);
        self::assertSame('^1.14', $composer['require']['paymos/php-sdk'] ?? null);
        self::assertSame('>=8.1', $composer['require']['php'] ?? null);
        self::assertSame('*', $composer['require']['ext-openssl'] ?? null);
        self::assertSame('*', $composer['require']['ext-pdo'] ?? null);
        self::assertSame('*', $composer['require']['ext-hash'] ?? null);
        self::assertArrayHasKey('bagisto/bagisto', $composer['suggest'] ?? []);
        self::assertArrayHasKey('laravel/framework', $composer['suggest'] ?? []);

        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Config::PLUGIN_VERSION);
    }

    public function testConfigRedactsSecretsAndDebugInfoMasksCredentials(): void
    {
        $config = Config::fromSettings(['mode' => 'sandbox'], $this->sampleCredentials());

        $raw = 'Auth HMAC-SHA256 sig12345 failed for '
            . self::SANDBOX_API_SECRET . ' and ' . self::LIVE_WEBHOOK_SECRET
            . ' key ' . self::LIVE_API_KEY;
        $sanitized = $config->sanitizeMessage($raw);

        self::assertStringNotContainsString(self::SANDBOX_API_SECRET, $sanitized);
        self::assertStringNotContainsString(self::LIVE_WEBHOOK_SECRET, $sanitized);
        self::assertStringNotContainsString(self::LIVE_API_KEY, $sanitized);
        self::assertStringNotContainsString('sig12345', $sanitized);
        self::assertStringContainsString('[REDACTED]', $sanitized);

        $debug = $config->__debugInfo();
        self::assertSame('[REDACTED]', $debug['environments']['sandbox']['api_secret']);
        self::assertSame('[REDACTED]', $debug['environments']['sandbox']['webhook_secret']);
        self::assertSame('[REDACTED]', $debug['environments']['live']['api_secret']);
        self::assertSame('[REDACTED]', $debug['environments']['live']['webhook_secret']);
    }

    public function testCredentialStoreAesGcmAndLaravelPreviousKeysRotationReSealsEnvelope(): void
    {
        $db = new InMemoryDbDriver();
        $oldKey = 'base64:' . base64_encode(str_repeat('A', 32));
        $newKey = 'base64:' . base64_encode(str_repeat('B', 32));

        BagistoTestRegistry::$laravelConfig['app.key'] = $oldKey;
        BagistoTestRegistry::$laravelConfig['app.previous_keys'] = [];

        $store = new CredentialStore($db, null, static fn (): int => self::NOW);
        $store->saveCredentials($this->sampleCredentials());

        $rawEnvelope = $store->getSetting('credentials_v1');
        self::assertNotNull($rawEnvelope);
        self::assertStringNotContainsString(self::SANDBOX_API_SECRET, (string) $rawEnvelope);
        self::assertStringNotContainsString(self::LIVE_WEBHOOK_SECRET, (string) $rawEnvelope);

        // Rotate app.key with oldKey present in app.previous_keys
        BagistoTestRegistry::$laravelConfig['app.key'] = $newKey;
        BagistoTestRegistry::$laravelConfig['app.previous_keys'] = [$oldKey];

        $loaded = $store->loadCredentials();
        self::assertSame(self::SANDBOX_PROJECT_ID, $loaded['sandbox']['project_id']);
        self::assertSame(self::LIVE_PROJECT_ID, $loaded['live']['project_id']);

        // Envelope was transparently re-sealed under newKey: removing oldKey must still decrypt!
        $reSealedEnvelope = $store->getSetting('credentials_v1');
        self::assertNotSame($rawEnvelope, $reSealedEnvelope);
        BagistoTestRegistry::$laravelConfig['app.previous_keys'] = [];

        $reloaded = $store->loadCredentials();
        self::assertSame(self::LIVE_API_SECRET, $reloaded['live']['api_secret']);

        // Fail-closed when app.key is missing
        BagistoTestRegistry::$laravelConfig['app.key'] = '';
        $this->expectException(\RuntimeException::class);
        $store->loadCredentials();
    }

    public function testConnectHandlerStartPollAndStrictBindingValidation(): void
    {
        $db = new InMemoryDbDriver();
        $store = new CredentialStore($db, null, static fn (): int => self::NOW);
        $creds = $this->sampleCredentials();

        $transport = new MockTransport([
            new HttpResponse(200, (string) json_encode([
                'device_code' => 'dev_code_bagisto_1',
                'user_code' => 'ABCD-1234',
                'verification_uri_complete' => 'https://app.paymos.io/connect/cms?user_code=ABCD-1234',
                'expires_in' => 600,
                'interval' => 5,
            ]), ['content-type' => 'application/json']),
            new HttpResponse(400, (string) json_encode(['error' => 'authorization_pending']), ['content-type' => 'application/json']),
            new HttpResponse(200, (string) json_encode([
                'paymos_config' => [
                    'plugin' => 'bagisto',
                    'source_url' => 'https://shop.example',
                    'environments' => $creds,
                ],
            ]), ['content-type' => 'application/json']),
        ]);

        $handler = new ConnectHandler($store, $transport, static function (): void {
        });

        // Reject HTTP source URL
        $rejectedHttp = false;
        try {
            $handler->start('http://shop.example');
        } catch (\InvalidArgumentException $e) {
            $rejectedHttp = true;
        }
        self::assertTrue($rejectedHttp);

        $started = $handler->start('https://shop.example/', 'https://shop.example/admin/paymos/connect');
        self::assertSame('ABCD-1234', $started['user_code']);
        self::assertStringContainsString('cms=bagisto', $started['verification_url']);

        $pending = $handler->poll('https://shop.example');
        self::assertSame('authorization_pending', $pending['status']);

        $connected = $handler->poll('https://shop.example');
        self::assertSame('connected', $connected['status']);

        $saved = $store->loadCredentials();
        self::assertSame(self::SANDBOX_API_KEY, $saved['sandbox']['api_key']);
        self::assertSame(self::LIVE_API_KEY, $saved['live']['api_key']);
        self::assertSame([], $store->loadState());
    }

    public function testConnectHandlerRejectsMismatchedPluginOrSourceUrl(): void
    {
        $db = new InMemoryDbDriver();
        $store = new CredentialStore($db, null, static fn (): int => self::NOW);

        $transport = new MockTransport([
            new HttpResponse(200, (string) json_encode([
                'device_code' => 'dev_code_mismatch',
                'user_code' => 'WXYZ-9999',
                'verification_uri_complete' => 'https://app.paymos.io/connect/cms?user_code=WXYZ-9999',
                'expires_in' => 600,
                'interval' => 5,
            ]), ['content-type' => 'application/json']),
            new HttpResponse(200, (string) json_encode([
                'paymos_config' => [
                    'plugin' => 'sylius',
                    'source_url' => 'https://shop.example',
                    'environments' => $this->sampleCredentials(),
                ],
            ]), ['content-type' => 'application/json']),
        ]);

        $handler = new ConnectHandler($store, $transport, static function (): void {
        });
        $handler->start('https://shop.example');

        $failed = false;
        try {
            $handler->poll('https://shop.example');
        } catch (\RuntimeException $e) {
            $failed = true;
        }
        self::assertTrue($failed);
        self::assertSame([], $store->loadCredentials());
        self::assertSame([], $store->loadState());
    }

    public function testWebhookInvoicePaidReverseVerifiedSettlesOnceAndDeduplicates(): void
    {
        [$controller, $db, $orderRepo, $invoiceRepo, $order] = $this->makeWiredController('sandbox', [
            new HttpResponse(200, (string) json_encode($this->invoicePayload(
                'inv_bagisto_paid_1',
                'bagisto_' . '1001' . '_0',
                '100.00',
                'USD',
                'paid',
                true,
                '0xtx_confirmed_001'
            )), ['content-type' => 'application/json']),
        ]);

        $this->seedSnapshot($db, (string) $order->id, 'inv_bagisto_paid_1', '100.00', 'USD', 'sandbox');

        $rawBody = (string) json_encode([
            'event_id' => 'evt_paid_001',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload(
                'inv_bagisto_paid_1',
                'bagisto_' . $order->id . '_0',
                '100.00',
                'USD',
                'paid',
                true,
                '0xtx_confirmed_001'
            ),
        ]);
        $sig = $this->signWebhook($rawBody, self::SANDBOX_WEBHOOK_SECRET, self::NOW);

        $resp1 = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $sig], $rawBody));
        self::assertSame(200, $resp1->getStatusCode());
        $body1 = json_decode($resp1->getContent(), true);
        self::assertTrue($body1['applied'] ?? false);
        self::assertSame('0xtx_confirmed_001', $body1['transaction_id'] ?? null);
        self::assertSame('processing', $orderRepo->find($order->id)->status);
        self::assertCount(1, $invoiceRepo->createdInvoices);

        // Duplicate delivery -> 200 duplicate, no second invoice
        $resp2 = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $sig], $rawBody));
        self::assertSame(200, $resp2->getStatusCode());
        $body2 = json_decode($resp2->getContent(), true);
        self::assertTrue($body2['duplicate'] ?? false);
        self::assertCount(1, $invoiceRepo->createdInvoices);
    }

    public function testWebhookDualSecretRotationSignatureAccepted(): void
    {
        [$controller, $db, $orderRepo, $invoiceRepo, $order] = $this->makeWiredController('sandbox', [
            new HttpResponse(200, (string) json_encode($this->invoicePayload(
                'inv_bagisto_rot_1',
                'bagisto_1001_0',
                '100.00',
                'USD',
                'paid',
                true,
                '0xtx_rot_1'
            )), ['content-type' => 'application/json']),
        ]);
        $this->seedSnapshot($db, (string) $order->id, 'inv_bagisto_rot_1', '100.00', 'USD', 'sandbox');

        $rawBody = (string) json_encode([
            'event_id' => 'evt_rot_001',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload('inv_bagisto_rot_1', 'bagisto_1001_0', '100.00', 'USD', 'paid', true, '0xtx_rot_1'),
        ]);
        $oldHex = hash_hmac('sha256', self::NOW . '.' . $rawBody, 'whsec_old_rotated_secret');
        $curHex = hash_hmac('sha256', self::NOW . '.' . $rawBody, self::SANDBOX_WEBHOOK_SECRET);
        $sig = 't=' . self::NOW . ',v1=' . $oldHex . ',v1=' . $curHex;

        $resp = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $sig], $rawBody));
        self::assertSame(200, $resp->getStatusCode());
        self::assertSame('processing', $orderRepo->find($order->id)->status);
        self::assertCount(1, $invoiceRepo->createdInvoices);
    }

    public function testWebhookRejectsBadSignatureStaleTimestampNonPostAndInFlight(): void
    {
        [$controller, $db, , , $order] = $this->makeWiredController('sandbox', []);
        $this->seedSnapshot($db, (string) $order->id, 'inv_sec_1', '100.00', 'USD', 'sandbox');

        $rawBody = (string) json_encode([
            'event_id' => 'evt_sec_1',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload('inv_sec_1', 'bagisto_1001_0', '100.00', 'USD', 'paid', true),
        ]);

        // Non-POST -> 405
        $r405 = $controller->webhook(new Request('GET', [], ''));
        self::assertSame(405, $r405->getStatusCode());

        // Bad signature -> 401
        $r401Bad = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => 't=' . self::NOW . ',v1=' . str_repeat('0', 64)], $rawBody));
        self::assertSame(401, $r401Bad->getStatusCode());

        // Stale timestamp (>300s) -> 401
        $staleSig = $this->signWebhook($rawBody, self::SANDBOX_WEBHOOK_SECRET, self::NOW - 600);
        $r401Stale = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $staleSig], $rawBody));
        self::assertSame(401, $r401Stale->getStatusCode());

        // In-flight reservation held by another worker -> 409
        $otherStore = new PdoEventStore($db, static fn (): int => self::NOW);
        self::assertTrue($otherStore->remember('evt_sec_1', 86400));

        $validSig = $this->signWebhook($rawBody, self::SANDBOX_WEBHOOK_SECRET, self::NOW);
        $r409 = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $validSig], $rawBody));
        self::assertSame(409, $r409->getStatusCode());
        self::assertSame('event_in_progress', json_decode($r409->getContent(), true)['error'] ?? null);
    }

    public function testWebhookCrossEnvironmentSandboxToLiveBlocksSettlementWith200ManualReview(): void
    {
        // Active mode is LIVE; incoming webhook is signed with SANDBOX secret for a sandbox snapshot
        [$controller, $db, $orderRepo, $invoiceRepo, $order] = $this->makeWiredController('live', []);
        $this->seedSnapshot($db, (string) $order->id, 'inv_cross_env_1', '100.00', 'USD', 'sandbox');

        $rawBody = (string) json_encode([
            'event_id' => 'evt_cross_env_1',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload('inv_cross_env_1', 'bagisto_1001_0', '100.00', 'USD', 'paid', true),
        ]);
        $sig = $this->signWebhook($rawBody, self::SANDBOX_WEBHOOK_SECRET, self::NOW);

        $resp = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $sig], $rawBody));
        self::assertSame(200, $resp->getStatusCode());
        $decoded = json_decode($resp->getContent(), true);
        self::assertSame('environment_mismatch', $decoded['reason'] ?? null);
        self::assertFalse($decoded['applied'] ?? true);
        self::assertTrue($decoded['manual_review'] ?? false);

        // Order MUST remain pending and NOT invoiced
        self::assertSame('pending', $orderRepo->find($order->id)->status);
        self::assertCount(0, $invoiceRepo->createdInvoices);
        self::assertCount(1, $controller->getRecordedNotes());
        self::assertStringContainsString('Automatic settlement blocked', $controller->getRecordedNotes()[0]['note']);
    }

    public function testWebhookIsTestMismatchReturns400WithoutSettlement(): void
    {
        [$controller, $db, $orderRepo, $invoiceRepo, $order] = $this->makeWiredController('sandbox', []);
        $this->seedSnapshot($db, (string) $order->id, 'inv_istest_1', '100.00', 'USD', 'sandbox');

        // Signed with SANDBOX secret, but payload claims is_test = false
        $rawBody = (string) json_encode([
            'event_id' => 'evt_istest_1',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload('inv_istest_1', 'bagisto_1001_0', '100.00', 'USD', 'paid', false),
        ]);
        $sig = $this->signWebhook($rawBody, self::SANDBOX_WEBHOOK_SECRET, self::NOW);

        $resp = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $sig], $rawBody));
        self::assertSame(400, $resp->getStatusCode());
        self::assertSame('environment_mismatch', json_decode($resp->getContent(), true)['reason'] ?? null);
        self::assertSame('pending', $orderRepo->find($order->id)->status);
        self::assertCount(0, $invoiceRepo->createdInvoices);
    }

    public function testWebhookReverseVerifyAndAmountGuardBlockMismatchedSettlement(): void
    {
        // 1. Reverse verify returns pending while webhook claims paid -> 400
        [$controller1, $db1, $orderRepo1, $invoiceRepo1, $order1] = $this->makeWiredController('sandbox', [
            new HttpResponse(200, (string) json_encode($this->invoicePayload(
                'inv_rv_fail',
                'bagisto_1001_0',
                '100.00',
                'USD',
                'awaiting_client',
                true
            )), ['content-type' => 'application/json']),
        ]);
        $this->seedSnapshot($db1, (string) $order1->id, 'inv_rv_fail', '100.00', 'USD', 'sandbox');

        $raw1 = (string) json_encode([
            'event_id' => 'evt_rv_fail',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload('inv_rv_fail', 'bagisto_1001_0', '100.00', 'USD', 'paid', true),
        ]);
        $resp1 = $controller1->webhook(new Request('POST', ['X-Webhook-Signature' => $this->signWebhook($raw1, self::SANDBOX_WEBHOOK_SECRET, self::NOW)], $raw1));
        self::assertSame(400, $resp1->getStatusCode());
        self::assertSame('reverse_verification_failed', json_decode($resp1->getContent(), true)['reason'] ?? null);
        self::assertSame('pending', $orderRepo1->find($order1->id)->status);
        self::assertCount(0, $invoiceRepo1->createdInvoices);

        // 2. AmountGuard mismatch: Bagisto order changed to 150.00 while snapshot/invoice is 100.00 -> 400
        [$controller2, $db2, $orderRepo2, $invoiceRepo2, $order2] = $this->makeWiredController('sandbox', [
            new HttpResponse(200, (string) json_encode($this->invoicePayload(
                'inv_amt_fail',
                'bagisto_1001_0',
                '100.00',
                'USD',
                'paid',
                true
            )), ['content-type' => 'application/json']),
        ]);
        $order2->grand_total = 150.00;
        $this->seedSnapshot($db2, (string) $order2->id, 'inv_amt_fail', '100.00', 'USD', 'sandbox');

        $raw2 = (string) json_encode([
            'event_id' => 'evt_amt_fail',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload('inv_amt_fail', 'bagisto_1001_0', '100.00', 'USD', 'paid', true),
        ]);
        $resp2 = $controller2->webhook(new Request('POST', ['X-Webhook-Signature' => $this->signWebhook($raw2, self::SANDBOX_WEBHOOK_SECRET, self::NOW)], $raw2));
        self::assertSame(400, $resp2->getStatusCode());
        self::assertSame('amount_or_currency_mismatch', json_decode($resp2->getContent(), true)['reason'] ?? null);
        self::assertSame('pending', $orderRepo2->find($order2->id)->status);
        self::assertCount(0, $invoiceRepo2->createdInvoices);
        self::assertStringContainsString('Manual review:', $controller2->getRecordedNotes()[0]['note']);
    }

    public function testWebhookPaidLateIsIdempotentNoteOnlyAndNeverSettlesOrReopens(): void
    {
        $paidLateInvoice = $this->invoicePayload('inv_late_1', 'bagisto_1001_0', '100.00', 'USD', 'expired', true);
        $paidLateInvoice['paid_late_at'] = '2026-12-29T12:00:00Z';

        [$controller, $db, $orderRepo, $invoiceRepo, $order] = $this->makeWiredController('sandbox', [
            new HttpResponse(200, (string) json_encode($paidLateInvoice), ['content-type' => 'application/json']),
            new HttpResponse(200, (string) json_encode($paidLateInvoice), ['content-type' => 'application/json']),
        ]);
        $order->status = 'canceled';
        $this->seedSnapshot($db, (string) $order->id, 'inv_late_1', '100.00', 'USD', 'sandbox', 'expired');

        $raw1 = (string) json_encode([
            'event_id' => 'evt_late_1',
            'event_type' => 'invoice.paid_late',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $paidLateInvoice,
        ]);
        $resp1 = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $this->signWebhook($raw1, self::SANDBOX_WEBHOOK_SECRET, self::NOW)], $raw1));
        self::assertSame(200, $resp1->getStatusCode());
        $body1 = json_decode($resp1->getContent(), true);
        self::assertTrue($body1['paid_late_noted'] ?? false);
        self::assertTrue($body1['applied'] ?? false);
        self::assertSame('canceled', $orderRepo->find($order->id)->status);
        self::assertCount(0, $invoiceRepo->createdInvoices);
        self::assertCount(1, $controller->getRecordedNotes());

        // Different event_id for same paid_late -> still note-only, atomic guard prevents second note!
        $raw2 = (string) json_encode([
            'event_id' => 'evt_late_2',
            'event_type' => 'invoice.paid_late',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $paidLateInvoice,
        ]);
        $resp2 = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $this->signWebhook($raw2, self::SANDBOX_WEBHOOK_SECRET, self::NOW)], $raw2));
        self::assertSame(200, $resp2->getStatusCode());
        self::assertFalse(json_decode($resp2->getContent(), true)['applied'] ?? true);
        self::assertCount(1, $controller->getRecordedNotes());
    }

    public function testWebhookTransient503ReleasesReservationAndUpstream4xxReturns502(): void
    {
        // 503 on reverse verify -> returns 503 and releases reservation so retry succeeds
        [$controller, $db, $orderRepo, , $order] = $this->makeWiredController('sandbox', [
            new HttpResponse(503, (string) json_encode(['detail' => 'Service unavailable']), ['content-type' => 'application/json']),
            new HttpResponse(404, (string) json_encode(['detail' => 'Invoice not found']), ['content-type' => 'application/json']),
        ]);
        $this->seedSnapshot($db, (string) $order->id, 'inv_503_1', '100.00', 'USD', 'sandbox');

        $raw = (string) json_encode([
            'event_id' => 'evt_503_1',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $this->invoicePayload('inv_503_1', 'bagisto_1001_0', '100.00', 'USD', 'paid', true),
        ]);
        $sig = $this->signWebhook($raw, self::SANDBOX_WEBHOOK_SECRET, self::NOW);

        // RetryingTransport retries 503 up to max attempts or direct transport returns 503 -> 503
        $resp503 = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $sig], $raw));
        self::assertSame(503, $resp503->getStatusCode());

        // Because reservation was released, same event_id is NOT 409/duplicate on retry -> gets 502 from 404 upstream
        $resp502 = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $sig], $raw));
        self::assertSame(502, $resp502->getStatusCode());
        self::assertSame('pending', $orderRepo->find($order->id)->status);
    }

    public function testPdoEventStoreOwnerFencingAndCasTakeover(): void
    {
        $now = self::NOW;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $db = new InMemoryDbDriver();
        $workerA = new PdoEventStore($db, $clock);
        $workerB = new PdoEventStore($db, $clock);

        self::assertTrue($workerA->remember('evt_fence_1', 3600));
        self::assertFalse($workerB->remember('evt_fence_1', 3600));

        // Advance past 300s reservation TTL -> workerB takes over via CAS
        $now += PdoEventStore::RESERVATION_SECONDS + 5;
        self::assertTrue($workerB->remember('evt_fence_1', 3600));

        // Stale workerA cannot commit or release workerB's reservation
        self::assertFalse($workerA->commit('evt_fence_1'));
        $workerA->release('evt_fence_1');

        // workerB commits cleanly
        self::assertTrue($workerB->commit('evt_fence_1'));
        self::assertTrue($workerB->isCommitted('evt_fence_1'));
    }

    /**
     * @param list<HttpResponse> $responses
     * @return array{0: PaymosController, 1: InMemoryDbDriver, 2: OrderRepository, 3: InvoiceRepository, 4: object}
     */
    private function makeWiredController(string $mode, array $responses): array
    {
        $db = new InMemoryDbDriver();
        $clock = static fn (): int => self::NOW;
        $store = new CredentialStore($db, null, $clock);
        $store->saveCredentials($this->sampleCredentials());

        $orderRepo = new OrderRepository();
        $invoiceRepo = new InvoiceRepository($orderRepo);
        $order = $orderRepo->create([
            'grand_total' => 100.00,
            'cart_currency_code' => 'USD',
            'items' => [(object) ['id' => 1, 'name' => 'Widget', 'quantity' => 1]],
        ]);

        $transport = new MockTransport($responses);
        $controller = new PaymosController(
            $orderRepo,
            $invoiceRepo,
            $db,
            $transport,
            ['mode' => $mode],
            $clock
        );

        return [$controller, $db, $orderRepo, $invoiceRepo, $order];
    }

    private function seedSnapshot(
        InMemoryDbDriver $db,
        string $orderId,
        string $paymosInvoiceId,
        string $amount,
        string $currency,
        string $env,
        string $status = 'created'
    ): void {
        $snapshots = new SnapshotStore($db, static fn (): int => self::NOW);
        $snapshots->save([
            'external_order_id' => 'bagisto_' . $orderId . '_0',
            'paymos_invoice_id' => $paymosInvoiceId,
            'platform_ref' => $orderId,
            'amount' => $amount,
            'invoice_total' => $amount,
            'currency' => $currency,
            'environment' => $env,
            'project_id' => $env === 'sandbox' ? self::SANDBOX_PROJECT_ID : self::LIVE_PROJECT_ID,
            'payment_url' => 'https://checkout.paymos.io/invoice/' . $paymosInvoiceId,
            'status' => $status,
            'renewal_attempt' => 0,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoicePayload(
        string $invoiceId,
        string $externalOrderId,
        string $amount,
        string $currency,
        string $status,
        bool $isTest,
        ?string $txHash = null
    ): array {
        $data = [
            'invoice_id' => $invoiceId,
            'project_id' => $isTest ? self::SANDBOX_PROJECT_ID : self::LIVE_PROJECT_ID,
            'status' => $status,
            'is_test' => $isTest,
            'order' => [
                'external_id' => $externalOrderId,
                'amount' => $amount,
                'currency' => $currency,
            ],
        ];
        if ($txHash !== null) {
            $data['payment'] = [
                'currency' => 'USDT',
                'network' => 'trc20',
                'transfers' => [
                    ['status' => 'confirmed', 'tx_hash' => $txHash],
                ],
            ];
        }

        return $data;
    }

    private function signWebhook(string $rawBody, string $secret, int $timestamp): string
    {
        $sig = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

        return 't=' . $timestamp . ',v1=' . $sig;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function sampleCredentials(): array
    {
        return [
            'sandbox' => [
                'base_url' => 'https://api.paymos.io',
                'api_key' => self::SANDBOX_API_KEY,
                'api_secret' => self::SANDBOX_API_SECRET,
                'project_id' => self::SANDBOX_PROJECT_ID,
                'webhook_secret' => self::SANDBOX_WEBHOOK_SECRET,
                'capabilities' => ['invoice_refunds_v1'],
                'refund_contract_version' => 1,
                'refunds_enabled' => true,
            ],
            'live' => [
                'base_url' => 'https://api.paymos.io',
                'api_key' => self::LIVE_API_KEY,
                'api_secret' => self::LIVE_API_SECRET,
                'project_id' => self::LIVE_PROJECT_ID,
                'webhook_secret' => self::LIVE_WEBHOOK_SECRET,
                'capabilities' => ['invoice_refunds_v1'],
                'refund_contract_version' => 1,
                'refunds_enabled' => true,
            ],
        ];
    }
}
