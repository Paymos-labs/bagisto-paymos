<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Tests;

use InvalidArgumentException;
use Paymos\Bagisto\Client\Constants;
use Paymos\Bagisto\Client\PaymosClient;
use Paymos\Bagisto\Client\Redactor;
use Paymos\Bagisto\Client\Signer;
use Paymos\Bagisto\Webhook\ProblemDetails;
use Paymos\Bagisto\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;

/**
 * Conformance Vector & Canonical Catalog tests pinning all 20/20 vectors from contract.json.
 */
final class ConformanceVectorsTest extends TestCase
{
    private const EXPECTED_CONTRACT_LF_SHA256 = 'd1f162106fe7583f1843b197f37bc652bc36513d619b1eafef6dc38f5a7bf975';

    /** @var array<string, mixed> */
    private static array $contract = [];

    /**
     * @return array<string, mixed>
     */
    private static function contract(): array
    {
        if (self::$contract === []) {
            $raw = file_get_contents(__DIR__ . '/fixtures/contract.json');
            self::assertTrue(is_string($raw), 'Expected contract.json fixture to be readable.');
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            self::$contract = $decoded;
        }

        return self::$contract;
    }

    public function testContractFixtureNormalizedLfSha256(): void
    {
        $raw = file_get_contents(__DIR__ . '/fixtures/contract.json');
        self::assertTrue(is_string($raw), 'contract.json must exist and be readable.');
        $normalized = str_replace("\r\n", "\n", $raw);
        self::assertSame(self::EXPECTED_CONTRACT_LF_SHA256, hash('sha256', $normalized));
    }

    public function testVersionAndUserAgentAreSemVerVersionAgnostic(): void
    {
        self::assertMatchesRegularExpression('/\A\d+\.\d+\.\d+\z/', Constants::PACKAGE_VERSION);
        self::assertSame('paymos-bagisto/' . Constants::PACKAGE_VERSION, Constants::userAgent());
        self::assertSame('https://api.paymos.io', Constants::API_BASE_URL);
        self::assertSame(1048576, Constants::MAX_WEBHOOK_BODY_BYTES);
        self::assertSame(1048576, Constants::MAX_API_RESPONSE_BYTES);
        self::assertSame(32, Constants::MAX_JSON_DEPTH);
    }

    public function testVector01PostSigning(): void
    {
        $vec = self::contract()['vectors']['post_signing'];
        $signed = Signer::signRequest(
            $vec['api_key'],
            $vec['api_secret'],
            $vec['timestamp'],
            $vec['method'],
            $vec['path'],
            $vec['query'],
            $vec['body']
        );

        self::assertSame($vec['body_sha256'], $signed['body_hash']);
        self::assertSame('AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=', $signed['signature']);
        self::assertSame($vec['signature'], $signed['signature']);
        self::assertSame($vec['authorization'], $signed['authorization']);
        self::assertSame($vec['timestamp'], $signed['headers']['X-Request-Timestamp']);
    }

    public function testVector02PostEmptyBodySigning(): void
    {
        $vec = self::contract()['vectors']['post_empty_body_signing'];
        $signed = Signer::signRequest(
            $vec['api_key'],
            $vec['api_secret'],
            $vec['timestamp'],
            $vec['method'],
            $vec['path'],
            $vec['query'],
            $vec['body']
        );

        // Empty body MUST hash to "" (never sha256("") = e3b0c442...)
        self::assertSame('', $signed['body_hash']);
        self::assertSame('3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=', $signed['signature']);
        self::assertSame($vec['signature'], $signed['signature']);
        self::assertSame($vec['authorization'], $signed['authorization']);
    }

