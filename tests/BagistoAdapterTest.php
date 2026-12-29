<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Tests;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Paymos\Bagisto\Http\Controllers\PaymosController;
use Paymos\Bagisto\Internal\CheckoutService;
use Paymos\Bagisto\Internal\Config;
use Paymos\Bagisto\Internal\ConnectHandler;
use Paymos\Bagisto\Internal\CredentialStore;
use Paymos\Bagisto\Internal\InMemoryDbDriver;
use Paymos\Bagisto\Internal\RefundAdapter;
use Paymos\Bagisto\Internal\RefundIntentStore;
use Paymos\Bagisto\Internal\SnapshotStore;
use Paymos\Bagisto\Internal\Translation;
use Paymos\Bagisto\Payment\Paymos;
use Paymos\Bagisto\Providers\PaymosServiceProvider;
use Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry;
use Paymos\Client;
use Paymos\Http\CurlTransport;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\InvoiceReplacementBlockedException;
use Paymos\Plugin\RefundStates;
use PHPUnit\Framework\TestCase;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;

final class BagistoAdapterTest extends TestCase
{
    private const SANDBOX_API_KEY = 'pk_test_bagisto_adapter_01';
    private const SANDBOX_API_SECRET = 'sk_test_bagisto_adapter_sec_01';
    private const SANDBOX_PROJECT_ID = 'prj_sandbox_bagisto_adapter';
    private const SANDBOX_WEBHOOK_SECRET = 'whsec_sandbox_bagisto_adapter';

    private const LIVE_API_KEY = 'pk_live_bagisto_adapter_01';
    private const LIVE_API_SECRET = 'sk_live_bagisto_adapter_sec_01';
    private const LIVE_PROJECT_ID = 'prj_live_bagisto_adapter';
    private const LIVE_WEBHOOK_SECRET = 'whsec_live_bagisto_adapter';

    private const NOW = 1767000000;

    protected function setUp(): void
    {
        BagistoTestRegistry::reset();
    }

    public function testSystemConfigHasZeroManualSecretFields(): void
    {
        $system = require dirname(__DIR__) . '/src/Config/system.php';
        self::assertTrue(is_array($system));
        self::assertSame('sales.payment_methods.paymos', $system[0]['key'] ?? null);

        $fields = $system[0]['fields'] ?? [];
        $names = array_column($fields, 'name');
        self::assertSame(['title', 'description', 'active', 'mode', 'sort'], $names);

        $forbidden = ['api_key', 'api_secret', 'project_id', 'webhook_secret', 'previous_webhook_secret', 'secret', 'token'];
        foreach ($fields as $field) {
            self::assertNotContains($field['name'], $forbidden);
            self::assertNotSame('password', $field['type']);
        }

        $modeField = null;
        foreach ($fields as $field) {
            if ($field['name'] === 'mode') {
                $modeField = $field;
            }
        }
        self::assertNotNull($modeField);
        $modeValues = array_column($modeField['options'], 'value');
        self::assertSame(['sandbox', 'live'], $modeValues);
    }

    public function testServiceProviderRegistersConfigsRoutesMigrationsScheduleAndDiSeams(): void
    {
        $app = BagistoTestRegistry::$app;
        $provider = new PaymosServiceProvider($app);
        $provider->register();
        $provider->boot();

        self::assertArrayHasKey('payment_methods', BagistoTestRegistry::$mergedConfigs);
        self::assertArrayHasKey('core', BagistoTestRegistry::$mergedConfigs);
        self::assertCount(2, BagistoTestRegistry::$loadedRouteFiles);
        self::assertCount(1, BagistoTestRegistry::$loadedMigrationPaths);

        // Contract 2b DI seam: default TransportInterface resolves to CurlTransport
        self::assertTrue($app->bound(TransportInterface::class));
        self::assertInstanceOf(CurlTransport::class, $app->make(TransportInterface::class));

        // Contract 2b DI seam: pre-bound custom TransportInterface is NOT overwritten by bindIf()
        $customTransport = new MockTransport([]);
        $app2 = new \Paymos\Bagisto\Tests\Stubs\FakeLaravelApp();
        $app2->bind(TransportInterface::class, static fn (): TransportInterface => $customTransport);
        $provider2 = new PaymosServiceProvider($app2);
        $provider2->register();
        self::assertSame($customTransport, $app2->make(TransportInterface::class));

        // Contract 2b DI seam: connect_base_url config override
        self::assertSame(ConnectHandler::CONNECT_BASE_URL, PaymosServiceProvider::resolveConnectBaseUrl());
        BagistoTestRegistry::$laravelConfig['paymos.connect_base_url'] = 'https://dev-local.paymos.io/';
        self::assertSame('https://dev-local.paymos.io', PaymosServiceProvider::resolveConnectBaseUrl());

        // Scheduled 10-minute reconciliation registered
        self::assertCount(1, BagistoTestRegistry::$scheduledJobs);
        self::assertSame('everyTenMinutes', BagistoTestRegistry::$scheduledJobs[0]['frequency']);
        self::assertSame('paymos-bagisto-reconcile', BagistoTestRegistry::$scheduledJobs[0]['name']);
        self::assertTrue(BagistoTestRegistry::$scheduledJobs[0]['without_overlapping']);

        // Routes registered with exact paths & middleware
        $routesByName = [];
        foreach (BagistoTestRegistry::$routes as $r) {
            if (is_string($r['name'])) {
                $routesByName[$r['name']] = $r;
            }
        }
        self::assertSame('/paymos/redirect', $routesByName['paymos.redirect']['uri'] ?? null);
        self::assertSame('/paymos/success', $routesByName['paymos.success']['uri'] ?? null);
        self::assertSame('/paymos/cancel', $routesByName['paymos.cancel']['uri'] ?? null);
        self::assertSame('/paymos/webhook', $routesByName['paymos.webhook']['uri'] ?? null);
        self::assertSame(['POST'], $routesByName['paymos.webhook']['methods'] ?? null);
        self::assertNotEmpty($routesByName['paymos.webhook']['without_middleware'] ?? []);

        foreach (['paymos.admin.connect.start', 'paymos.admin.connect.poll', 'paymos.admin.connect.disconnect', 'paymos.admin.refunds.panel', 'paymos.admin.refunds.submit', 'paymos.admin.refunds.check'] as $adminRoute) {
            self::assertArrayHasKey($adminRoute, $routesByName);
            self::assertContains('admin', $routesByName[$adminRoute]['middleware']);
            self::assertContains('web', $routesByName[$adminRoute]['middleware']);
        }
    }

