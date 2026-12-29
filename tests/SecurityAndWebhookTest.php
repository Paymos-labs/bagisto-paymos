<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Tests;

use Paymos\Bagisto\Client\Constants;
use Paymos\Bagisto\Client\PaymosClient;
use Paymos\Bagisto\Client\Redactor;
use Paymos\Bagisto\Webhook\FileStateStore;
use Paymos\Bagisto\Webhook\ProblemDetails;
use Paymos\Bagisto\Webhook\WebhookProcessor;
use Paymos\Bagisto\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;

/**
 * Security, HTTP Status Matrix, Reverse-Verification, Cross-Env Isolation,
 * Zero-Oracle, FileStateStore flock(), and O(N) Redactor tests.
 */
final class SecurityAndWebhookTest extends TestCase
{
    private const NOW = 1700000000;
    private const SECRET = 'whsec_primary_bagisto_secret_001';
    private const PREV_SECRET = 'whsec_rotated_previous_secret_002';

    private string $tempDir = '';

    protected function setUp(): void
    {
        $this->tempDir = rtrim(sys_get_temp_dir(), '/\\') . '/paymos-bagisto-sec-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testHttpStatusMatrix405_415_413_400_401ZeroOracle(): void
    {
        $store = new FileStateStore($this->tempDir . '/state.json');
        $client = new PaymosClient('pk_live_key1', 'sk_live_secret1', 'prj_live_1', Constants::API_BASE_URL, 15, null, static fn(): int => self::NOW);

        $processor = new WebhookProcessor(
            $client,
            $store,
            false,
            'prj_live_1',
            self::SECRET,
            self::PREV_SECRET,
            300,
            static fn(): int => self::NOW
        );

        $validBody = json_encode([
            'event_id'    => 'evt_matrix_1',
            'event_type'  => 'invoice.confirming',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_matrix_1',
                'is_test'    => false,
            ],
        ], JSON_THROW_ON_ERROR);
        $validSig = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $validBody);