    public function testVector03GetQuerySigning(): void
    {
        $vec = self::contract()['vectors']['get_query_signing'];

        $signedFromStr = Signer::signRequest(
            $vec['api_key'],
            $vec['api_secret'],
            $vec['timestamp'],
            $vec['method'],
            $vec['path'],
            $vec['query'],
            $vec['body']
        );
        $signedFromMap = Signer::signRequest(
            $vec['api_key'],
            $vec['api_secret'],
            $vec['timestamp'],
            $vec['method'],
            $vec['path'],
            [
                'status'     => ['paid_over', 'paid'],
                'project_id' => 'prj/a',
                'limit'      => 50,
            ],
            ''
        );

        self::assertSame('O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=', $signedFromStr['signature']);
        self::assertSame($vec['signature'], $signedFromStr['signature']);
        self::assertSame($vec['signature'], $signedFromMap['signature']);
    }

    public function testVector04DualV1WebhookSigning(): void
    {
        $vec = self::contract()['vectors']['webhook'];
        $computed = WebhookVerifier::signPayload($vec['secret'], (int) $vec['timestamp'], $vec['raw_body']);
        self::assertSame('8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b', $computed);
        self::assertSame($vec['signature'], $computed);

        $detailed = WebhookVerifier::verifyDetailed(
            $vec['raw_body'],
            $vec['header'],
            $vec['secret'],
            null,
            (int) $vec['tolerance_seconds'],
            (int) $vec['now']
        );
        self::assertTrue($detailed['valid']);
        self::assertSame(1, $detailed['matched_index']);
        self::assertSame(2, $detailed['signature_count']);

        $event = WebhookVerifier::verifyAndDecode(
            $vec['raw_body'],
            $vec['header'],
            $vec['secret'],
            null,
            (int) $vec['tolerance_seconds'],
            (int) $vec['now']
        );
        self::assertSame('evt_123', $event['event_id']);
        self::assertSame('invoice.paid', $event['event_type']);
        self::assertSame('inv_123', $event['data']['invoice_id']);
    }

    public function testVectors05Through20AllSixteenTonWebhooks(): void
    {
        $tonSection = self::contract()['vectors']['ton_webhooks'];
        $secret = (string) $tonSection['secret'];
        $now = (int) $tonSection['now'];
        $vectors = $tonSection['vectors'];

        self::assertCount(16, $vectors);

        foreach ($vectors as $vec) {
            $event = WebhookVerifier::verifyAndDecode(
                $vec['raw_body'],
                $vec['header'],
                $secret,
                null,
                300,
                $now,
                [1, 2]
            );

            self::assertSame($vec['event_id'], $event['event_id'], 'Failed event_id for ' . $vec['name']);
            self::assertSame($vec['event_type'], $event['event_type'], 'Failed event_type for ' . $vec['name']);
            self::assertSame($vec['version'], $event['version'], 'Failed version for ' . $vec['name']);
            self::assertTrue(Constants::isWebhookEvent($event['event_type']));

            foreach ($vec['expect'] as $check) {
                $cursor = $event['data'];
                foreach ($check['path'] as $segment) {
                    self::assertTrue(is_array($cursor) && array_key_exists($segment, $cursor), 'Missing path in ' . $vec['name']);
                    $cursor = $cursor[$segment];
                }
                self::assertSame($check['value'], $cursor, 'Mismatch for ' . $vec['name'] . ' -> ' . implode('.', $check['path']));
            }
        }
    }

