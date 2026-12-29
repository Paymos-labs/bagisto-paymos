<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Tests;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Paymos\Bagisto\Client\Constants;
use Paymos\Bagisto\Client\PaymosClient;
use Paymos\Bagisto\Http\Controllers\PaymosController;
use Paymos\Bagisto\Payment\Paymos;
use Paymos\Bagisto\Providers\PaymosServiceProvider;
use Paymos\Bagisto\Tests\Stubs\BagistoTestRegistry;
use Paymos\Bagisto\Webhook\FileStateStore;
use Paymos\Bagisto\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;

/**
 * End-to-end Bagisto 2.x adapter, configuration, provider, migration,
 * checkout redirect, reverse-verified webhook, paid_late, and refund tests.
 */
final class BagistoAdapterTest extends TestCase
{
    private const NOW = 1700000000;
    private const WEBHOOK_SECRET = 'whsec_bagisto_adapter_test_secret';

    private string $tempDir = '';

    protected function setUp(): void
    {
        BagistoTestRegistry::reset();
        $this->tempDir = rtrim(sys_get_temp_dir(), '/\\') . '/paymos-bagisto-adapter-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
        BagistoTestRegistry::$storagePath = $this->tempDir;
    }

    protected function tearDown(): void
    {
        BagistoTestRegistry::reset();
        $this->removeDir($this->tempDir);
    }

    public function testConfigFilesServiceProviderRoutesAndMigration(): void
    {
        $root = dirname(__DIR__);

        // 1. paymentmethods.php
        $paymentMethods = require $root . '/src/Config/paymentmethods.php';
        self::assertArrayHasKey('paymos', $paymentMethods);
        self::assertSame('paymos', $paymentMethods['paymos']['code']);
        self::assertSame(Paymos::class, $paymentMethods['paymos']['class']);
        self::assertFalse($paymentMethods['paymos']['active']);

        // 2. system.php write-only secrets schema
        $system = require $root . '/src/Config/system.php';
        self::assertSame('sales.payment_methods.paymos', $system[0]['key']);
        $fieldsByName = [];
        foreach ($system[0]['fields'] as $field) {
            $fieldsByName[$field['name']] = $field;
        }
        foreach (['api_secret', 'webhook_secret', 'previous_webhook_secret'] as $secretField) {
            self::assertArrayHasKey($secretField, $fieldsByName);
            self::assertSame('password', $fieldsByName[$secretField]['type']);
            self::assertTrue($fieldsByName[$secretField]['write_only']);
        }

        // 3. PaymosServiceProvider registers configs, routes, and migrations
        $provider = new PaymosServiceProvider();
        $provider->register();
        $provider->boot();

        self::assertArrayHasKey('payment_methods', BagistoTestRegistry::$mergedConfigs);
        self::assertArrayHasKey('core', BagistoTestRegistry::$mergedConfigs);
        self::assertCount(1, BagistoTestRegistry::$loadedRouteFiles);
        self::assertCount(1, BagistoTestRegistry::$loadedMigrationPaths);

        $routeNames = [];
        $webhookRoute = null;
        foreach (BagistoTestRegistry::$routes as $r) {
            if ($r['name'] !== null) {
                $routeNames[] = $r['name'];
            }
            if ($r['name'] === 'paymos.webhook') {
                $webhookRoute = $r;
            }
        }
        self::assertContains('paymos.redirect', $routeNames);
        self::assertContains('paymos.cancel', $routeNames);
        self::assertContains('paymos.return', $routeNames);
        self::assertContains('paymos.webhook', $routeNames);
        self::assertContains('paymos.admin.refund', $routeNames);
        self::assertNotNull($webhookRoute);
        self::assertContains('App\\Http\\Middleware\\VerifyCsrfToken', $webhookRoute['without_middleware']);
        self::assertContains('Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken', $webhookRoute['without_middleware']);
        self::assertContains('Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken', $webhookRoute['without_middleware']);

        // 4. Migration creates paymos_bagisto_invoices and paymos_bagisto_webhook_events
        $migration = require $root . '/src/Database/Migrations/2026_12_29_000001_create_paymos_tables.php';
        $migration->up();
        self::assertArrayHasKey('paymos_bagisto_invoices', BagistoTestRegistry::$tables);
        self::assertArrayHasKey('paymos_bagisto_webhook_events', BagistoTestRegistry::$tables);
        self::assertTrue(BagistoTestRegistry::$tables['paymos_bagisto_invoices']['external_order_id']['unique']);
        self::assertTrue(BagistoTestRegistry::$tables['paymos_bagisto_invoices']['invoice_id']['unique']);
        self::assertTrue(BagistoTestRegistry::$tables['paymos_bagisto_webhook_events']['event_id']['unique']);

        $migration->down();
        self::assertContains('paymos_bagisto_webhook_events', BagistoTestRegistry::$droppedTables);
        self::assertContains('paymos_bagisto_invoices', BagistoTestRegistry::$droppedTables);
    }