        // 405 Method Not Allowed (with Allow: POST)
        $r405 = $processor->process('GET', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $validSig], $validBody);
        self::assertSame(405, $r405['status']);
        self::assertSame('POST', $r405['headers']['Allow'] ?? null);
        self::assertSame(Constants::PROBLEM_CONTENT_TYPE, $r405['headers']['Content-Type']);

        // 415 Unsupported Media Type (non-JSON & compressed Content-Encoding)
        $r415Text = $processor->process('POST', ['Content-Type' => 'text/plain', 'X-Webhook-Signature' => $validSig], $validBody);
        self::assertSame(415, $r415Text['status']);
        $r415Gzip = $processor->process('POST', ['Content-Type' => 'application/json', 'Content-Encoding' => 'gzip', 'X-Webhook-Signature' => $validSig], $validBody);
        self::assertSame(415, $r415Gzip['status']);

        // application/json; charset=utf-8 MUST BE ALLOWED
        $r200Charset = $processor->process('POST', ['Content-Type' => 'application/json; charset=utf-8', 'X-Webhook-Signature' => $validSig], $validBody);
        self::assertSame(200, $r200Charset['status']);

        // 413 Payload Too Large (> 1 MiB)
        $oversized = str_repeat('a', Constants::MAX_WEBHOOK_BODY_BYTES + 1);
        $r413 = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $validSig], $oversized);
        self::assertSame(413, $r413['status']);

        // 400 Invalid UTF-8
        $r400Utf8 = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $validSig], "\xFF\xFE");
        self::assertSame(400, $r400Utf8['status']);

        // 400 Missing or non-bool data.is_test
        foreach ([null, 'false', 'true', 0, 1] as $idx => $badIsTest) {
            $data = ['invoice_id' => 'inv_bad_bool_' . $idx];
            if ($badIsTest !== null) {
                $data['is_test'] = $badIsTest;
            }
            $body = json_encode([
                'event_id'    => 'evt_bad_bool_' . $idx,
                'event_type'  => 'invoice.confirming',
                'version'     => 1,
                'occurred_at' => self::NOW,
                'data'        => $data,
            ], JSON_THROW_ON_ERROR);
            $sig = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $body);
            $resp = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $sig], $body);
            self::assertSame(400, $resp['status'], 'Expected 400 for non-bool/missing is_test case #' . $idx);
        }

        // 400 Duplicate JSON keys & excessive JSON depth (> 32)
        $dupJson = '{"event_id":"evt_dup_k","event_id":"evt_dup_k2","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","is_test":false}}';
        $r400Dup = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $dupJson)], $dupJson);
        self::assertSame(400, $r400Dup['status']);

        $deepJson = str_repeat('{"a":', 35) . '1' . str_repeat('}', 35);
        $r400Deep = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $deepJson)], $deepJson);
        self::assertSame(400, $r400Deep['status']);

        // 401 Zero-Oracle: missing header, alias header, duplicate header, wrong sig, replay skew, AND unconfigured secret
        // MUST emit byte-identical 401 RFC 9457 responses.
        $unconfiguredProcessor = new WebhookProcessor($client, $store, false, 'prj_live_1', null, null, 300, static fn(): int => self::NOW);

        $r401Missing = $processor->process('POST', ['Content-Type' => 'application/json'], $validBody);
        $r401Alias = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $validSig, 'X-Paymos-Signature' => $validSig], $validBody);
        $r401DupHdr = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => [$validSig, $validSig]], $validBody);
        $r401BadSig = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => 't=' . self::NOW . ',v1=' . str_repeat('0', 64)], $validBody);
        $r401Skew = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW - 600, $validBody)], $validBody);
        $r401Unconf = $unconfiguredProcessor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $validSig], $validBody);

        foreach ([$r401Missing, $r401Alias, $r401DupHdr, $r401BadSig, $r401Skew, $r401Unconf] as $resp) {
            self::assertSame(401, $resp['status']);
            self::assertSame($r401Missing['body'], $resp['body']);
            self::assertSame($r401Missing['headers'], $resp['headers']);
        }
    }

    public function testZeroToleranceAndDualSecretRotation(): void
    {
        $body = '{"event_id":"evt_rot","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_rot","is_test":false}}';
        $sigPrev = WebhookVerifier::buildSignatureHeader(self::PREV_SECRET, self::NOW, $body);

        // Explicit 0s tolerance works when t === now and rejects t === now - 1
        self::assertTrue(WebhookVerifier::verify($body, $sigPrev, self::SECRET, self::PREV_SECRET, 0, self::NOW));
        self::assertFalse(WebhookVerifier::verify($body, $sigPrev, self::SECRET, self::PREV_SECRET, 0, self::NOW + 1));
    }

    public function testCrossEnvironmentIsolationAndReverseVerificationMismatchesQuarantineWith200AndDedup(): void
    {
        $store = new FileStateStore($this->tempDir . '/state.json');
        $store->saveOrderAttempt('BAG-LIVE-1', [
            'order_id'          => 101,
            'external_order_id' => 'BAG-LIVE-1',
            'invoice_id'        => 'inv_live_101',
            'is_test'           => false,
            'project_id'        => 'prj_live_1',
            'amount'            => '50.00',
            'currency'          => 'USD',
            'status'            => 'awaiting_payment',
            'manual_review'     => false,
            'notes'             => [],
        ]);

        $getCalls = 0;
        $transitions = [];
        $reverseResponse = [
            'invoice_id' => 'inv_live_101',
            'project_id' => 'prj_live_1',
            'status'     => 'paid',
            'is_test'    => false,
            'order'      => [
                'external_id' => 'BAG-LIVE-1',
                'amount'      => '49.00', // Mismatched amount!
                'currency'    => 'USD',
            ],
        ];

        $client = new PaymosClient(
            'pk_live_key1',
            'sk_live_secret1',
            'prj_live_1',
            Constants::API_BASE_URL,
            15,
            static function (string $method, string $url) use (&$getCalls, &$reverseResponse): array {
                $getCalls++;

                return [
                    'status' => 200,
                    'body'   => json_encode($reverseResponse, JSON_THROW_ON_ERROR),
                ];
            },
            static fn(): int => self::NOW
        );

        $processor = new WebhookProcessor(
            $client,
            $store,
            false,
            'prj_live_1',
            self::SECRET,
            null,
            300,
            static fn(): int => self::NOW,
            static function (array $t) use (&$transitions): void {
                $transitions[] = $t;
            }
        );

        // Case 1: Signed sandbox webhook (is_test=true) hitting live gateway -> 200 + manual_review + dedup + NOT settled
        $sandboxBody = json_encode([
            'event_id'    => 'evt_cross_env_1',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_live_101',
                'project_id' => 'prj_live_1',
                'is_test'    => true,
                'order'      => [
                    'external_id' => 'BAG-LIVE-1',
                    'amount'      => '50.00',
                    'currency'    => 'USD',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $sandboxSig = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $sandboxBody);
        $rCross = $processor->process('POST', ['Content-Type' => 'application/json; charset=utf-8', 'X-Webhook-Signature' => $sandboxSig], $sandboxBody);

        self::assertSame(200, $rCross['status']);
        self::assertTrue($rCross['manual_review']);
        self::assertSame('manual_review', $rCross['outcome']);
        self::assertSame(0, $getCalls);
        $saved = $store->findOrderAttempt('BAG-LIVE-1');
        self::assertNotNull($saved);
        self::assertTrue($saved['manual_review']);
        self::assertSame('awaiting_payment', $saved['status']);
        self::assertSame('manual_review', $transitions[0]['action']);

        // Replay of the quarantined event_id is deduped immediately (no-op)
        $rCrossReplay = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $sandboxSig], $sandboxBody);
        self::assertSame(200, $rCrossReplay['status']);
        self::assertSame('duplicate_ignored', $rCrossReplay['outcome']);

        // Case 2: Live webhook passes env check, triggers reverse-verification GET, but amount differs (49.00 vs 50.00)
        $liveBody = json_encode([
            'event_id'    => 'evt_rev_mismatch_1',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_live_101',
                'project_id' => 'prj_live_1',
                'is_test'    => false,
                'order'      => [
                    'external_id' => 'BAG-LIVE-1',
                    'amount'      => '50.00',
                    'currency'    => 'USD',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $liveSig = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $liveBody);
        $rRevMismatch = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $liveSig], $liveBody);

        self::assertSame(200, $rRevMismatch['status']);
        self::assertTrue($rRevMismatch['manual_review']);
        self::assertSame(1, $getCalls);
        $savedAfter = $store->findOrderAttempt('BAG-LIVE-1');
        self::assertNotNull($savedAfter);
        self::assertSame('awaiting_payment', $savedAfter['status']);

        // Case 3: Reverse-verification status mismatch (GET says awaiting_payment while webhook says paid)
        $reverseResponse['status'] = 'awaiting_payment';
        $reverseResponse['order']['amount'] = '50.00';
        $liveBody2 = str_replace('evt_rev_mismatch_1', 'evt_rev_mismatch_2', $liveBody);
        $rStatusMismatch = $processor->process(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $liveBody2)],
            $liveBody2
        );
        self::assertSame(200, $rStatusMismatch['status']);
        self::assertTrue($rStatusMismatch['manual_review']);
        self::assertSame(2, $getCalls);

        // Case 4: Reverse-verification project_id mismatch
        $reverseResponse['status'] = 'paid';
        $reverseResponse['project_id'] = 'prj_other_999';
        $liveBody3 = str_replace('evt_rev_mismatch_1', 'evt_rev_mismatch_3', $liveBody);
        $rProjMismatch = $processor->process(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $liveBody3)],
            $liveBody3
        );
        self::assertSame(200, $rProjMismatch['status']);
        self::assertTrue($rProjMismatch['manual_review']);
        self::assertSame(3, $getCalls);
    }

    public function testConcurrentClaim409AndTransientFailure500ReleasesClaim(): void
    {
        $store = new FileStateStore($this->tempDir . '/state.json');

        // Pre-claim event_id as in_progress -> concurrent delivery gets 409 Conflict
        self::assertSame('claimed', $store->tryClaimEvent('evt_concurrent_1', self::NOW));
        $client = new PaymosClient('pk_test_1', 'sk_test_1', 'prj_test_1', Constants::API_BASE_URL, 15, static fn(): array => ['status' => 503, 'body' => '{"detail":"upstream down"}'], static fn(): int => self::NOW, false, 0);

        $processor = new WebhookProcessor($client, $store, true, 'prj_test_1', self::SECRET, null, 300, static fn(): int => self::NOW);

        $body409 = json_encode([
            'event_id'    => 'evt_concurrent_1',
            'event_type'  => 'invoice.confirming',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => ['invoice_id' => 'inv_c1', 'is_test' => true],
        ], JSON_THROW_ON_ERROR);
        $r409 = $processor->process(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $body409)],
            $body409
        );
        self::assertSame(409, $r409['status']);

        // Transient 503 during reverse-verification -> 500 + claim released so retry succeeds
        $call = 0;
        $flakyClient = new PaymosClient(
            'pk_test_1',
            'sk_test_1',
            'prj_test_1',
            Constants::API_BASE_URL,
            15,
            static function () use (&$call): array {
                $call++;
                if ($call === 1) {
                    return ['status' => 503, 'body' => '{"detail":"temporary unavailable"}'];
                }

                return [
                    'status' => 200,
                    'body'   => json_encode([
                        'invoice_id' => 'inv_retry_1',
                        'project_id' => 'prj_test_1',
                        'status'     => 'paid',
                        'is_test'    => true,
                        'order'      => ['external_id' => 'BAG-R1', 'amount' => '10.00', 'currency' => 'USD'],
                    ], JSON_THROW_ON_ERROR),
                ];
            },
            static fn(): int => self::NOW,
            false,
            0
        );

        $flakyProcessor = new WebhookProcessor($flakyClient, $store, true, 'prj_test_1', self::SECRET, null, 300, static fn(): int => self::NOW);
        $bodyRetry = json_encode([
            'event_id'    => 'evt_retry_1',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_retry_1',
                'project_id' => 'prj_test_1',
                'is_test'    => true,
                'order'      => ['external_id' => 'BAG-R1', 'amount' => '10.00', 'currency' => 'USD'],
            ],
        ], JSON_THROW_ON_ERROR);
        $sigRetry = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $bodyRetry);

        $firstAttempt = $flakyProcessor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $sigRetry], $bodyRetry);
        self::assertSame(500, $firstAttempt['status']);

        $secondAttempt = $flakyProcessor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $sigRetry], $bodyRetry);
        self::assertSame(200, $secondAttempt['status']);
        self::assertSame('processed_paid', $secondAttempt['outcome']);
    }

    public function testLinearRedactorAndProblemDetailsLeakPrevention(): void
    {
        $raw = 'Authorization: HMAC-SHA256 pk_live_abc123:c2lnbmF0dXJl '
            . 'secret=sk_live_verysecret999 payout=rk_test_abc rs_live_xyz '
            . 'hook=whsec_supersecret widget=wgt_pub123 v1=' . str_repeat('a', 64);
        $redacted = Redactor::redactSecrets($raw);

        self::assertStringNotContainsString('pk_live_abc123', $redacted);
        self::assertStringNotContainsString('sk_live_verysecret999', $redacted);
        self::assertStringNotContainsString('rk_test_abc', $redacted);
        self::assertStringNotContainsString('rs_live_xyz', $redacted);
        self::assertStringNotContainsString('whsec_supersecret', $redacted);
        self::assertStringNotContainsString('wgt_pub123', $redacted);
        self::assertStringNotContainsString(str_repeat('a', 64), $redacted);
        self::assertStringContainsString('[REDACTED]', $redacted);

        // Normal English prose preserved
        self::assertSame('Basic authentication failed', Redactor::redactSecrets('Basic authentication failed'));

        // Escaped secret redaction (\uXXXX & %XX)
        $escaped = 'leaked=\u0073\u006b_live_hidden999';
        self::assertStringNotContainsString('hidden999', Redactor::redactSecrets($escaped));

        // Adversarial linear-time input completes quickly (O(N))
        $adversarial = str_repeat('Basic+foo!+', 2000) . '="';
        $start = microtime(true);
        $out = Redactor::redactSecrets($adversarial);
        $elapsedMs = (microtime(true) - $start) * 1000.0;
        self::assertLessThan(2000.0, $elapsedMs);
        self::assertNotEmpty($out);

        // Upstream ProblemDetails scrubs secrets
        $upstreamBody = json_encode([
            'title'  => 'Unauthorized',
            'status' => 401,
            'detail' => 'Rejected sk_live_topsecret123 and whsec_abc987',
            'code'   => 'authentication',
        ], JSON_THROW_ON_ERROR);
        $pd = ProblemDetails::fromUpstream(401, $upstreamBody, ['sk_live_topsecret123']);
        self::assertStringNotContainsString('sk_live_topsecret123', $pd->toJson());
        self::assertStringNotContainsString('whsec_abc987', $pd->toJson());
    }

    public function testAllFiveTerminalInvoiceEventsRequireReverseVerificationAndSavedOrderEnvIsEnforced(): void
    {
        $terminalEvents = [
            'invoice.paid'      => 'paid',
            'invoice.paid_over' => 'paid_over',
            'invoice.underpaid' => 'underpaid',
            'invoice.expired'   => 'expired',
            'invoice.cancelled' => 'cancelled',
        ];

        foreach ($terminalEvents as $eventType => $status) {
            $storePath = $this->tempDir . '/state_' . $status . '.json';
            $store = new FileStateStore($storePath);
            $orderId = 'BAG-TERM-' . $status;
            $invoiceId = 'inv_term_' . $status;

            $store->saveOrderAttempt($orderId, [
                'order_id'          => 500,
                'external_order_id' => $orderId,
                'invoice_id'        => $invoiceId,
                'is_test'           => true,
                'project_id'        => 'prj_test_1',
                'amount'            => '25.00',
                'currency'          => 'USD',
                'status'            => 'awaiting_payment',
                'manual_review'     => false,
                'notes'             => [],
            ]);

            $getPaths = [];
            $client = new PaymosClient(
                'pk_test_1',
                'sk_test_1',
                'prj_test_1',
                Constants::API_BASE_URL,
                15,
                static function (string $method, string $url) use (&$getPaths, $invoiceId, $status, $orderId): array {
                    $getPaths[] = $method . ' ' . $url;

                    return [
                        'status' => 200,
                        'body'   => json_encode([
                            'invoice_id' => $invoiceId,
                            'project_id' => 'prj_test_1',
                            'status'     => $status,
                            'is_test'    => true,
                            'order'      => ['external_id' => $orderId, 'amount' => '25.00', 'currency' => 'USD'],
                        ], JSON_THROW_ON_ERROR),
                    ];
                },
                static fn(): int => self::NOW
            );

            $processor = new WebhookProcessor($client, $store, true, 'prj_test_1', self::SECRET, null, 300, static fn(): int => self::NOW);
            $body = json_encode([
                'event_id'    => 'evt_term_' . $status,
                'event_type'  => $eventType,
                'version'     => 1,
                'occurred_at' => self::NOW,
                'data'        => [
                    'invoice_id' => $invoiceId,
                    'project_id' => 'prj_test_1',
                    'status'     => $status,
                    'is_test'    => true,
                    'order'      => ['external_id' => $orderId, 'amount' => '25.00', 'currency' => 'USD'],
                ],
            ], JSON_THROW_ON_ERROR);
            $sig = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $body);
            $resp = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $sig], $body);

            self::assertSame(200, $resp['status']);
            self::assertFalse($resp['manual_review']);
            self::assertSame('processed_' . $status, $resp['outcome']);
            self::assertCount(1, $getPaths, "Expected GET reverse-verification for {$eventType}");
            self::assertStringContainsString('/v1/invoices/' . $invoiceId, $getPaths[0]);

            // Reload from disk via a fresh FileStateStore instance to prove flock persistence
            $reloadedStore = new FileStateStore($storePath);
            $persisted = $reloadedStore->findOrderAttemptByInvoiceId($invoiceId);
            self::assertNotNull($persisted);
            self::assertSame($status, $persisted['status']);
            self::assertSame('processed', $reloadedStore->tryClaimEvent('evt_term_' . $status, self::NOW));
        }

        // Order created in sandbox (order.is_test = true), gateway switched to live, live webhook arrives -> manual_review + 200
        $crossStore = new FileStateStore($this->tempDir . '/state_order_env.json');
        $crossStore->saveOrderAttempt('BAG-SANDBOX-ORDER', [
            'order_id'          => 601,
            'external_order_id' => 'BAG-SANDBOX-ORDER',
            'invoice_id'        => 'inv_sbx_601',
            'is_test'           => true,
            'project_id'        => 'prj_live_1',
            'amount'            => '15.00',
            'currency'          => 'USD',
            'status'            => 'awaiting_payment',
            'manual_review'     => false,
            'notes'             => [],
        ]);
        $liveClient = new PaymosClient('pk_live_1', 'sk_live_1', 'prj_live_1', Constants::API_BASE_URL, 15, null, static fn(): int => self::NOW);
        $liveProcessor = new WebhookProcessor($liveClient, $crossStore, false, 'prj_live_1', self::SECRET, null, 300, static fn(): int => self::NOW);
        $mismatchBody = json_encode([
            'event_id'    => 'evt_saved_order_env_mismatch',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_sbx_601',
                'project_id' => 'prj_live_1',
                'is_test'    => false,
                'order'      => ['external_id' => 'BAG-SANDBOX-ORDER', 'amount' => '15.00', 'currency' => 'USD'],
            ],
        ], JSON_THROW_ON_ERROR);
        $mismatchResp = $liveProcessor->process(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $mismatchBody)],
            $mismatchBody
        );
        self::assertSame(200, $mismatchResp['status']);
        self::assertTrue($mismatchResp['manual_review']);
        $savedCross = $crossStore->findOrderAttempt('BAG-SANDBOX-ORDER');
        self::assertNotNull($savedCross);
        self::assertSame('awaiting_payment', $savedCross['status']);
        self::assertTrue($savedCross['manual_review']);
    }

    public function testReverseVerifyNonTransient4xxQuarantinesAndCommitsDedupAndFileStateStoreRejectsSymlinks(): void
    {
        foreach ([400, 403, 404, 410] as $httpCode) {
            $store = new FileStateStore($this->tempDir . '/state_4xx_' . $httpCode . '.json');
            $orderKey = 'BAG-4XX-' . $httpCode;
            $invoiceId = 'inv_4xx_' . $httpCode;
            $eventId = 'evt_4xx_' . $httpCode;

            $store->saveOrderAttempt($orderKey, [
                'order_id'          => 700 + $httpCode,
                'external_order_id' => $orderKey,
                'invoice_id'        => $invoiceId,
                'is_test'           => false,
                'project_id'        => 'prj_live_1',
                'amount'            => '30.00',
                'currency'          => 'USD',
                'status'            => 'awaiting_payment',
                'manual_review'     => false,
                'notes'             => [],
            ]);

            $client = new PaymosClient(
                'pk_live_1',
                'sk_live_1',
                'prj_live_1',
                Constants::API_BASE_URL,
                15,
                static fn(): array => [
                    'status' => $httpCode,
                    'body'   => json_encode(['detail' => 'Rejected with ' . $httpCode], JSON_THROW_ON_ERROR),
                ],
                static fn(): int => self::NOW,
                false,
                0
            );

            $transitions = [];
            $processor = new WebhookProcessor(
                $client,
                $store,
                false,
                'prj_live_1',
                self::SECRET,
                null,
                300,
                static fn(): int => self::NOW,
                static function (array $t) use (&$transitions): void {
                    $transitions[] = $t;
                }
            );

            $body = json_encode([
                'event_id'    => $eventId,
                'event_type'  => 'invoice.paid',
                'version'     => 1,
                'occurred_at' => self::NOW,
                'data'        => [
                    'invoice_id' => $invoiceId,
                    'project_id' => 'prj_live_1',
                    'is_test'    => false,
                    'order'      => ['external_id' => $orderKey, 'amount' => '30.00', 'currency' => 'USD'],
                ],
            ], JSON_THROW_ON_ERROR);
            $sig = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $body);

            $resp = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $sig], $body);
            self::assertSame(200, $resp['status'], "Reverse-verify HTTP {$httpCode} must return 200 to stop retries.");
            self::assertTrue($resp['manual_review']);
            self::assertSame('manual_review', $resp['outcome']);
            self::assertSame('processed', $store->tryClaimEvent($eventId, self::NOW));
            $saved = $store->findOrderAttempt($orderKey);
            self::assertNotNull($saved);
            self::assertTrue($saved['manual_review']);
            self::assertSame('awaiting_payment', $saved['status']);
            self::assertSame('manual_review', $transitions[0]['action']);
        }

        // FileStateStore rejects NUL byte path
        $nulThrew = false;
        try {
            new FileStateStore($this->tempDir . "/bad\x00.json");
        } catch (\InvalidArgumentException) {
            $nulThrew = true;
        }
        self::assertTrue($nulThrew);

        // FileStateStore rejects symbolic link targets (when OS permits creating symlinks)
        $realTarget = $this->tempDir . '/real_target.json';
        file_put_contents($realTarget, '{"events":{},"orders":{}}');
        $linkPath = $this->tempDir . '/state_symlink.json';
        if (@symlink($realTarget, $linkPath) && is_link($linkPath)) {
            $symlinkStore = new FileStateStore($linkPath);
            $symlinkRejected = false;
            try {
                $symlinkStore->tryClaimEvent('evt_sym_1', self::NOW);
            } catch (\RuntimeException $e) {
                $symlinkRejected = str_contains($e->getMessage(), 'symbolic link');
            }
            @unlink($linkPath);
            self::assertTrue($symlinkRejected, 'FileStateStore must refuse to operate on a symbolic link.');
        }
    }

    public function testHostileVerifierV1CasesAThroughEFailClosed(): void
    {
        // Case A: GET /v1/invoices/{id} omits `order` (even when savedOrder is null and webhook omits data.order)
        $this->assertAuthoritativeQuarantined(
            'case_a_missing_order',
            null,
            'prj_live_1',
            [
                'invoice_id' => 'inv_v1_case_a',
                'project_id' => 'prj_live_1',
                'status'     => 'paid',
                'is_test'    => false,
            ],
            false,
            'inv_v1_case_a'
        );

        // Case B1: Stored sandbox/expired ORD-B1 (inv_orig_b1, 100.00) vs live webhook WITHOUT data.order
        // for inv_rogue_b1 whose GET resolves external_id=ORD-B1 & amount=1.00 -> fallback lookup catches it!
        $storeB = new FileStateStore($this->tempDir . '/state_v1_case_b.json');
        $storeB->saveOrderAttempt('ORD-B1', [
            'order_id'          => 801,
            'external_order_id' => 'ORD-B1',
            'invoice_id'        => 'inv_orig_b1',
            'is_test'           => true,
            'project_id'        => 'prj_live_1',
            'amount'            => '100.00',
            'currency'          => 'USD',
            'status'            => 'expired',
            'manual_review'     => false,
            'notes'             => [],
        ]);
        $clientB = new PaymosClient(
            'pk_live_1',
            'sk_live_1',
            'prj_live_1',
            Constants::API_BASE_URL,
            15,
            static fn(): array => [
                'status' => 200,
                'body'   => json_encode([
                    'invoice_id' => 'inv_rogue_b1',
                    'project_id' => 'prj_live_1',
                    'status'     => 'paid',
                    'is_test'    => false,
                    'order'      => [
                        'external_id' => 'ORD-B1',
                        'amount'      => '1.00',
                        'currency'    => 'USD',
                    ],
                ], JSON_THROW_ON_ERROR),
            ],
            static fn(): int => self::NOW
        );
        $transitionsB = [];
        $processorB = new WebhookProcessor(
            $clientB,
            $storeB,
            false,
            'prj_live_1',
            self::SECRET,
            null,
            300,
            static fn(): int => self::NOW,
            static function (array $t) use (&$transitionsB): void {
                $transitionsB[] = $t;
            }
        );
        $bodyB = json_encode([
            'event_id'    => 'evt_v1_case_b1',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => 'inv_rogue_b1',
                'is_test'    => false,
            ],
        ], JSON_THROW_ON_ERROR);
        $respB = $processorB->process(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $bodyB)],
            $bodyB
        );
        self::assertSame(200, $respB['status']);
        self::assertTrue($respB['manual_review']);
        self::assertSame('manual_review', $respB['outcome']);
        self::assertSame('processed', $storeB->tryClaimEvent('evt_v1_case_b1', self::NOW));
        self::assertCount(1, $transitionsB);
        self::assertSame('manual_review', $transitionsB[0]['action']);
        $savedB1 = $storeB->findOrderAttempt('ORD-B1');
        self::assertNotNull($savedB1);
        self::assertSame('expired', $savedB1['status']);
        self::assertTrue($savedB1['manual_review']);
        self::assertSame('inv_orig_b1', $savedB1['invoice_id']);
        self::assertSame('100.00', $savedB1['amount']);

        // Case B2: Stored terminal (expired) live order with matching env/project/amount/currency/invoice_id
        // still MUST NOT be overwritten or settled when a terminal invoice.paid arrives
        $storeB2 = new FileStateStore($this->tempDir . '/state_v1_case_b2.json');
        $storeB2->saveOrderAttempt('ORD-B2', [
            'order_id'          => 802,
            'external_order_id' => 'ORD-B2',
            'invoice_id'        => 'inv_b2_same',
            'is_test'           => false,
            'project_id'        => 'prj_live_1',
            'amount'            => '50.00',
            'currency'          => 'USD',
            'status'            => 'expired',
            'manual_review'     => false,
            'notes'             => [],
        ]);
        $clientB2 = new PaymosClient(
            'pk_live_1',
            'sk_live_1',
            'prj_live_1',
            Constants::API_BASE_URL,
            15,
            static fn(): array => [
                'status' => 200,
                'body'   => json_encode([
                    'invoice_id' => 'inv_b2_same',
                    'project_id' => 'prj_live_1',
                    'status'     => 'paid',
                    'is_test'    => false,
                    'order'      => ['external_id' => 'ORD-B2', 'amount' => '50.00', 'currency' => 'USD'],
                ], JSON_THROW_ON_ERROR),
            ],
            static fn(): int => self::NOW
        );
        $transitionsB2 = [];
        $processorB2 = new WebhookProcessor(
            $clientB2,
            $storeB2,
            false,
            'prj_live_1',
            self::SECRET,
            null,
            300,
            static fn(): int => self::NOW,
            static function (array $t) use (&$transitionsB2): void {
                $transitionsB2[] = $t;
            }
        );
        $bodyB2 = json_encode([
            'event_id'    => 'evt_v1_case_b2',
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => ['invoice_id' => 'inv_b2_same', 'is_test' => false],
        ], JSON_THROW_ON_ERROR);
        $respB2 = $processorB2->process(
            'POST',
            ['Content-Type' => 'application/json', 'X-Webhook-Signature' => WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $bodyB2)],
            $bodyB2
        );
        self::assertSame(200, $respB2['status']);
        self::assertTrue($respB2['manual_review']);
        self::assertSame('manual_review', $respB2['outcome']);
        self::assertSame('processed', $storeB2->tryClaimEvent('evt_v1_case_b2', self::NOW));
        self::assertSame('manual_review', $transitionsB2[0]['action']);
        $savedB2 = $storeB2->findOrderAttempt('ORD-B2');
        self::assertNotNull($savedB2);
        self::assertSame('expired', $savedB2['status']);
        self::assertTrue($savedB2['manual_review']);

        // Case C: savedOrder has project_id='prj_saved_1', processor expectedProjectId='',
        // GET omits project_id -> MUST quarantine as manual_review (never bypass via empty authProjectId)
        $this->assertAuthoritativeQuarantined(
            'case_c_omitted_project_id',
            [
                'order_id'          => 803,
                'external_order_id' => 'ORD-C1',
                'invoice_id'        => 'inv_v1_case_c',
                'is_test'           => false,
                'project_id'        => 'prj_saved_1',
                'amount'            => '40.00',
                'currency'          => 'USD',
                'status'            => 'awaiting_payment',
                'manual_review'     => false,
                'notes'             => [],
            ],
            '',
            [
                'invoice_id' => 'inv_v1_case_c',
                'status'     => 'paid',
                'is_test'    => false,
                'order'      => ['external_id' => 'ORD-C1', 'amount' => '40.00', 'currency' => 'USD'],
            ],
            false,
            'inv_v1_case_c'
        );

        // Case D1: missing, empty, zero, or negative authoritative order.amount
        foreach ([
            'missing_amt' => null,
            'empty_amt'   => '',
            'zero_amt'    => '0',
            'zero_dp_amt' => '0.00',
            'neg_amt'     => '-10.00',
        ] as $label => $badAmount) {
            $orderObj = ['external_id' => 'ORD-D1-' . $label, 'currency' => 'USD'];
            if ($badAmount !== null) {
                $orderObj['amount'] = $badAmount;
            }
            $this->assertAuthoritativeQuarantined(
                'case_d1_' . $label,
                null,
                'prj_live_1',
                [
                    'invoice_id' => 'inv_v1_d1_' . $label,
                    'project_id' => 'prj_live_1',
                    'status'     => 'paid',
                    'is_test'    => false,
                    'order'      => $orderObj,
                ],
                false,
                'inv_v1_d1_' . $label
            );
        }

        // Case D2: missing or unsupported authoritative order.currency
        foreach ([
            'missing_cur'     => null,
            'empty_cur'       => '',
            'unsupported_cur' => 'XYZ',
            'btc_cur'         => 'BTC',
        ] as $label => $badCurrency) {
            $orderObj = ['external_id' => 'ORD-D2-' . $label, 'amount' => '15.00'];
            if ($badCurrency !== null) {
                $orderObj['currency'] = $badCurrency;
            }
            $this->assertAuthoritativeQuarantined(
                'case_d2_' . $label,
                null,
                'prj_live_1',
                [
                    'invoice_id' => 'inv_v1_d2_' . $label,
                    'project_id' => 'prj_live_1',
                    'status'     => 'paid',
                    'is_test'    => false,
                    'order'      => $orderObj,
                ],
                false,
                'inv_v1_d2_' . $label
            );
        }

        // Case E: missing or empty authoritative order.external_id
        foreach (['missing_ext' => null, 'empty_ext' => '   '] as $label => $badExt) {
            $orderObj = ['amount' => '25.00', 'currency' => 'USD'];
            if ($badExt !== null) {
                $orderObj['external_id'] = $badExt;
            }
            $this->assertAuthoritativeQuarantined(
                'case_e_' . $label,
                null,
                'prj_live_1',
                [
                    'invoice_id' => 'inv_v1_e_' . $label,
                    'project_id' => 'prj_live_1',
                    'status'     => 'paid',
                    'is_test'    => false,
                    'order'      => $orderObj,
                ],
                false,
                'inv_v1_e_' . $label
            );
        }
    }

    /**
     * @param array<string, mixed>|null $savedOrder
     * @param array<string, mixed>      $authoritativeResponse
     */
    private function assertAuthoritativeQuarantined(
        string $caseName,
        ?array $savedOrder,
        string $expectedProjectId,
        array $authoritativeResponse,
        bool $gatewayIsTest,
        string $invoiceId
    ): void {
        $store = new FileStateStore($this->tempDir . '/state_' . $caseName . '.json');
        if ($savedOrder !== null) {
            $store->saveOrderAttempt((string) $savedOrder['external_order_id'], $savedOrder);
        }

        $client = new PaymosClient(
            $gatewayIsTest ? 'pk_test_1' : 'pk_live_1',
            $gatewayIsTest ? 'sk_test_1' : 'sk_live_1',
            $expectedProjectId,
            Constants::API_BASE_URL,
            15,
            static fn(): array => [
                'status' => 200,
                'body'   => json_encode($authoritativeResponse, JSON_THROW_ON_ERROR),
            ],
            static fn(): int => self::NOW
        );

        $transitions = [];
        $processor = new WebhookProcessor(
            $client,
            $store,
            $gatewayIsTest,
            $expectedProjectId,
            self::SECRET,
            null,
            300,
            static fn(): int => self::NOW,
            static function (array $t) use (&$transitions): void {
                $transitions[] = $t;
            }
        );

        $eventId = 'evt_' . $caseName;
        $body = json_encode([
            'event_id'    => $eventId,
            'event_type'  => 'invoice.paid',
            'version'     => 1,
            'occurred_at' => self::NOW,
            'data'        => [
                'invoice_id' => $invoiceId,
                'is_test'    => $gatewayIsTest,
            ],
        ], JSON_THROW_ON_ERROR);
        $sig = WebhookVerifier::buildSignatureHeader(self::SECRET, self::NOW, $body);

        $resp = $processor->process('POST', ['Content-Type' => 'application/json', 'X-Webhook-Signature' => $sig], $body);
        self::assertSame(200, $resp['status'], "Case {$caseName} must return 200.");
        self::assertTrue($resp['manual_review'], "Case {$caseName} must flag manual_review=true.");
        self::assertSame('manual_review', $resp['outcome'], "Case {$caseName} must never settle.");
        self::assertSame('processed', $store->tryClaimEvent($eventId, self::NOW), "Case {$caseName} must commit dedup.");
        self::assertCount(1, $transitions, "Case {$caseName} must emit exactly one transition.");
        self::assertSame('manual_review', $transitions[0]['action'], "Case {$caseName} must never emit settle.");
        if ($savedOrder !== null) {
            $after = $store->findOrderAttempt((string) $savedOrder['external_order_id']);
            self::assertNotNull($after);
            self::assertSame($savedOrder['status'], $after['status'], "Case {$caseName} must not mutate saved status.");
            self::assertTrue($after['manual_review']);
        }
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