    public function testProblemDetailsAndInvoiceProductsWireVectors(): void
    {
        $pd = self::contract()['vectors']['problem_details'];

        $flat = ProblemDetails::fromUpstream(409, json_encode($pd['flat'], JSON_THROW_ON_ERROR));
        self::assertSame(409, $flat->getStatus());
        self::assertSame('conflict', $flat->getCode());
        self::assertSame('Conflict.', $flat->getDetail());
        self::assertSame('client_request_id', $flat->getField());
        self::assertSame('about:blank', $flat->getType());
        self::assertCount(0, $flat->getFieldErrors());

        $multi = ProblemDetails::fromUpstream(400, json_encode($pd['multi'], JSON_THROW_ON_ERROR));
        self::assertSame(400, $multi->getStatus());
        self::assertSame('validation_failed', $multi->getCode());
        self::assertSame('Validation failed.', $multi->getDetail());
        self::assertNull($multi->getField());
        $items = $multi->getFieldErrors();
        self::assertCount(1, $items);
        self::assertSame('field_required', $items[0]['code']);
        self::assertSame('address', $items[0]['field']);
        self::assertSame('Required.', $items[0]['message']);

        $invoices = self::contract()['vectors']['invoices'];
        $capturedBodies = [];
        $responses = [
            $invoices['create_single_product']['response'],
            $invoices['create_multi_product']['response'],
            $invoices['legacy_without_products']['response'],
            $invoices['null_products']['response'],
        ];
        $idx = 0;

        $client = new PaymosClient(
            'pk_test_key',
            'sk_test_secret',
            'prj_1',
            Constants::API_BASE_URL,
            15,
            static function (string $method, string $url, array $headers, string $body) use (&$capturedBodies, &$idx, $responses): array {
                $capturedBodies[] = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                $resp = $responses[$idx++];

                return [
                    'status' => 201,
                    'body'   => json_encode($resp, JSON_THROW_ON_ERROR),
                ];
            },
            static fn(): int => 1700000000
        );

        foreach (['create_single_product', 'create_multi_product', 'legacy_without_products', 'null_products'] as $name) {
            $res = $client->createInvoice($invoices[$name]['body']);
            self::assertSame($invoices[$name]['response']['invoice_id'], $res['invoice_id']);
            self::assertTrue(PaymosClient::isValidPaymentUrl($res['payment_url'], $res['invoice_id']));
        }
        self::assertArrayNotHasKey('products', $capturedBodies[3]);

        // Refunds reject forbidden server-calculated finance fields
        $refundVec = self::contract()['vectors']['refunds']['create'];
        foreach ($refundVec['rejected_fields'] as $forbiddenField) {
            $threw = false;
            try {
                $client->createRefund('inv_74BPZFhr9qy9Uz2fbRkdJX', 'full', 'refund-order-1', [$forbiddenField => '10.00']);
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            self::assertTrue($threw, "Expected createRefund to reject forbidden field {$forbiddenField}");
        }
    }

    public function testCanonicalCatalogMatchesPaymosSpecification(): void
    {
        // 4 stablecoins vs 1 gold-backed XAUT (never classified as stablecoin)
        self::assertSame(['USDT', 'USDC', 'USD1', 'DAI'], Constants::STABLECOIN_ASSETS);
        self::assertSame(['XAUT'], Constants::GOLD_BACKED_ASSETS);
        self::assertFalse(Constants::isStablecoin('XAUT'));
        self::assertTrue(Constants::isGoldBackedAsset('XAUT'));
        self::assertSame('gold_backed', Constants::assetKind('XAUT'));
        self::assertSame(6, Constants::currencyDecimals('XAUT'));
        self::assertSame(2, Constants::currencyDecimals('USDT'));

        // 13 deposit networks vs 11 withdrawal networks (NEAR and SUI deposit-only)
        self::assertCount(13, Constants::DEPOSIT_NETWORKS);
        self::assertCount(11, Constants::WITHDRAWAL_NETWORKS);
        self::assertSame(['NEAR', 'SUI'], Constants::DEPOSIT_ONLY_NETWORKS);
        self::assertTrue(Constants::isDepositNetwork('NEAR'));
        self::assertTrue(Constants::isDepositNetwork('SUI'));
        self::assertFalse(Constants::isWithdrawalNetwork('NEAR'));
        self::assertFalse(Constants::isWithdrawalNetwork('SUI'));

        // Exactly 45 ISO 4217 fiats: 4x0dp, 2x3dp, 39x2dp
        self::assertCount(45, Constants::FIAT_DECIMALS);
        $zeroDp = [];
        $threeDp = [];
        $twoDp = [];
        foreach (Constants::FIAT_DECIMALS as $code => $dp) {
            if ($dp === 0) {
                $zeroDp[] = $code;
            } elseif ($dp === 3) {
                $threeDp[] = $code;
            } elseif ($dp === 2) {
                $twoDp[] = $code;
            } else {
                self::fail("Unexpected decimal precision {$dp} for {$code}");
            }
        }
        self::assertSame(['JPY', 'KRW', 'VND', 'CLP'], $zeroDp);
        self::assertSame(['BHD', 'KWD'], $threeDp);
        self::assertCount(39, $twoDp);
        self::assertFalse(Constants::isSupportedCurrency('BTC'));
        self::assertFalse(Constants::isSupportedCurrency('XYZ'));

        // Exactly 9 InvoiceStatus values (excluding paid_late), cancellable strictly ['awaiting_client']
        self::assertCount(9, Constants::INVOICE_STATUSES);
        self::assertNotContains('paid_late', Constants::INVOICE_STATUSES);
        self::assertSame(['awaiting_client'], Constants::CANCELLABLE_INVOICE_STATUSES);
        self::assertCount(5, Constants::TERMINAL_INVOICE_STATUSES);

        // Exactly 18 canonical webhook events
        self::assertCount(18, Constants::WEBHOOK_EVENT_TYPES);
        self::assertContains('invoice.paid_late', Constants::WEBHOOK_EVENT_TYPES);
        self::assertNotContains('invoice.paid_late', Constants::TERMINAL_INVOICE_WEBHOOK_EVENTS);
    }

    public function testNegativeKeyRouteAndPaymentUrlValidation(): void
    {
        // Reject widget key
        $this->assertThrowsInvalidArg(static fn() => Redactor::classifyApiKey('wgt_public_abc123'));

        // Reject live/sandbox credential mismatch
        $this->assertThrowsInvalidArg(static fn() => Redactor::validateCredentialPair('pk_live_abc', 'sk_test_xyz'));

        // Reject rk_* on invoice routes and pk_* on balance/withdrawal routes
        $this->assertThrowsInvalidArg(static fn() => Signer::signRequest('rk_test_key', 'sk_test_secret', 1700000000, 'POST', '/v1/invoices', '', '{}'));
        $this->assertThrowsInvalidArg(static fn() => Signer::signRequest('pk_test_key', 'sk_test_secret', 1700000000, 'GET', '/v1/balances', '', ''));

        // Reject signing /v1/time, matrix params ';', and path traversal
        $this->assertThrowsInvalidArg(static fn() => Signer::signRequest('pk_test_key', 'sk_test_secret', 1700000000, 'GET', '/v1/time', '', ''));
        $this->assertThrowsInvalidArg(static fn() => Signer::validateApiPath('/v1/invoices;jsessionid=1'));
        $this->assertThrowsInvalidArg(static fn() => Signer::validateApiPath('/v1/invoices%253Bfoo'));
        $this->assertThrowsInvalidArg(static fn() => Signer::validateApiPath('/v1/invoices/../balances'));

        // Payment URL allowlist: valid bare and with optional query string (?returnUrl=...&cancelUrl=...)
        self::assertSame(
            'https://checkout.paymos.io/invoice/inv_123',
            PaymosClient::validatePaymentUrl('https://checkout.paymos.io/invoice/inv_123', 'inv_123')
        );
        self::assertSame(
            'https://pay.paymos.io/i/inv_123',
            PaymosClient::validatePaymentUrl('https://pay.paymos.io/i/inv_123', 'inv_123')
        );
        self::assertSame(
            'https://checkout.paymos.io/invoice/inv_123?returnUrl=https%3A%2F%2Fshop.example%2Freturn',
            PaymosClient::validatePaymentUrl('https://checkout.paymos.io/invoice/inv_123?returnUrl=https%3A%2F%2Fshop.example%2Freturn', 'inv_123')
        );
        self::assertSame(
            'https://pay.paymos.io/i/inv_123?returnUrl=https%3A%2F%2Fshop.example%2Freturn&cancelUrl=https%3A%2F%2Fshop.example%2Fpaymos%2Fcancel%3Forder_id%3DBAG-1%26cancel_token%3Dabcdef123456',
            PaymosClient::validatePaymentUrl('https://pay.paymos.io/i/inv_123?returnUrl=https%3A%2F%2Fshop.example%2Freturn&cancelUrl=https%3A%2F%2Fshop.example%2Fpaymos%2Fcancel%3Forder_id%3DBAG-1%26cancel_token%3Dabcdef123456', 'inv_123')
        );

        // Payment URL rejections: untrusted hosts, mismatched ID, fragment, userinfo, port, wrong prefix,
        // HTML injection chars (quotes/angle-brackets/backticks), multi-pass encoded controls/secrets,
        // and dangerous callback URL schemes (javascript:, data:, vbscript:, userinfo)
        $badUrls = [
            'http://checkout.paymos.io/invoice/inv_123',
            'https://evil.example/invoice/inv_123',
            'https://checkout.paymos.io.evil.example/invoice/inv_123',
            'https://user@checkout.paymos.io/invoice/inv_123',
            'https://checkout.paymos.io:443/invoice/inv_123',
            'https://checkout.paymos.io/invoice/inv_123#frag',
            'https://checkout.paymos.io/i/inv_123',
            'https://pay.paymos.io/invoice/inv_123',
            'https://checkout.paymos.io/invoice/inv_other',
            'https://checkout.paymos.io/invoice/inv_123?',
            // R-7 regressions: dangerous callback URL schemes & userinfo
            'https://checkout.paymos.io/invoice/inv_123?returnUrl=javascript:alert(1)',
            'https://checkout.paymos.io/invoice/inv_123?returnUrl=javascript%3Aalert(1)',
            'https://checkout.paymos.io/invoice/inv_123?returnUrl=javascript%253Aalert(1)',
            'https://checkout.paymos.io/invoice/inv_123?return_url=data:text/html,foo',
            'https://checkout.paymos.io/invoice/inv_123?cancelUrl=data%3Atext%2Fhtml%2Cfoo',
            'https://checkout.paymos.io/invoice/inv_123?cancel_url=vbscript:msgbox(1)',
            'https://checkout.paymos.io/invoice/inv_123?returnUrl=https%3A%2F%2Fuser%3Apass%40shop.example%2Freturn',
            'https://checkout.paymos.io/invoice/inv_123?returnUrl=%2Frelative-path-only',
            // R-7 regressions: HTML injection characters (raw & percent-encoded)
            'https://checkout.paymos.io/invoice/inv_123?foo="bar"',
            'https://checkout.paymos.io/invoice/inv_123?foo=\'bar\'',
            'https://checkout.paymos.io/invoice/inv_123?foo=<script>',
            'https://checkout.paymos.io/invoice/inv_123?foo=`cmd`',
            'https://checkout.paymos.io/invoice/inv_123?returnUrl=https%3A%2F%2Fshop.example%2F%3Cscript%3E',
            'https://checkout.paymos.io/invoice/inv_123?foo=%22quoted%22',
            'https://checkout.paymos.io/invoice/inv_123?foo=%60tick%60',
            // R-7 regressions: multi-pass encoded control chars & leaked secrets
            'https://checkout.paymos.io/invoice/inv_123?foo=bar%250d%250abaz',
            'https://checkout.paymos.io/invoice/inv_123?foo=%2573%256b_live_leaked123',
        ];
        foreach ($badUrls as $badUrl) {
            self::assertFalse(
                PaymosClient::isValidPaymentUrl($badUrl, 'inv_123'),
                "Expected payment_url to be rejected: {$badUrl}"
            );
        }
    }

    private function assertThrowsInvalidArg(callable $fn): void
    {
        $threw = false;
        try {
            $fn();
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        self::assertTrue($threw, 'Expected InvalidArgumentException to be thrown.');
    }
}