    public function testMigrationCreatesAndDropsAllFivePaymosBagistoTables(): void
    {
        $migration = require dirname(__DIR__) . '/src/Database/Migrations/2026_12_29_000001_create_paymos_tables.php';
        $migration->up();

        $expectedTables = [
            'paymos_bagisto_settings',
            'paymos_bagisto_webhook_events',
            'paymos_bagisto_invoice_snapshots',
            'paymos_bagisto_refund_intents',
            'paymos_bagisto_refund_observations',
        ];
        foreach ($expectedTables as $table) {
            self::assertArrayHasKey($table, BagistoTestRegistry::$tables, 'Missing table from migration: ' . $table);
        }

        // Key columns check
        self::assertArrayHasKey('setting_key', BagistoTestRegistry::$tables['paymos_bagisto_settings']);
        self::assertArrayHasKey('owner_token', BagistoTestRegistry::$tables['paymos_bagisto_webhook_events']);
        self::assertArrayHasKey('paid_late_noted', BagistoTestRegistry::$tables['paymos_bagisto_invoice_snapshots']);
        self::assertArrayHasKey('version', BagistoTestRegistry::$tables['paymos_bagisto_refund_intents']);
        self::assertArrayHasKey('withdrawal_id', BagistoTestRegistry::$tables['paymos_bagisto_refund_observations']);

        // Idempotent second up() does not error
        $migration->up();
        self::assertCount(5, BagistoTestRegistry::$tables);

        $migration->down();
        self::assertCount(0, BagistoTestRegistry::$tables);
        self::assertCount(5, BagistoTestRegistry::$droppedTables);
    }

    public function testPaymentAdapterAvailabilityChecksConnectionAndCart(): void
    {
        $db = new InMemoryDbDriver();
        $gateway = new Paymos($db);

        // Inactive -> false
        self::assertFalse($gateway->isAvailable());

        // Active but disconnected -> false
        BagistoTestRegistry::$config['sales.payment_methods.paymos.active'] = true;
        BagistoTestRegistry::$config['sales.payment_methods.paymos.mode'] = 'sandbox';
        self::assertFalse($gateway->isAvailable());

        // Connected + valid cart -> true
        (new CredentialStore($db, null, static fn (): int => self::NOW))->saveCredentials($this->sampleCredentials());
        BagistoTestRegistry::$cart = (object) [
            'id' => 77,
            'cart_currency_code' => 'USD',
            'grand_total' => 49.50,
        ];
        self::assertTrue($gateway->isAvailable());
        self::assertSame('https://store.example/paymos/redirect', $gateway->getRedirectUrl());

        // Zero cart -> false
        BagistoTestRegistry::$cart = (object) [
            'id' => 78,
            'cart_currency_code' => 'USD',
            'grand_total' => 0,
        ];
        self::assertFalse($gateway->isAvailable());
    }