    public function testPaymentMethodAvailabilityRedirectUrlAndImage(): void
    {
        $method = new Paymos();
        self::assertSame('https://store.example/paymos/redirect', $method->getRedirectUrl());
        self::assertStringContainsString('data:image/svg+xml;base64,', $method->getImage());
        self::assertFalse($method->isAvailable());

        BagistoTestRegistry::$config = [
            'sales.payment_methods.paymos.active'      => true,
            'sales.payment_methods.paymos.environment' => 'sandbox',
            'sales.payment_methods.paymos.project_id'  => 'prj_shop_1',
            'sales.payment_methods.paymos.api_key'     => 'pk_test_shop_1',
            'sales.payment_methods.paymos.api_secret'  => 'sk_test_shop_1',
        ];
        BagistoTestRegistry::$cart = (object) [
            'id'                 => 42,
            'cart_currency_code' => 'USD',
            'grand_total'        => 99.50,
        ];
        self::assertTrue($method->isAvailable());

        // Unsupported currency disables Paymos fail-closed
        BagistoTestRegistry::$cart->cart_currency_code = 'XYZ';
        self::assertFalse($method->isAvailable());

        // Environment mismatch (live config with test key) disables Paymos fail-closed
        BagistoTestRegistry::$cart->cart_currency_code = 'USD';
        BagistoTestRegistry::$config['sales.payment_methods.paymos.environment'] = 'live';
        self::assertFalse($method->isAvailable());
    }