    public function testCheckoutRedirectCrashRecoveryProductsAndReplacement(): void
    {
        $db = new InMemoryDbDriver();
        $clock = static fn (): int => self::NOW;
        (new CredentialStore($db, null, $clock))->saveCredentials($this->sampleCredentials());

        $transport = new MockTransport([
            new HttpResponse(200, (string) json_encode([
                'invoice_id' => 'inv_bagisto_checkout_1',
                'payment_url' => 'https://checkout.paymos.io/invoice/inv_bagisto_checkout_1',
                'status' => 'created',
                'expires_at' => self::NOW + 3600,
            ]), ['content-type' => 'application/json']),
        ]);

        BagistoTestRegistry::$cart = (object) [
            'id' => 55,
            'customer_id' => 9,
            'cart_currency_code' => 'USD',
            'grand_total' => 75.00,
            'items' => [
                (object) ['id' => 1, 'name' => 'VPS Plan', 'sku' => 'VPS-1', 'quantity' => 1, 'price' => 50.00],
                (object) ['id' => 2, 'name' => 'Dedicated IP', 'sku' => 'IP-1', 'quantity' => 1, 'price' => 25.00],
            ],
        ];

        $orderRepo = new OrderRepository();
        $invoiceRepo = new InvoiceRepository($orderRepo);
        $controller = new PaymosController($orderRepo, $invoiceRepo, $db, $transport, ['mode' => 'sandbox'], $clock);

        $response = $controller->redirect(new Request('GET'));
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('https://checkout.paymos.io/invoice/inv_bagisto_checkout_1', $response->getTargetUrl());
        self::assertTrue(BagistoTestRegistry::$cartDeactivated);

        // Verify products[] were sent to POST /v1/invoices
        $reqBody = json_decode((string) $transport->requests()[0]['body'], true);
        self::assertSame('75', $reqBody['amount']);
        self::assertSame('USD', $reqBody['currency']);
        self::assertCount(2, $reqBody['products']);
        self::assertSame('VPS Plan', $reqBody['products'][0]['title']);

        // Crash recovery & replacement test on CheckoutService directly
        $config = Config::fromSettings(['mode' => 'sandbox'], $this->sampleCredentials());
        $snapshots = new SnapshotStore($db, $clock);

        // Simulate interrupted STATUS_CREATING intent for order 2001
        $snapshots->save([
            'external_order_id' => 'bagisto_2001_0',
            'paymos_invoice_id' => 'pending:bagisto_2001_0',
            'platform_ref' => '2001',
            'amount' => '20.00',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'payment_url' => '',
            'status' => SnapshotStore::STATUS_CREATING,
            'renewal_attempt' => 0,
        ]);

        $replayTransport = new MockTransport([
            // Replay POST recovers existing invoice
            new HttpResponse(200, (string) json_encode([
                'invoice_id' => 'inv_recovered_2001',
                'payment_url' => 'https://checkout.paymos.io/invoice/inv_recovered_2001',
                'status' => 'created',
                'expires_at' => self::NOW + 3600,
            ]), ['content-type' => 'application/json']),
            // keepsExistingInvoice GET check
            new HttpResponse(200, (string) json_encode([
                'invoice_id' => 'inv_recovered_2001',
                'status' => 'created',
                'expires_at' => self::NOW + 3600,
            ]), ['content-type' => 'application/json']),
        ]);
        $checkout = new CheckoutService(
            $config,
            $snapshots,
            static fn (string $env, Config $cfg): Client => new Client($cfg->clientConfig($env), $replayTransport, $clock),
            $clock
        );
        $recovered = $checkout->createCheckout([
            'platform_ref' => '2001',
            'amount' => '20.00',
            'currency' => 'USD',
        ]);
        self::assertSame('inv_recovered_2001', $recovered['invoice_id']);
        self::assertTrue($recovered['reused']);

        // Replacement blocked if existing invoice was already paid!
        $blockedTransport = new MockTransport([
            new HttpResponse(409, (string) json_encode(['detail' => 'Cannot cancel paid invoice']), ['content-type' => 'application/json']),
            new HttpResponse(200, (string) json_encode([
                'invoice_id' => 'inv_recovered_2001',
                'status' => 'paid',
                'is_test' => true,
            ]), ['content-type' => 'application/json']),
        ]);
        $checkoutBlocked = new CheckoutService(
            $config,
            $snapshots,
            static fn (string $env, Config $cfg): Client => new Client($cfg->clientConfig($env), $blockedTransport, $clock),
            $clock
        );
        $blocked = false;
        try {
            $checkoutBlocked->createCheckout([
                'platform_ref' => '2001',
                'amount' => '30.00',
                'currency' => 'USD',
            ]);
        } catch (InvoiceReplacementBlockedException $e) {
            $blocked = true;
        }
        self::assertTrue($blocked);
    }

    public function testAdminEndpointsEnforceAuthAndCsrfAndConnectFlowWorks(): void
    {
        $db = new InMemoryDbDriver();
        $clock = static fn (): int => self::NOW;
        BagistoTestRegistry::$csrfToken = 'csrf_secret_token_abc';

        $transport = new MockTransport([
            new HttpResponse(200, (string) json_encode([
                'device_code' => 'dev_ctrl_1',
                'user_code' => 'CTRL-1111',
                'verification_uri_complete' => 'https://app.paymos.io/connect/cms?user_code=CTRL-1111',
                'expires_in' => 600,
                'interval' => 5,
            ]), ['content-type' => 'application/json']),
            new HttpResponse(200, (string) json_encode([
                'paymos_config' => [
                    'plugin' => 'bagisto',
                    'source_url' => 'https://store.example',
                    'environments' => $this->sampleCredentials(),
                ],
            ]), ['content-type' => 'application/json']),
        ]);

        $controller = new PaymosController(null, null, $db, $transport, ['mode' => 'sandbox'], $clock);

        // Unauthenticated -> 403
        BagistoTestRegistry::$adminAuthenticated = false;
        $r403 = $controller->connectStart(new Request('POST', ['X-CSRF-TOKEN' => 'csrf_secret_token_abc']));
        self::assertSame(403, $r403->getStatusCode());

        // Authenticated admin with missing/wrong CSRF -> 419
        BagistoTestRegistry::$adminAuthenticated = true;
        $r419 = $controller->connectStart(new Request('POST', ['X-CSRF-TOKEN' => 'wrong_token']));
        self::assertSame(419, $r419->getStatusCode());

        // Valid admin + CSRF -> start, poll, status, disconnect
        $rStart = $controller->connectStart(new Request('POST', ['X-CSRF-TOKEN' => 'csrf_secret_token_abc']));
        self::assertSame(200, $rStart->getStatusCode());
        self::assertSame('CTRL-1111', json_decode($rStart->getContent(), true)['user_code'] ?? null);

        $rPoll = $controller->connectPoll(new Request('POST', ['X-CSRF-TOKEN' => 'csrf_secret_token_abc']));
        self::assertSame(200, $rPoll->getStatusCode());
        self::assertSame('connected', json_decode($rPoll->getContent(), true)['status'] ?? null);

        $rStatus = $controller->connectStatus(new Request('GET'));
        self::assertSame(200, $rStatus->getStatusCode());
        $statusData = json_decode($rStatus->getContent(), true);
        self::assertTrue($statusData['connected'] ?? false);
        self::assertStringNotContainsString(self::SANDBOX_API_SECRET, $rStatus->getContent());

        $rDisc = $controller->connectDisconnect(new Request('POST', ['X-CSRF-TOKEN' => 'csrf_secret_token_abc']));
        self::assertSame(200, $rDisc->getStatusCode());
        self::assertSame([], $controller->getCredentialStore()->loadCredentials());
    }

    public function testReconcilerSettlesUnpaidAndRespectsThrottle(): void
    {
        $now = self::NOW;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $db = new InMemoryDbDriver();
        (new CredentialStore($db, null, $clock))->saveCredentials($this->sampleCredentials());

        $orderRepo = new OrderRepository();
        $invoiceRepo = new InvoiceRepository($orderRepo);
        $order = $orderRepo->create([
            'grand_total' => 42.00,
            'cart_currency_code' => 'USD',
            'items' => [(object) ['id' => 1, 'name' => 'Plan', 'quantity' => 1]],
        ]);

        (new SnapshotStore($db, $clock))->save([
            'external_order_id' => 'bagisto_' . $order->id . '_0',
            'paymos_invoice_id' => 'inv_rec_1',
            'platform_ref' => (string) $order->id,
            'amount' => '42.00',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'payment_url' => 'https://checkout.paymos.io/invoice/inv_rec_1',
            'status' => 'created',
            'created_at' => $now - 60,
            'updated_at' => $now - 60,
        ]);

        $transport = new MockTransport([
            new HttpResponse(200, (string) json_encode([
                'invoice_id' => 'inv_rec_1',
                'project_id' => self::SANDBOX_PROJECT_ID,
                'status' => 'paid',
                'is_test' => true,
                'order' => [
                    'external_id' => 'bagisto_' . $order->id . '_0',
                    'amount' => '42.00',
                    'currency' => 'USD',
                ],
                'payment' => [
                    'transfers' => [['status' => 'confirmed', 'tx_hash' => '0xtx_reconciled']],
                ],
            ]), ['content-type' => 'application/json']),
            // RefundDiscovery empty pages for sandbox + live
            new HttpResponse(200, (string) json_encode(['items' => [], 'next_cursor' => null]), ['content-type' => 'application/json']),
            new HttpResponse(200, (string) json_encode(['items' => [], 'next_cursor' => null]), ['content-type' => 'application/json']),
        ]);

        $controller = new PaymosController($orderRepo, $invoiceRepo, $db, $transport, ['mode' => 'sandbox'], $clock);
        $result1 = $controller->runScheduledReconciliation(false);
        self::assertSame(1, $result1['invoices']);
        self::assertSame('processing', $orderRepo->find($order->id)->status);
        self::assertCount(1, $invoiceRepo->createdInvoices);

        // Within throttle window (600s - 30s jitter) -> 0 invoices processed
        $now += 100;
        $transport2 = new MockTransport([
            new HttpResponse(200, (string) json_encode(['items' => [], 'next_cursor' => null]), ['content-type' => 'application/json']),
            new HttpResponse(200, (string) json_encode(['items' => [], 'next_cursor' => null]), ['content-type' => 'application/json']),
        ]);
        $controller->setTransport($transport2);
        $result2 = $controller->runScheduledReconciliation(false);
        self::assertSame(0, $result2['invoices']);
    }