    public function testEndToEndCheckoutReverseVerifiedWebhookPaidLateAndRefunds(): void
    {
        $orderRepo = new OrderRepository();
        $invoiceRepo = new InvoiceRepository($orderRepo);
        $store = new FileStateStore($this->tempDir . '/bagisto-state.json');

        $apiCalls = [];
        $client = new PaymosClient(
            'pk_test_bagisto_1',
            'sk_test_bagisto_1',
            'prj_bagisto_1',
            Constants::API_BASE_URL,
            15,
            static function (string $method, string $url, array $headers, string $body) use (&$apiCalls): array {
                $apiCalls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

                if ($method === 'POST' && str_ends_with($url, '/v1/invoices')) {
                    $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);

                    return [
                        'status' => 201,
                        'body'   => json_encode([
                            'invoice_id'  => 'inv_bagisto_1001',
                            'project_id'  => 'prj_bagisto_1',
                            'status'      => 'awaiting_client',
                            'is_test'     => true,
                            'payment_url' => 'https://checkout.paymos.io/invoice/inv_bagisto_1001?returnUrl=https%3A%2F%2Fstore.example%2Fpaymos%2Freturn',
                            'order'       => [
                                'external_id' => $decoded['external_order_id'],
                                'amount'      => $decoded['amount'],
                                'currency'    => $decoded['currency'],
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ];
                }

                if ($method === 'GET' && str_ends_with($url, '/v1/invoices/inv_bagisto_1001')) {
                    return [
                        'status' => 200,
                        'body'   => json_encode([
                            'invoice_id' => 'inv_bagisto_1001',
                            'project_id' => 'prj_bagisto_1',
                            'status'     => 'paid',
                            'is_test'    => true,
                            'order'      => [
                                'external_id' => 'BAG-1001',
                                'amount'      => '49.00',
                                'currency'    => 'USD',
                            ],
                        ], JSON_THROW_ON_ERROR),
                    ];
                }

                if ($method === 'POST' && str_ends_with($url, '/v1/refunds')) {
                    $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);

                    return [
                        'status' => 201,
                        'body'   => json_encode([
                            'withdrawal_id'     => 'wdr_ref_' . $decoded['mode'],
                            'invoice_id'        => $decoded['invoice_id'],
                            'mode'              => $decoded['mode'],
                            'external_order_id' => $decoded['external_order_id'],
                            'status'            => 'created',
                            'type'              => 'refund',
                        ], JSON_THROW_ON_ERROR),
                    ];
                }

                return ['status' => 404, 'body' => '{"detail":"not found"}'];
            },
            static fn(): int => self::NOW
        );

        BagistoTestRegistry::$cart = (object) [
            'id'                 => 77,
            'cart_currency_code' => 'USD',
            'grand_total'        => 49.00,
            'items'              => [
                (object) ['id' => 1, 'name' => 'Bagisto Pro License', 'sku' => 'BAG-PRO', 'quantity' => 2, 'price' => 24.50],
            ],
        ];

        $controller = new PaymosController(
            $orderRepo,
            $invoiceRepo,
            $store,
            $client,
            [
                'environment'               => 'sandbox',
                'project_id'                => 'prj_bagisto_1',
                'api_key'                   => 'pk_test_bagisto_1',
                'api_secret'                => 'sk_test_bagisto_1',
                'webhook_secret'            => self::WEBHOOK_SECRET,
                'webhook_tolerance_seconds' => 300,
            ],
            static fn(): int => self::NOW
        );

        // 1. Checkout redirect creates signed POST /v1/invoices, persists cancel_token,
        // and returns 302 to validated payment_url containing ?returnUrl=... and &cancelUrl=...cancel_token=...
        $redirectResp = $controller->redirect(new Request('GET'));
        self::assertInstanceOf(RedirectResponse::class, $redirectResp);
        self::assertSame(302, $redirectResp->getStatusCode());
        $savedAttempt = $store->findOrderAttempt('BAG-1001');
        self::assertNotNull($savedAttempt);
        self::assertTrue(is_string($savedAttempt['cancel_token'] ?? null));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $savedAttempt['cancel_token']);
        self::assertStringContainsString('order_id=BAG-1001', (string) ($savedAttempt['cancel_url'] ?? ''));
        self::assertStringContainsString('cancel_token=' . $savedAttempt['cancel_token'], (string) ($savedAttempt['cancel_url'] ?? ''));
        self::assertStringContainsString(
            'https://checkout.paymos.io/invoice/inv_bagisto_1001?returnUrl=https%3A%2F%2Fstore.example%2Fpaymos%2Freturn',
            $redirectResp->getTargetUrl()
        );
        self::assertStringContainsString(
            'cancelUrl=' . rawurlencode((string) $savedAttempt['cancel_url']),
            $redirectResp->getTargetUrl()
        );
        self::assertTrue(BagistoTestRegistry::$cartDeactivated);
        self::assertCount(1, $apiCalls);
        self::assertSame('POST', $apiCalls[0]['method']);
        self::assertArrayHasKey('Authorization', $apiCalls[0]['headers']);
        $postBody = json_decode($apiCalls[0]['body'], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('BAG-1001', $postBody['external_order_id']);
        self::assertSame('49.00', $postBody['amount']);
        self::assertSame('USD', $postBody['currency']);
        self::assertCount(1, $postBody['products']);

        // 2. Signed invoice.paid webhook performs GET reverse-verification and invoices Bagisto order ONCE
        $paidBody = json_encode([
            'event_id'    => 'evt_bag_paid_1',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_bagisto_1001',
                'project_id' => 'prj_bagisto_1',
                'status'     => 'paid',
                'is_test'    => true,
                'order'      => ['external_id' => 'BAG-1001', 'amount' => '49.00', 'currency' => 'USD'],
            ],
        ], JSON_THROW_ON_ERROR);
        $paidSig = WebhookVerifier::buildSignatureHeader(self::WEBHOOK_SECRET, self::NOW, $paidBody);
        $paidReq = new Request('POST', ['Content-Type' => 'application/json; charset=utf-8', 'X-Webhook-Signature' => $paidSig], $paidBody);

        $paidResp = $controller->webhook($paidReq);
        self::assertSame(200, $paidResp->getStatusCode());
        self::assertCount(2, $apiCalls); // POST /v1/invoices + GET /v1/invoices/inv_bagisto_1001
        self::assertSame('GET', $apiCalls[1]['method']);
        self::assertCount(1, $invoiceRepo->createdInvoices);
        $order = $orderRepo->find('BAG-1001');
        self::assertNotNull($order);
        self::assertSame('processing', $order->status);

        // 3. Duplicate event_id is idempotent (no second GET and no second Bagisto invoice)
        $dupResp = $controller->webhook($paidReq);
        self::assertSame(200, $dupResp->getStatusCode());
        self::assertCount(2, $apiCalls);
        self::assertCount(1, $invoiceRepo->createdInvoices);

        // 4. Terminal status is monotonic: subsequent invoice.expired MUST NOT regress 'paid'
        $expiredBody = json_encode([
            'event_id'    => 'evt_bag_exp_after_paid',
            'event_type'  => 'invoice.expired',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_bagisto_1001',
                'project_id' => 'prj_bagisto_1',
                'status'     => 'expired',
                'is_test'    => true,
                'order'      => ['external_id' => 'BAG-1001', 'amount' => '49.00', 'currency' => 'USD'],
            ],
        ], JSON_THROW_ON_ERROR);
        $expReq = new Request(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::WEBHOOK_SECRET, self::NOW, $expiredBody)],
            $expiredBody
        );
        $expResp = $controller->webhook($expReq);
        self::assertSame(200, $expResp->getStatusCode());
        self::assertSame('processing', $order->status);

        // 5. invoice.paid_late: note-only, ZERO GET reverse-verification calls, order not reopened
        $callsBeforeLate = count($apiCalls);
        $lateBody = json_encode([
            'event_id'    => 'evt_bag_paid_late_1',
            'event_type'  => 'invoice.paid_late',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_bagisto_1001',
                'project_id' => 'prj_bagisto_1',
                'is_test'    => true,
                'order'      => ['external_id' => 'BAG-1001', 'amount' => '49.00', 'currency' => 'USD'],
            ],
        ], JSON_THROW_ON_ERROR);
        $lateReq = new Request(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::WEBHOOK_SECRET, self::NOW, $lateBody)],
            $lateBody
        );
        $lateResp = $controller->webhook($lateReq);
        self::assertSame(200, $lateResp->getStatusCode());
        self::assertCount($callsBeforeLate, $apiCalls, 'invoice.paid_late MUST NOT call GET /v1/invoices/{id}.');
        self::assertCount(1, $invoiceRepo->createdInvoices);
        $comments = $orderRepo->comments[$order->id] ?? [];
        self::assertNotEmpty($comments);
        self::assertStringContainsString('Late payment notification', end($comments));

        // 6. Full and overpayment refunds via POST /v1/refunds without forbidden fields
        $fullRefundResp = $controller->refund('BAG-1001', 'full');
        self::assertSame(200, $fullRefundResp->getStatusCode());
        $fullRefundData = json_decode($fullRefundResp->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('full', $fullRefundData['mode']);
        self::assertSame('wdr_ref_full', $fullRefundData['withdrawal_id']);

        $overRefundResp = $controller->refund('BAG-1001', 'overpayment');
        self::assertSame(200, $overRefundResp->getStatusCode());
        $overRefundData = json_decode($overRefundResp->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('overpayment', $overRefundData['mode']);

        // R-9 regression: HTTP route invocation reads mode & external_order_id from Laravel Request input & JSON body
        $httpFormRefundReq = new Request(
            'POST',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            '',
            [],
            ['mode' => 'overpayment', 'external_order_id' => 'bagisto-http-over-1']
        );
        $httpFormRefundResp = $controller->refund('BAG-1001', null, null, $httpFormRefundReq);
        self::assertSame(200, $httpFormRefundResp->getStatusCode());
        $httpFormRefundData = json_decode($httpFormRefundResp->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('overpayment', $httpFormRefundData['mode']);
        self::assertSame('bagisto-http-over-1', $httpFormRefundData['external_order_id']);

        // Also via global Laravel request() helper when route calls refund($orderId) with JSON body
        BagistoTestRegistry::$currentRequest = new Request(
            'POST',
            ['Content-Type' => 'application/json'],
            json_encode(['mode' => 'overpayment', 'external_order_id' => 'bagisto-json-over-2'], JSON_THROW_ON_ERROR)
        );
        $httpJsonRefundResp = $controller->refund('BAG-1001');
        BagistoTestRegistry::$currentRequest = null;
        self::assertSame(200, $httpJsonRefundResp->getStatusCode());
        $httpJsonRefundData = json_decode($httpJsonRefundResp->getContent(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('overpayment', $httpJsonRefundData['mode']);
        self::assertSame('bagisto-json-over-2', $httpJsonRefundData['external_order_id']);

        $badRefundResp = $controller->refund('BAG-1001', 'partial');
        self::assertSame(400, $badRefundResp->getStatusCode());

        // 7. Signed withdrawal.completed (type = refund) adds refund note via canonical wire paths
        $refundWebhookBody = json_encode([
            'event_id'    => 'evt_bag_refund_done_1',
            'event_type'  => 'withdrawal.completed',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'withdrawal_id'     => 'wdr_ref_full',
                'invoice_id'        => 'inv_bagisto_1001',
                'external_order_id' => 'bagisto-refund-BAG-1001-full',
                'type'              => 'refund',
                'status'            => 'completed',
                'amount'            => '49.00',
                'currency'          => 'USDT',
                'is_test'           => true,
            ],
        ], JSON_THROW_ON_ERROR);
        $refundWebhookReq = new Request(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::WEBHOOK_SECRET, self::NOW, $refundWebhookBody)],
            $refundWebhookBody
        );
        $refundWebhookResp = $controller->webhook($refundWebhookReq);
        self::assertSame(200, $refundWebhookResp->getStatusCode());
        $allComments = $orderRepo->comments[$order->id] ?? [];
        self::assertStringContainsString('Paymos refund wdr_ref_full (completed): 49.00 USDT', end($allComments));

        // 8. Browser return redirect never mutates order status
        $returnResp = $controller->handleReturn(new Request('GET', [], '', ['status' => 'paid']));
        self::assertInstanceOf(RedirectResponse::class, $returnResp);
        self::assertSame(302, $returnResp->getStatusCode());
    }

    public function testControllerCancelRespectsCancellableStatusAndLiveBlocksSandboxWebhook(): void
    {
        $orderRepo = new OrderRepository();
        $invoiceRepo = new InvoiceRepository($orderRepo);
        $store = new FileStateStore($this->tempDir . '/cancel-state.json');

        $cancelToken = bin2hex(random_bytes(32));
        $openOrder = $orderRepo->create(['increment_id' => 'BAG-OPEN-1', 'cart_currency_code' => 'USD', 'grand_total' => 20.00]);
        $store->saveOrderAttempt('BAG-OPEN-1', [
            'order_id'          => $openOrder->id,
            'external_order_id' => 'BAG-OPEN-1',
            'invoice_id'        => 'inv_open_1',
            'is_test'           => false,
            'project_id'        => 'prj_live_shop',
            'amount'            => '20.00',
            'currency'          => 'USD',
            'status'            => 'awaiting_client',
            'cancel_token'      => $cancelToken,
            'customer_id'       => '42',
            'manual_review'     => false,
            'notes'             => [],
        ]);

        $cancelledPaths = [];
        $liveClient = new PaymosClient(
            'pk_live_shop_1',
            'sk_live_shop_1',
            'prj_live_shop',
            Constants::API_BASE_URL,
            15,
            static function (string $method, string $url) use (&$cancelledPaths): array {
                $cancelledPaths[] = $method . ' ' . $url;

                return ['status' => 200, 'body' => '{"invoice_id":"inv_open_1","status":"cancelled"}'];
            },
            static fn(): int => self::NOW
        );

        $controller = new PaymosController(
            $orderRepo,
            $invoiceRepo,
            $store,
            $liveClient,
            [
                'environment'    => 'live',
                'project_id'     => 'prj_live_shop',
                'api_key'        => 'pk_live_shop_1',
                'api_secret'     => 'sk_live_shop_1',
                'webhook_secret' => self::WEBHOOK_SECRET,
            ],
            static fn(): int => self::NOW
        );

        // Live controller blocks signed sandbox webhook -> 200 + manual_review + 0 Bagisto invoices created
        $sandboxHookBody = json_encode([
            'event_id'    => 'evt_sbx_against_live_bagisto',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_open_1',
                'project_id' => 'prj_live_shop',
                'is_test'    => true,
                'order'      => ['external_id' => 'BAG-OPEN-1', 'amount' => '20.00', 'currency' => 'USD'],
            ],
        ], JSON_THROW_ON_ERROR);
        $sbxReq = new Request(
            'POST',
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::WEBHOOK_SECRET, self::NOW, $sandboxHookBody)],
            $sandboxHookBody
        );
        $sbxResp = $controller->webhook($sbxReq);
        self::assertSame(200, $sbxResp->getStatusCode());
        self::assertCount(0, $invoiceRepo->createdInvoices);
        self::assertSame('pending', $openOrder->status);

        // Webhook with GET returns 405 Method Not Allowed with Allow: POST and sets explicit http_response_code
        $getResp = $controller->webhook(new Request('GET'));
        self::assertSame(405, $getResp->getStatusCode());
        self::assertSame('POST', $getResp->headers->get('Allow'));
        self::assertSame(405, http_response_code());

        // R-2 regression (a): Unauthenticated GET /paymos/cancel?order_id=... without token MUST NOT cancel
        $unauthResp = $controller->cancel(new Request('GET', [], '', ['order_id' => 'BAG-OPEN-1']));
        self::assertSame(403, $unauthResp->getStatusCode());
        self::assertCount(0, $cancelledPaths);
        self::assertSame('pending', $openOrder->status);

        // Wrong cancel_token MUST NOT cancel
        $wrongTokenResp = $controller->cancel(new Request('GET', [], '', [
            'order_id'     => 'BAG-OPEN-1',
            'cancel_token' => str_repeat('0', 64),
        ]));
        self::assertSame(403, $wrongTokenResp->getStatusCode());
        self::assertCount(0, $cancelledPaths);
        self::assertSame('pending', $openOrder->status);

        // Different authenticated customer MUST NOT cancel even with matching cancel_token
        $wrongOwnerResp = $controller->cancel(new Request(
            'GET',
            [],
            '',
            ['order_id' => 'BAG-OPEN-1', 'cancel_token' => $cancelToken],
            [],
            (object) ['id' => 99]
        ));
        self::assertSame(403, $wrongOwnerResp->getStatusCode());
        self::assertCount(0, $cancelledPaths);
        self::assertSame('pending', $openOrder->status);

        // R-2 regression (b): Valid cancel_token (and matching customer) cancels awaiting_client properly
        $cancelResp = $controller->cancel(new Request(
            'GET',
            [],
            '',
            ['order_id' => 'BAG-OPEN-1', 'cancel_token' => $cancelToken],
            [],
            (object) ['id' => 42]
        ));
        self::assertInstanceOf(RedirectResponse::class, $cancelResp);
        self::assertSame(302, $cancelResp->getStatusCode());
        self::assertCount(1, $cancelledPaths);
        self::assertStringContainsString('/v1/invoices/inv_open_1/cancel', $cancelledPaths[0]);
        self::assertSame('canceled', $openOrder->status);

        // Replaying the consumed cancel_token after cancellation is rejected with 403 and does NOT call API again
        $replayCancelResp = $controller->cancel(new Request('GET', [], '', [
            'order_id'     => 'BAG-OPEN-1',
            'cancel_token' => $cancelToken,
        ]));
        self::assertSame(403, $replayCancelResp->getStatusCode());
        self::assertCount(1, $cancelledPaths);
    }

    public function testRedirectRejectsMismatchedInvoiceEnvironmentBeforePersistingOrRedirecting(): void
    {
        $orderRepo = new OrderRepository();
        $invoiceRepo = new InvoiceRepository($orderRepo);
        $store = new FileStateStore($this->tempDir . '/env-mismatch-redirect.json');

        // Sandbox client (pk_test_*) receives an invoice claiming is_test=false (live)
        $mismatchedClient = new PaymosClient(
            'pk_test_envcheck',
            'sk_test_envcheck',
            'prj_envcheck',
            Constants::API_BASE_URL,
            15,
            static fn(): array => [
                'status' => 201,
                'body'   => json_encode([
                    'invoice_id'  => 'inv_env_bad_1',
                    'project_id'  => 'prj_envcheck',
                    'status'      => 'awaiting_client',
                    'is_test'     => false,
                    'payment_url' => 'https://checkout.paymos.io/invoice/inv_env_bad_1',
                ], JSON_THROW_ON_ERROR),
            ],
            static fn(): int => self::NOW
        );

        BagistoTestRegistry::$cart = (object) [
            'id'                 => 88,
            'cart_currency_code' => 'USD',
            'grand_total'        => 35.00,
        ];

        $controller = new PaymosController($orderRepo, $invoiceRepo, $store, $mismatchedClient, [], static fn(): int => self::NOW);
        $resp = $controller->redirect(new Request('GET'));

        self::assertSame(502, $resp->getStatusCode());
        self::assertStringContainsString('environment_mismatch', $resp->getContent());
        self::assertFalse(BagistoTestRegistry::$cartDeactivated);
        self::assertNull($store->findOrderAttemptByInvoiceId('inv_env_bad_1'));
    }

    public function testComposerJsonConformsToPackagistAndReleaseContract(): void
    {
        $raw = file_get_contents(dirname(__DIR__) . '/composer.json');
        self::assertTrue(is_string($raw));
        /** @var array<string, mixed> $composer */
        $composer = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);

        self::assertSame('paymos/bagisto-paymos', $composer['name']);
        self::assertArrayNotHasKey('version', $composer);
        self::assertSame('https://paymos.io', $composer['homepage']);
        self::assertSame(['Paymos\\Bagisto\\Providers\\PaymosServiceProvider'], $composer['extra']['laravel']['providers']);

        self::assertSame(
            [
                'php'          => '>=8.1',
                'ext-curl'     => '*',
                'ext-hash'     => '*',
                'ext-json'     => '*',
                'ext-mbstring' => '*',
            ],
            $composer['require']
        );
        self::assertArrayHasKey('bagisto/bagisto', $composer['suggest']);
        self::assertArrayHasKey('laravel/framework', $composer['suggest']);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $dir . '/' . $entry;
                if (is_dir($full)) {
                    $this->removeDir($full);
                } else {
                    @unlink($full);
                }
            }
        }
        @rmdir($dir);
    }
}