    public function testAsyncSafeFullAndOverpaymentRefundsAndUnmanagedFieldRejection(): void
    {
        $db = new InMemoryDbDriver();
        $clock = static fn (): int => self::NOW;
        (new CredentialStore($db, null, $clock))->saveCredentials($this->sampleCredentials());

        $orderRepo = new OrderRepository();
        $invoiceRepo = new InvoiceRepository($orderRepo);
        $order = $orderRepo->create([
            'grand_total' => 80.00,
            'cart_currency_code' => 'USD',
            'items' => [(object) ['id' => 1, 'name' => 'License', 'quantity' => 1]],
        ]);
        $order->status = 'processing';
        $order->invoiced = true;

        $snapshots = new SnapshotStore($db, $clock);
        $snapshots->save([
            'external_order_id' => 'bagisto_' . $order->id . '_0',
            'paymos_invoice_id' => 'inv_ref_1',
            'platform_ref' => (string) $order->id,
            'amount' => '80.00',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'payment_url' => 'https://checkout.paymos.io/invoice/inv_ref_1',
            'transaction_id' => '0xtx_orig_80',
            'status' => 'paid_over',
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);

        $invoiceData = [
            'invoice_id' => 'inv_ref_1',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'status' => 'paid_over',
            'is_test' => true,
            'order' => ['external_id' => 'bagisto_' . $order->id . '_0', 'amount' => '80.00', 'currency' => 'USD'],
            'refund_summary' => [
                'can_refund_full' => true,
                'can_refund_overpayment' => true,
                'full_refund_amount' => '80.00',
                'overpayment_refund_amount' => '5.00',
            ],
        ];

        $sandboxProjectId = self::SANDBOX_PROJECT_ID;
        $orderExtId = 'bagisto_' . $order->id . '_0';
        $dynamicTransport = new class ($sandboxProjectId, $orderExtId) implements TransportInterface {
            public string $lastExternalOrderId = '';
            private string $phase = 'signed';
            private string $projectId;
            private string $orderExtId;

            public function __construct(string $projectId, string $orderExtId)
            {
                $this->projectId = $projectId;
                $this->orderExtId = $orderExtId;
            }

            public function setCompleted(): void
            {
                $this->phase = 'completed';
            }

            public function request($method, $url, array $headers, $body, $timeoutSeconds)
            {
                if (strtoupper((string) $method) === 'POST' && str_contains((string) $url, '/v1/refunds')) {
                    $decoded = json_decode((string) $body, true);
                    if (is_array($decoded) && isset($decoded['external_order_id'])) {
                        $this->lastExternalOrderId = (string) $decoded['external_order_id'];
                    }
                    $wdrId = ($decoded['mode'] ?? '') === 'overpayment' ? 'wdr_over_1' : 'wdr_full_1';
                    return new HttpResponse(200, (string) json_encode([
                        'withdrawal_id' => $wdrId,
                        'status' => 'created',
                    ]), ['content-type' => 'application/json']);
                }
                if (strtoupper((string) $method) === 'GET' && str_contains((string) $url, '/v1/refunds/')) {
                    $isOver = str_contains((string) $url, 'wdr_over_1');
                    return new HttpResponse(200, (string) json_encode([
                        'withdrawal_id' => $isOver ? 'wdr_over_1' : 'wdr_full_1',
                        'invoice_id' => 'inv_ref_1',
                        'project_id' => $this->projectId,
                        'mode' => $isOver ? 'overpayment' : 'full',
                        'external_order_id' => $this->lastExternalOrderId,
                        'status' => $this->phase,
                        'amount' => $isOver ? '5.00' : '80.00',
                        'currency' => 'USDT',
                        'network' => 'trc20',
                        'first_sender' => 'TSenderWallet111',
                        'is_test' => true,
                    ]), ['content-type' => 'application/json']);
                }

                return new HttpResponse(200, (string) json_encode([
                    'invoice_id' => 'inv_ref_1',
                    'project_id' => $this->projectId,
                    'status' => 'paid_over',
                    'is_test' => true,
                    'order' => ['external_id' => $this->orderExtId, 'amount' => '80.00', 'currency' => 'USD'],
                    'refund_summary' => [
                        'can_refund_full' => true,
                        'can_refund_overpayment' => true,
                        'full_refund_amount' => '80.00',
                        'overpayment_refund_amount' => '5.00',
                    ],
                ]), ['content-type' => 'application/json']);
            }
        };

        BagistoTestRegistry::$adminAuthenticated = true;
        BagistoTestRegistry::$csrfToken = 'csrf_refund_tok';

        $controller = new PaymosController($orderRepo, $invoiceRepo, $db, $dynamicTransport, ['mode' => 'sandbox'], $clock);

        // Reject unmanaged field (`destination_address`) before any API call!
        $badReq = new Request('POST', ['X-CSRF-TOKEN' => 'csrf_refund_tok'], (string) json_encode([
            'order_id' => (string) $order->id,
            'mode' => 'full',
            'request_token' => RefundIntentStore::uuid(),
            'destination_address' => 'TAttackerWallet',
        ]));
        $badResp = $controller->refundSubmit($badReq);
        self::assertSame(409, $badResp->getStatusCode());
        self::assertSame('refund_managed_input_only', json_decode($badResp->getContent(), true)['reason'] ?? null);

        // Panel shows both full and overpayment modes + RefundCopy labels
        $panelResp = $controller->refundPanel(new Request('GET'), $order->id);
        self::assertSame(200, $panelResp->getStatusCode());
        $panel = json_decode($panelResp->getContent(), true);
        self::assertContains(RefundStates::FULL, $panel['available_modes']);
        self::assertContains(RefundStates::OVERPAYMENT, $panel['available_modes']);
        self::assertArrayHasKey('refund_copy', $panel);

        // Submit overpayment refund: while processing, order remains processing and projection is pending/none
        $overResp = $controller->refundSubmit(new Request('POST', ['X-CSRF-TOKEN' => 'csrf_refund_tok'], (string) json_encode([
            'order_id' => (string) $order->id,
            'mode' => 'overpayment',
            'request_token' => $panel['tokens'][RefundStates::OVERPAYMENT],
        ])));
        self::assertSame(200, $overResp->getStatusCode());
        $overData = json_decode($overResp->getContent(), true);
        self::assertSame('processing', $overData['cash_state']);
        self::assertNotSame('applied', $overData['projection_state']);
        self::assertSame('processing', $orderRepo->find($order->id)->status);

        // Complete overpayment via signed withdrawal.completed webhook -> note-only, order stays processing (paid)
        $dynamicTransport->setCompleted();
        $whOverBody = (string) json_encode([
            'event_id' => 'evt_wdr_over_done',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => [
                'type' => 'refund',
                'withdrawal_id' => 'wdr_over_1',
                'invoice_id' => 'inv_ref_1',
                'project_id' => self::SANDBOX_PROJECT_ID,
                'mode' => 'overpayment',
                'is_test' => true,
            ],
        ]);
        $whOverSig = 't=' . self::NOW . ',v1=' . hash_hmac('sha256', self::NOW . '.' . $whOverBody, self::SANDBOX_WEBHOOK_SECRET);
        $whOverResp = $controller->webhook(new Request('POST', ['X-Webhook-Signature' => $whOverSig], $whOverBody));
        self::assertSame(200, $whOverResp->getStatusCode());
        self::assertSame('processing', $orderRepo->find($order->id)->status);
        $overIntent = $controller->getRefundIntentStore()->getIntent($overData['operation_id']);
        self::assertSame(RefundStates::COMPLETED, $overIntent->cashState());
        self::assertSame(RefundStates::PROJECTION_APPLIED, $overIntent->projectionState());

        // Now submit FULL refund while processing: MUST NOT close Bagisto order prematurely!
        $dynamicTransport2 = new class ($sandboxProjectId, $orderExtId) implements TransportInterface {
            public string $lastExternalOrderId = '';
            public string $phase = 'signed';
            private string $projectId;
            private string $orderExtId;

            public function __construct(string $projectId, string $orderExtId)
            {
                $this->projectId = $projectId;
                $this->orderExtId = $orderExtId;
            }

            public function request($method, $url, array $headers, $body, $timeoutSeconds)
            {
                if (strtoupper((string) $method) === 'POST' && str_contains((string) $url, '/v1/refunds')) {
                    $decoded = json_decode((string) $body, true);
                    $this->lastExternalOrderId = (string) ($decoded['external_order_id'] ?? '');
                    return new HttpResponse(200, (string) json_encode(['withdrawal_id' => 'wdr_full_1', 'status' => 'created']), ['content-type' => 'application/json']);
                }
                if (strtoupper((string) $method) === 'GET' && str_contains((string) $url, '/v1/refunds/')) {
                    return new HttpResponse(200, (string) json_encode([
                        'withdrawal_id' => 'wdr_full_1',
                        'invoice_id' => 'inv_ref_1',
                        'project_id' => $this->projectId,
                        'mode' => 'full',
                        'external_order_id' => $this->lastExternalOrderId,
                        'status' => $this->phase,
                        'amount' => '80.00',
                        'currency' => 'USDT',
                        'network' => 'trc20',
                        'first_sender' => 'TSenderWallet111',
                        'is_test' => true,
                    ]), ['content-type' => 'application/json']);
                }
                return new HttpResponse(200, (string) json_encode([
                    'invoice_id' => 'inv_ref_1',
                    'project_id' => $this->projectId,
                    'status' => 'paid_over',
                    'is_test' => true,
                    'order' => ['external_id' => $this->orderExtId, 'amount' => '80.00', 'currency' => 'USD'],
                    'refund_summary' => [
                        'can_refund_full' => true,
                        'can_refund_overpayment' => false,
                        'full_refund_amount' => '80.00',
                    ],
                ]), ['content-type' => 'application/json']);
            }
        };
        $controller->setTransport($dynamicTransport2);

        $fullResp = $controller->refundSubmit(new Request('POST', ['X-CSRF-TOKEN' => 'csrf_refund_tok'], (string) json_encode([
            'order_id' => (string) $order->id,
            'mode' => 'full',
            'request_token' => RefundIntentStore::uuid(),
        ])));
        self::assertSame(200, $fullResp->getStatusCode());
        $fullData = json_decode($fullResp->getContent(), true);
        self::assertSame('processing', $fullData['cash_state']);
        // Async-safe guarantee: order is STILL processing, NOT closed!
        self::assertSame('processing', $orderRepo->find($order->id)->status);

        // Once Paymos completes -> refundCheck triggers fresh GET -> Bagisto order becomes closed once!
        $dynamicTransport2->phase = 'completed';
        $checkResp = $controller->refundCheck(new Request('POST', ['X-CSRF-TOKEN' => 'csrf_refund_tok'], (string) json_encode([
            'operation_id' => $fullData['operation_id'],
        ])));
        self::assertSame(200, $checkResp->getStatusCode());
        self::assertSame('closed', $orderRepo->find($order->id)->status);
        $fullIntent = $controller->getRefundIntentStore()->getIntent($fullData['operation_id']);
        self::assertSame(RefundStates::COMPLETED, $fullIntent->cashState());
        self::assertSame(RefundStates::PROJECTION_APPLIED, $fullIntent->projectionState());
    }

    public function testExternalFullRefundEnforcesAllFourContract2bIsolationConditions(): void
    {
        $db = new InMemoryDbDriver();
        $clock = static fn (): int => self::NOW;
        $credStore = new CredentialStore($db, null, $clock);
        $credStore->saveCredentials($this->sampleCredentials());
        $snapshots = new SnapshotStore($db, $clock);
        $refundStore = new RefundIntentStore($db, $credStore, $clock);

        $snapshots->save([
            'external_order_id' => 'bagisto_500_0',
            'paymos_invoice_id' => 'inv_ext_500',
            'platform_ref' => '500',
            'amount' => '50.00',
            'currency' => 'USD',
            'environment' => 'sandbox',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'payment_url' => 'https://checkout.paymos.io/invoice/inv_ext_500',
            'transaction_id' => '0xtx_500',
            'status' => 'paid',
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);

        $refundWire = [
            'withdrawal_id' => 'wdr_ext_500',
            'invoice_id' => 'inv_ext_500',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'mode' => 'full',
            'external_order_id' => 'dash_ext_500',
            'status' => 'completed',
            'amount' => '50.00',
            'currency' => 'USDT',
            'network' => 'trc20',
            'first_sender' => 'TSenderExt500',
            'is_test' => true,
        ];
        $invoiceWire = [
            'invoice_id' => 'inv_ext_500',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'bagisto_500_0', 'amount' => '50.00', 'currency' => 'USD'],
        ];
        $signal = [
            'withdrawal_id' => 'wdr_ext_500',
            'invoice_id' => 'inv_ext_500',
            'project_id' => self::SANDBOX_PROJECT_ID,
            'mode' => 'full',
            'external_order_id' => 'dash_ext_500',
            'is_test' => true,
        ];

        $refundLocallyCalls = 0;
        $makeAdapter = function (string $activeMode, ?string $txIdOverride = '0xtx_500') use ($db, $credStore, $snapshots, $refundStore, $refundWire, $invoiceWire, $clock, &$refundLocallyCalls): RefundAdapter {
            $config = Config::fromSettings(['mode' => $activeMode], $this->sampleCredentials());
            $transport = new MockTransport([
                new HttpResponse(200, (string) json_encode($refundWire), ['content-type' => 'application/json']),
                new HttpResponse(200, (string) json_encode($invoiceWire), ['content-type' => 'application/json']),
            ]);
            return new RefundAdapter(
                $config,
                $credStore,
                $snapshots,
                $refundStore,
                static fn (string $env, Config $cfg): Client => new Client($cfg->clientConfig($env), $transport, $clock),
                static function (string $cmd, array $input) use ($snapshots, $txIdOverride, &$refundLocallyCalls): array {
                    if ($cmd === 'snapshot') {
                        $snap = $snapshots->findByPaymosInvoiceId((string) ($input['paymos_invoice_id'] ?? 'inv_ext_500'));
                        return [
                            'order' => ['id' => '500', 'status' => 'processing', 'amount' => '50.00', 'currency' => 'USD'],
                            'mapping' => $snap,
                            'transaction' => ['order_id' => '500', 'transaction_id' => $txIdOverride, 'amount' => '50.00', 'currency' => 'USD'],
                            'transaction_refunded' => false,
                        ];
                    }
                    if ($cmd === 'refundLocally') {
                        $refundLocallyCalls++;
                    }
                    return ['ok' => true];
                },
                static function (): void {
                },
                $clock
            );
        };

        // Condition 1 fail: active mode is LIVE, refund is SANDBOX -> blocked!
        $makeAdapter('live')->observeExternal($signal, 'sandbox');
        self::assertSame(0, $refundLocallyCalls);

        // Condition 4 fail: native transaction_id mismatch -> blocked!
        $makeAdapter('sandbox', '0xtx_WRONG')->observeExternal($signal, 'sandbox');
        self::assertSame(0, $refundLocallyCalls);

        // Condition 3 fail: opposite-env paid snapshot exists for order 500 -> blocked!
        $snapshots->save([
            'external_order_id' => 'bagisto_500_live_conflict',
            'paymos_invoice_id' => 'inv_live_500',
            'platform_ref' => '500',
            'amount' => '50.00',
            'currency' => 'USD',
            'environment' => 'live',
            'project_id' => self::LIVE_PROJECT_ID,
            'payment_url' => 'https://checkout.paymos.io/invoice/inv_live_500',
            'transaction_id' => '0xtx_live_500',
            'status' => 'paid',
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
        $makeAdapter('sandbox', '0xtx_500')->observeExternal($signal, 'sandbox');
        self::assertSame(0, $refundLocallyCalls);

        // Remove opposite-env conflict -> all 4 conditions pass -> projects locally once!
        $db->deleteWhere(SnapshotStore::TABLE, ['external_order_id' => 'bagisto_500_live_conflict']);
        $makeAdapter('sandbox', '0xtx_500')->observeExternal($signal, 'sandbox');
        self::assertSame(1, $refundLocallyCalls);

        // Hardening regression (R6): webhook payload > 1 MiB -> HTTP 413, missing CSRF token -> fail-closed HTTP 403
        $hOrderRepo = new OrderRepository();
        $hInvoiceRepo = new InvoiceRepository($hOrderRepo);
        $hController = new PaymosController($hOrderRepo, $hInvoiceRepo, $db, new MockTransport([]), ['mode' => 'sandbox'], $clock);
        $oversized = str_repeat('a', 1048577);
        $resp413 = $hController->webhook(new Request('POST', ['X-Webhook-Signature' => 't=1,v1=deadbeef'], $oversized));
        self::assertSame(413, $resp413->getStatusCode());

        $prevCsrf = BagistoTestRegistry::$csrfToken;
        $prevAdmin = BagistoTestRegistry::$adminAuthenticated;
        $prevSession = $_SESSION ?? null;
        try {
            BagistoTestRegistry::$adminAuthenticated = true;
            BagistoTestRegistry::$csrfToken = '';
            $_SESSION = [];
            $resp419 = $hController->connectStart(new Request('POST', [], (string) json_encode(['source_url' => 'https://store.example'])));
            self::assertSame(419, $resp419->getStatusCode(), 'Missing CSRF token must fail closed with 419 (R6)');
        } finally {
            BagistoTestRegistry::$csrfToken = $prevCsrf;
            BagistoTestRegistry::$adminAuthenticated = $prevAdmin;
            if ($prevSession === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $prevSession;
            }
        }
    }

    public function testAllSixLocalesAndLocalizedReadmesConform(): void
    {
        $root = dirname(__DIR__);
        $expectedLocales = ['en', 'ru', 'de', 'es', 'tr', 'zh-Hans'];
        self::assertSame($expectedLocales, Translation::supportedLocales());

        $enCatalog = Translation::catalog('en');
        self::assertGreaterThan(30, count($enCatalog));

        foreach ($expectedLocales as $locale) {
            $catalog = Translation::catalog($locale);
            self::assertSame(array_keys($enCatalog), array_keys($catalog), 'Key mismatch in locale ' . $locale);
            if ($locale !== 'en') {
                $differentCount = 0;
                foreach ($enCatalog as $k => $v) {
                    if ($catalog[$k] !== $v) {
                        $differentCount++;
                    }
                }
                self::assertGreaterThan(30, $differentCount, 'Locale ' . $locale . ' appears untranslated');
            }
        }

        // Alias resolution + zh-Hant fallback to en
        self::assertSame('zh-Hans', Translation::resolveLocale('zh-CN'));
        self::assertSame('en', Translation::resolveLocale('zh-Hant'));
        self::assertSame('en', Translation::resolveLocale('zh-TW'));
        self::assertSame('ru', Translation::resolveLocale('ru_RU'));
        self::assertSame('de', Translation::resolveLocale('de-AT'));
        self::assertSame('es', Translation::resolveLocale('es-MX'));
        self::assertSame('tr', Translation::resolveLocale('tr_TR'));

        // 6 READMEs with > 500 bytes and bidirectional links
        $enReadme = (string) file_get_contents($root . '/README.md');
        self::assertGreaterThan(500, strlen($enReadme));
        foreach (['README.ru.md', 'README.tr.md', 'README.zh-CN.md', 'README.de.md', 'README.es.md'] as $file) {
            $path = $root . '/' . $file;
            self::assertTrue(is_file($path), 'Missing localized README: ' . $file);
            $content = (string) file_get_contents($path);
            self::assertGreaterThan(500, strlen($content), $file . ' is shorter than 500 bytes');
            self::assertNotSame(trim($enReadme), trim($content), $file . ' is an untranslated copy');
            self::assertStringContainsString('(' . $file . ')', $enReadme, 'README.md missing link to ' . $file);
            self::assertStringContainsString('(README.md)', $content, $file . ' missing back-link to README.md');
        }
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
