<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Webhook;

use InvalidArgumentException;
use Paymos\Bagisto\Client\Constants;
use Paymos\Bagisto\Client\PaymosClient;
use Paymos\Bagisto\Client\PaymosException;
use Paymos\Bagisto\Client\Redactor;
use RuntimeException;
use Throwable;

/**
 * Fail-closed Paymos webhook processor implementing:
 * - Strict HTTP status matrix (405, 415, 413, 400, 401 zero-oracle, 409 in_progress, 200, 500)
 * - Atomic claim-before-dispatch event_id deduplication with releaseEventClaim on transient errors
 * - Mandatory GET /v1/invoices/{id} reverse-verification for all 5 terminal invoice.* events
 *   (and explicitly NOT for invoice.paid_late)
 * - Strict boolean data.is_test validation and cross-environment isolation (live vs sandbox)
 * - Manual-review quarantine + dedup commit + HTTP 200 on verified cross-env / amount / currency /
 *   project_id / reverse-verification mismatch (preventing 16-hour WebhookDeliveryWorker retry storms)
 * - Monotonic state transitions (terminal invoice statuses are never regressed)
 */
final class WebhookProcessor
{
    private PaymosClient $client;
    private StateStoreInterface $store;
    private bool $gatewayIsTest;
    private string $expectedProjectId;

    /** @var string|list<string>|null */
    private string|array|null $webhookSecret;
    private ?string $previousWebhookSecret;
    private int $toleranceSeconds;

    /** @var callable(): int */
    private $clock;

    /** @var callable(array<string, mixed>): void|null */
    private $onTransition;

    /**
     * @param string|list<string>|null                   $webhookSecret
     * @param callable(): int|null                       $clock
     * @param callable(array<string, mixed>): void|null  $onTransition
     */
    public function __construct(
        PaymosClient $client,
        StateStoreInterface $store,
        bool $gatewayIsTest,
        string $expectedProjectId,
        string|array|null $webhookSecret,
        ?string $previousWebhookSecret = null,
        int $toleranceSeconds = Constants::DEFAULT_WEBHOOK_TOLERANCE_SECONDS,
        ?callable $clock = null,
        ?callable $onTransition = null
    ) {
        $this->client = $client;
        $this->store = $store;
        $this->gatewayIsTest = $gatewayIsTest;
        $this->expectedProjectId = trim($expectedProjectId);
        $this->webhookSecret = $webhookSecret;
        $this->previousWebhookSecret = $previousWebhookSecret;
        $this->toleranceSeconds = $toleranceSeconds;
        $this->clock = $clock ?? static fn(): int => time();
        $this->onTransition = $onTransition;
    }

    /**
     * Process an incoming HTTP webhook delivery and return a complete HTTP response array.
     *
     * @param array<int|string, mixed> $headers
     * @return array{
     *   status:int,
     *   headers:array<string, string>,
     *   body:string,
     *   outcome:string,
     *   event_id:?string,
     *   event_type:?string,
     *   manual_review:bool
     * }
     */
    public function process(string $method, array $headers, string $rawBody): array
    {
        // 1. HTTP Method guard -> 405
        if (strtoupper(trim($method)) !== 'POST') {
            return $this->problemResponse(WebhookVerifier::problemForFailure(405), 'method_not_allowed');
        }

        // 2. Content-Encoding & Content-Type guards -> 415 (application/json; charset=utf-8 IS permitted)
        $encodingProblem = WebhookVerifier::validateContentEncoding($headers);
        if ($encodingProblem !== null) {
            return $this->problemResponse($encodingProblem, 'unsupported_media_type');
        }
        if (!WebhookVerifier::hasValidJsonContentType($headers)) {
            return $this->problemResponse(WebhookVerifier::problemForFailure(415), 'unsupported_media_type');
        }

        // 3. RFC 9112 Framing & 1 MiB body limit -> 400 / 413
        $framingProblem = WebhookVerifier::validateRequestFraming($headers);
        if ($framingProblem !== null) {
            return $this->problemResponse($framingProblem, $framingProblem->getStatus() === 413 ? 'payload_too_large' : 'invalid_framing');
        }
        if (strlen($rawBody) > Constants::MAX_WEBHOOK_BODY_BYTES) {
            return $this->problemResponse(WebhookVerifier::problemForFailure(413), 'payload_too_large');
        }

        // 4. UTF-8 validity -> 400
        if (preg_match('//u', $rawBody) !== 1) {
            return $this->problemResponse(WebhookVerifier::problemForFailure(400), 'invalid_utf8');
        }

        // 5. Fail-closed constant-time signature verification -> uniform 401 zero-oracle
        $now = ($this->clock)();
        $verification = WebhookVerifier::verifyHeaders(
            $rawBody,
            $headers,
            $this->webhookSecret,
            $this->previousWebhookSecret,
            $this->toleranceSeconds,
            $now,
            Constants::MAX_WEBHOOK_BODY_BYTES
        );
        if (!$verification['valid']) {
            return $this->problemResponse(WebhookVerifier::problemForFailure(401), 'invalid_signature');
        }

        // 6. Strict JSON decode (depth <= 32, no duplicate keys, canonical envelope) -> 400
        try {
            $event = WebhookVerifier::decodeAndValidateEnvelope($rawBody, [1, 2]);
        } catch (RuntimeException) {
            return $this->problemResponse(WebhookVerifier::problemForFailure(400), 'invalid_envelope');
        }

        $eventId = (string) $event['event_id'];
        $eventType = (string) $event['event_type'];
        /** @var array<string, mixed> $data */
        $data = $event['data'];

        // 7. Strict boolean data.is_test & required payload structure -> 400 (before claiming dedup)
        if (!array_key_exists('is_test', $data) || !is_bool($data['is_test'])) {
            return $this->problemResponse(
                ProblemDetails::create(
                    400,
                    'invalid_payload',
                    'Webhook payload requires a strict boolean data.is_test field.',
                    'Bad Request'
                ),
                'invalid_is_test',
                $eventId,
                $eventType
            );
        }

        $payloadError = $this->validateEventDataShape($eventType, $data);
        if ($payloadError !== null) {
            return $this->problemResponse(
                ProblemDetails::create(400, 'invalid_payload', $payloadError, 'Bad Request'),
                'invalid_payload',
                $eventId,
                $eventType
            );
        }

        // 8. Atomic claim-before-dispatch -> 200 (already processed) | 409 (in_progress) | claimed
        try {
            $claim = $this->store->tryClaimEvent($eventId, $now);
        } catch (Throwable) {
            return $this->problemResponse(WebhookVerifier::problemForFailure(500), 'state_store_error', $eventId, $eventType);
        }

        if ($claim === StateStoreInterface::CLAIM_PROCESSED) {
            return $this->okResponse('duplicate_ignored', $eventId, $eventType, false);
        }
        if ($claim === StateStoreInterface::CLAIM_IN_PROGRESS) {
            return $this->problemResponse(WebhookVerifier::problemForFailure(409), 'in_progress', $eventId, $eventType);
        }

        // 9. Dispatch inside try/catch; transient failures release claim and return retryable 500
        try {
            $result = $this->dispatchEvent($eventId, $eventType, $data, $now);
            $this->store->markEventProcessed($eventId, $now);

            return $this->okResponse($result['outcome'], $eventId, $eventType, $result['manual_review']);
        } catch (Throwable) {
            try {
                $this->store->releaseEventClaim($eventId);
            } catch (Throwable) {
                // Best-effort release; still return safe 500 without leaking details
            }

            return $this->problemResponse(WebhookVerifier::problemForFailure(500), 'processing_error', $eventId, $eventType);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function validateEventDataShape(string $eventType, array $data): ?string
    {
        if (str_starts_with($eventType, 'invoice.')) {
            $invoiceId = $data['invoice_id'] ?? null;
            if (!is_string($invoiceId) || trim($invoiceId) === '') {
                return 'Invoice webhook payload requires a non-empty string data.invoice_id.';
            }
            try {
                PaymosClient::validateInvoiceId(trim($invoiceId));
            } catch (InvalidArgumentException) {
                return 'Invoice webhook payload contains an invalid data.invoice_id format.';
            }
            if (array_key_exists('order', $data) && $data['order'] !== null) {
                if (!is_array($data['order'])) {
                    return 'Invoice webhook data.order must be an object when provided.';
                }
                if (
                    array_key_exists('external_id', $data['order'])
                    && $data['order']['external_id'] !== null
                    && (!is_string($data['order']['external_id']) || trim($data['order']['external_id']) === '')
                ) {
                    return 'Invoice webhook data.order.external_id must be a non-empty string.';
                }
            }

            return null;
        }

        if (str_starts_with($eventType, 'withdrawal.')) {
            $withdrawalId = $data['withdrawal_id'] ?? null;
            if (!is_string($withdrawalId) || trim($withdrawalId) === '') {
                return 'Withdrawal webhook payload requires a non-empty string data.withdrawal_id.';
            }

            return null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{outcome:string, manual_review:bool}
     */
    private function dispatchEvent(string $eventId, string $eventType, array $data, int $now): array
    {
        if (!Constants::isWebhookEvent($eventType)) {
            return ['outcome' => 'ignored_unknown_event', 'manual_review' => false];
        }

        if (str_starts_with($eventType, 'invoice.')) {
            return $this->handleInvoiceEvent($eventId, $eventType, $data, $now);
        }

        if (str_starts_with($eventType, 'withdrawal.')) {
            return $this->handleWithdrawalEvent($eventId, $eventType, $data, $now);
        }

        // payment_channel.deposit.* events
        if ($data['is_test'] !== $this->gatewayIsTest) {
            return ['outcome' => 'manual_review', 'manual_review' => true];
        }

        return ['outcome' => 'acknowledged', 'manual_review' => false];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{outcome:string, manual_review:bool}
     */
    private function handleInvoiceEvent(string $eventId, string $eventType, array $data, int $now): array
    {
        $invoiceId = trim((string) $data['invoice_id']);
        $webhookIsTest = (bool) $data['is_test'];
        $webhookOrder = isset($data['order']) && is_array($data['order']) ? $data['order'] : [];
        $webhookExternalOrderId = isset($webhookOrder['external_id']) && is_string($webhookOrder['external_id'])
            ? trim($webhookOrder['external_id'])
            : '';
        $webhookProjectId = isset($data['project_id']) && is_string($data['project_id'])
            ? trim($data['project_id'])
            : '';

        $order = $webhookExternalOrderId !== ''
            ? $this->store->findOrderAttempt($webhookExternalOrderId)
            : null;
        if ($order === null) {
            $order = $this->store->findOrderAttemptByInvoiceId($invoiceId);
        }

        $effectiveExternalOrderId = $order !== null
            ? (string) ($order['external_order_id'] ?? $webhookExternalOrderId)
            : $webhookExternalOrderId;

        // Cross-environment isolation check against active gateway environment AND saved order environment
        if ($webhookIsTest !== $this->gatewayIsTest) {
            return $this->quarantineManualReview(
                $eventId,
                $eventType,
                $invoiceId,
                $effectiveExternalOrderId,
                $order,
                'Cross-environment webhook mismatch against active gateway mode.',
                $now
            );
        }
        if ($order !== null && array_key_exists('is_test', $order) && is_bool($order['is_test']) && $order['is_test'] !== $webhookIsTest) {
            return $this->quarantineManualReview(
                $eventId,
                $eventType,
                $invoiceId,
                $effectiveExternalOrderId,
                $order,
                'Cross-environment webhook mismatch against saved order snapshot.',
                $now
            );
        }
        if ($order !== null && isset($order['invoice_id']) && is_string($order['invoice_id']) && $order['invoice_id'] !== '' && !hash_equals($order['invoice_id'], $invoiceId)) {
            return $this->quarantineManualReview(
                $eventId,
                $eventType,
                $invoiceId,
                $effectiveExternalOrderId,
                $order,
                'Webhook invoice_id does not match the saved order invoice_id.',
                $now
            );
        }

        // invoice.paid_late: NEVER calls GET /v1/invoices/{id}, NEVER reopens order; idempotent note only.
        if ($eventType === 'invoice.paid_late') {
            $note = $this->formatNote($eventId, "Late payment notification received for invoice {$invoiceId}; manual reconciliation required (order not reopened).");
            if ($order !== null && $effectiveExternalOrderId !== '') {
                $notes = $this->appendNoteIdempotent($order['notes'] ?? [], $note, $eventId);
                $this->store->saveOrderAttempt($effectiveExternalOrderId, ['notes' => $notes, 'updated_at' => $now]);
                $order['notes'] = $notes;
            }
            $this->emitTransition([
                'action'            => 'note_only',
                'event_id'          => $eventId,
                'event_type'        => $eventType,
                'invoice_id'        => $invoiceId,
                'external_order_id' => $effectiveExternalOrderId,
                'order'             => $order,
                'note'              => $note,
            ]);

            return ['outcome' => 'paid_late_noted', 'manual_review' => false];
        }

        // Terminal invoice.* events REQUIRE mandatory reverse-verification via GET /v1/invoices/{id}
        if (Constants::isTerminalInvoiceWebhookEvent($eventType)) {
            $expectedStatus = substr($eventType, strlen('invoice.'));

            try {
                $authoritative = $this->client->getInvoice($invoiceId);
            } catch (InvalidArgumentException) {
                return $this->quarantineManualReview(
                    $eventId,
                    $eventType,
                    $invoiceId,
                    $effectiveExternalOrderId,
                    $order,
                    'Reverse-verification rejected non-canonical invoice_id format.',
                    $now
                );
            } catch (PaymosException $e) {
                $code = $e->getHttpStatus();
                if ($code === 403 || $code === 404 || $code === 400 || $code === 410) {
                    return $this->quarantineManualReview(
                        $eventId,
                        $eventType,
                        $invoiceId,
                        $effectiveExternalOrderId,
                        $order,
                        "Reverse-verification GET /v1/invoices/{$invoiceId} rejected with HTTP {$code}.",
                        $now
                    );
                }

                // Transient 5xx / 429 / transport errors release claim and return 500 for retry
                throw $e;
            }

            // Fallback saved-order lookup using authoritative order.external_id from GET /v1/invoices/{id}
            // when the webhook omitted data.order or arrived for a different invoice_id (Case B).
            $authOrderRaw = isset($authoritative['order']) && is_array($authoritative['order']) ? $authoritative['order'] : null;
            $authExternalOrderId = ($authOrderRaw !== null && isset($authOrderRaw['external_id']) && is_string($authOrderRaw['external_id']))
                ? trim($authOrderRaw['external_id'])
                : '';
            if ($order === null && $authExternalOrderId !== '') {
                $fallbackOrder = $this->store->findOrderAttempt($authExternalOrderId);
                if ($fallbackOrder !== null) {
                    $order = $fallbackOrder;
                    $effectiveExternalOrderId = (string) ($order['external_order_id'] ?? $authExternalOrderId);
                }
            }

            $mismatchReason = $this->verifyAuthoritativeInvoice(
                $authoritative,
                $invoiceId,
                $expectedStatus,
                $webhookIsTest,
                $webhookProjectId,
                $webhookOrder,
                $order
            );
            if ($mismatchReason !== null) {
                return $this->quarantineManualReview(
                    $eventId,
                    $eventType,
                    $invoiceId,
                    $effectiveExternalOrderId !== '' ? $effectiveExternalOrderId : $authExternalOrderId,
                    $order,
                    $mismatchReason,
                    $now
                );
            }

            // Monotonic terminal status guard: an already-terminal saved order
            // (expired/cancelled/paid/paid_over/underpaid) MUST NEVER be overwritten or settled.
            $currentStatus = $order !== null && is_string($order['status'] ?? null) ? $order['status'] : '';
            if (Constants::isTerminalInvoiceStatus($currentStatus)) {
                return $this->quarantineManualReview(
                    $eventId,
                    $eventType,
                    $invoiceId,
                    $effectiveExternalOrderId !== '' ? $effectiveExternalOrderId : $authExternalOrderId,
                    $order,
                    "Ignored terminal transition {$expectedStatus} for invoice {$invoiceId}; terminal status {$currentStatus} preserved.",
                    $now
                );
            }

            $authOrder = isset($authoritative['order']) && is_array($authoritative['order']) ? $authoritative['order'] : [];
            $resolvedExternalOrderId = $effectiveExternalOrderId !== ''
                ? $effectiveExternalOrderId
                : trim((string) ($authOrder['external_id'] ?? ''));

            $note = $this->formatNote(
                $eventId,
                $expectedStatus === 'paid_over'
                    ? "Paymos invoice {$invoiceId} settled as paid_over (overpayment refund eligible)."
                    : "Paymos invoice {$invoiceId} transitioned to {$expectedStatus}."
            );
            $notes = $this->appendNoteIdempotent($order['notes'] ?? [], $note, $eventId);

            $updatedSnapshot = array_merge($order ?? [], [
                'external_order_id' => $resolvedExternalOrderId,
                'invoice_id'        => $invoiceId,
                'is_test'           => (bool) $authoritative['is_test'],
                'project_id'        => (string) ($authoritative['project_id'] ?? ($order['project_id'] ?? $this->expectedProjectId)),
                'amount'            => (string) ($authOrder['amount'] ?? ($order['amount'] ?? '')),
                'currency'          => strtoupper((string) ($authOrder['currency'] ?? ($order['currency'] ?? ''))),
                'status'            => $expectedStatus,
                'manual_review'     => false,
                'notes'             => $notes,
                'updated_at'        => $now,
            ]);

            if ($resolvedExternalOrderId !== '') {
                $this->store->saveOrderAttempt($resolvedExternalOrderId, $updatedSnapshot);
            }

            $action = in_array($expectedStatus, Constants::SETTLED_INVOICE_STATUSES, true)
                ? 'settle'
                : 'fail';

            $this->emitTransition([
                'action'            => $action,
                'status'            => $expectedStatus,
                'event_id'          => $eventId,
                'event_type'        => $eventType,
                'invoice_id'        => $invoiceId,
                'external_order_id' => $resolvedExternalOrderId,
                'order'             => $updatedSnapshot,
                'authoritative'     => $authoritative,
                'note'              => $note,
            ]);

            return ['outcome' => 'processed_' . $expectedStatus, 'manual_review' => false];
        }

        // Non-terminal invoice.* events (awaiting_payment, confirming, underpaid_waiting)
        $targetStatus = substr($eventType, strlen('invoice.'));
        if ($this->expectedProjectId !== '' && $webhookProjectId !== '' && !hash_equals($this->expectedProjectId, $webhookProjectId)) {
            return $this->quarantineManualReview(
                $eventId,
                $eventType,
                $invoiceId,
                $effectiveExternalOrderId,
                $order,
                'Webhook project_id does not match configured Paymos project_id.',
                $now
            );
        }
        if ($order !== null) {
            if (isset($webhookOrder['currency']) && is_string($webhookOrder['currency']) && isset($order['currency']) && is_string($order['currency'])) {
                if (strtoupper(trim($webhookOrder['currency'])) !== strtoupper(trim($order['currency']))) {
                    return $this->quarantineManualReview(
                        $eventId,
                        $eventType,
                        $invoiceId,
                        $effectiveExternalOrderId,
                        $order,
                        'Webhook order currency does not match saved order currency.',
                        $now
                    );
                }
            }
            if (isset($webhookOrder['amount']) && is_string($webhookOrder['amount']) && isset($order['amount']) && is_string($order['amount'])) {
                if (!PaymosClient::decimalStringsEqual($webhookOrder['amount'], $order['amount'])) {
                    return $this->quarantineManualReview(
                        $eventId,
                        $eventType,
                        $invoiceId,
                        $effectiveExternalOrderId,
                        $order,
                        'Webhook order amount does not match saved order amount.',
                        $now
                    );
                }
            }
            $currentStatus = is_string($order['status'] ?? null) ? $order['status'] : '';
            if (Constants::isTerminalInvoiceStatus($currentStatus)) {
                return ['outcome' => 'terminal_preserved', 'manual_review' => false];
            }
            if ($effectiveExternalOrderId !== '') {
                $note = $this->formatNote($eventId, "Paymos invoice {$invoiceId} status updated to {$targetStatus}.");
                $notes = $this->appendNoteIdempotent($order['notes'] ?? [], $note, $eventId);
                $updated = array_merge($order, [
                    'status'     => $targetStatus,
                    'notes'      => $notes,
                    'updated_at' => $now,
                ]);
                $this->store->saveOrderAttempt($effectiveExternalOrderId, $updated);
                $this->emitTransition([
                    'action'            => 'status_update',
                    'status'            => $targetStatus,
                    'event_id'          => $eventId,
                    'event_type'        => $eventType,
                    'invoice_id'        => $invoiceId,
                    'external_order_id' => $effectiveExternalOrderId,
                    'order'             => $updated,
                    'note'              => $note,
                ]);
            }
        }

        return ['outcome' => 'updated_' . $targetStatus, 'manual_review' => false];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{outcome:string, manual_review:bool}
     */
    private function handleWithdrawalEvent(string $eventId, string $eventType, array $data, int $now): array
    {
        $webhookIsTest = (bool) $data['is_test'];
        $externalOrderId = isset($data['external_order_id']) && is_string($data['external_order_id'])
            ? trim($data['external_order_id'])
            : '';
        $invoiceId = isset($data['invoice_id']) && is_string($data['invoice_id'])
            ? trim($data['invoice_id'])
            : '';
        $withdrawalId = trim((string) $data['withdrawal_id']);
        $type = isset($data['type']) && is_string($data['type']) ? strtolower(trim($data['type'])) : '';

        $order = $invoiceId !== '' ? $this->store->findOrderAttemptByInvoiceId($invoiceId) : null;
        if ($order === null && $externalOrderId !== '') {
            $order = $this->store->findOrderAttempt($externalOrderId);
        }
        $resolvedExternalOrderId = $order !== null
            ? (string) ($order['external_order_id'] ?? $externalOrderId)
            : $externalOrderId;

        if ($webhookIsTest !== $this->gatewayIsTest) {
            return $this->quarantineManualReview(
                $eventId,
                $eventType,
                $invoiceId !== '' ? $invoiceId : $withdrawalId,
                $resolvedExternalOrderId,
                $order,
                'Cross-environment withdrawal webhook mismatch against active gateway mode.',
                $now
            );
        }

        if ($type !== 'refund') {
            return ['outcome' => 'withdrawal_acknowledged', 'manual_review' => false];
        }

        if ($order !== null && array_key_exists('is_test', $order) && is_bool($order['is_test']) && $order['is_test'] !== $webhookIsTest) {
            return $this->quarantineManualReview(
                $eventId,
                $eventType,
                $invoiceId !== '' ? $invoiceId : $withdrawalId,
                $resolvedExternalOrderId,
                $order,
                'Cross-environment refund webhook mismatch against saved order snapshot.',
                $now
            );
        }

        $refundAmount = isset($data['amount']) && is_string($data['amount']) ? $data['amount'] : '';
        $refundCurrency = isset($data['currency']) && is_string($data['currency']) ? strtoupper(trim($data['currency'])) : '';
        $refundStatus = isset($data['status']) && is_string($data['status']) ? $data['status'] : substr($eventType, strlen('withdrawal.'));
        $note = $this->formatNote(
            $eventId,
            "Paymos refund {$withdrawalId} ({$refundStatus}): {$refundAmount} {$refundCurrency}."
        );

        if ($order !== null && $resolvedExternalOrderId !== '') {
            $notes = $this->appendNoteIdempotent($order['notes'] ?? [], $note, $eventId);
            $this->store->saveOrderAttempt($resolvedExternalOrderId, ['notes' => $notes, 'updated_at' => $now]);
            $order['notes'] = $notes;
        }

        $this->emitTransition([
            'action'            => 'refund_update',
            'status'            => $refundStatus,
            'event_id'          => $eventId,
            'event_type'        => $eventType,
            'withdrawal_id'     => $withdrawalId,
            'invoice_id'        => $invoiceId,
            'external_order_id' => $resolvedExternalOrderId,
            'amount'            => $refundAmount,
            'currency'          => $refundCurrency,
            'order'             => $order,
            'note'              => $note,
        ]);

        return ['outcome' => 'refund_' . $refundStatus, 'manual_review' => false];
    }

    /**
     * Compare authoritative GET /v1/invoices/{id} response against expected status, gateway env,
     * project_id, webhook payload, and saved order snapshot.
     *
     * @param array<string, mixed>      $authoritative
     * @param array<string, mixed>      $webhookOrder
     * @param array<string, mixed>|null $savedOrder
     */
    private function verifyAuthoritativeInvoice(
        array $authoritative,
        string $invoiceId,
        string $expectedStatus,
        bool $webhookIsTest,
        string $webhookProjectId,
        array $webhookOrder,
        ?array $savedOrder
    ): ?string {
        if (!array_key_exists('is_test', $authoritative) || !is_bool($authoritative['is_test'])) {
            return 'Reverse-verification response is missing a strict boolean is_test field.';
        }
        if ($authoritative['is_test'] !== $this->gatewayIsTest || $authoritative['is_test'] !== $webhookIsTest) {
            return 'Reverse-verification is_test does not match gateway or webhook environment.';
        }
        if (!isset($authoritative['invoice_id']) || !is_string($authoritative['invoice_id']) || !hash_equals($authoritative['invoice_id'], $invoiceId)) {
            return 'Reverse-verification invoice_id mismatch.';
        }
        if (!isset($authoritative['status']) || !is_string($authoritative['status']) || $authoritative['status'] !== $expectedStatus) {
            return 'Reverse-verification invoice status does not match webhook event status.';
        }

        $authProjectId = isset($authoritative['project_id']) && is_string($authoritative['project_id'])
            ? trim($authoritative['project_id'])
            : '';
        if ($this->expectedProjectId !== '' && ($authProjectId === '' || !hash_equals($this->expectedProjectId, $authProjectId))) {
            return 'Reverse-verification project_id does not match configured Paymos project_id.';
        }
        if ($webhookProjectId !== '' && ($authProjectId === '' || !hash_equals($webhookProjectId, $authProjectId))) {
            return 'Reverse-verification project_id does not match webhook project_id.';
        }
        if (
            $savedOrder !== null
            && isset($savedOrder['project_id'])
            && is_string($savedOrder['project_id'])
            && trim($savedOrder['project_id']) !== ''
            && ($authProjectId === '' || !hash_equals(trim($savedOrder['project_id']), $authProjectId))
        ) {
            return 'Reverse-verification project_id does not match saved order project_id.';
        }

        // Fail-closed authoritative order object validation (Cases A, D1, D2, E)
        if (
            !array_key_exists('order', $authoritative)
            || !is_array($authoritative['order'])
            || $authoritative['order'] === []
            || array_is_list($authoritative['order'])
        ) {
            return 'Reverse-verification response is missing a valid authoritative order object.';
        }
        $authOrder = $authoritative['order'];

        if (
            !isset($authOrder['external_id'])
            || !is_string($authOrder['external_id'])
            || trim($authOrder['external_id']) === ''
            || Redactor::containsControlChar($authOrder['external_id'])
        ) {
            return 'Reverse-verification response is missing a valid non-empty order.external_id.';
        }
        $authExternalId = trim($authOrder['external_id']);

        if (
            !isset($authOrder['amount'])
            || !is_string($authOrder['amount'])
            || trim($authOrder['amount']) === ''
            || preg_match('/\A\d+(?:\.\d+)?\z/', trim($authOrder['amount'])) !== 1
            || !PaymosClient::isValidPositiveDecimal(trim($authOrder['amount']))
        ) {
            return 'Reverse-verification response has a missing, non-positive, or malformed order.amount.';
        }
        $authAmount = trim($authOrder['amount']);

        if (!isset($authOrder['currency']) || !is_string($authOrder['currency']) || trim($authOrder['currency']) === '') {
            return 'Reverse-verification response is missing order.currency.';
        }
        $authCurrency = strtoupper(trim($authOrder['currency']));
        if (!Constants::isSupportedCurrency($authCurrency)) {
            return 'Reverse-verification response has an unsupported order.currency.';
        }

        if ($savedOrder !== null) {
            if (!array_key_exists('is_test', $savedOrder) || !is_bool($savedOrder['is_test']) || $savedOrder['is_test'] !== $authoritative['is_test']) {
                return 'Reverse-verification is_test does not match saved order environment.';
            }
            if (
                isset($savedOrder['invoice_id'])
                && is_string($savedOrder['invoice_id'])
                && trim($savedOrder['invoice_id']) !== ''
                && !hash_equals(trim($savedOrder['invoice_id']), $invoiceId)
            ) {
                return 'Reverse-verification invoice_id does not match saved order invoice_id.';
            }
            $savedExternalId = isset($savedOrder['external_order_id']) && is_string($savedOrder['external_order_id'])
                ? trim($savedOrder['external_order_id'])
                : '';
            if ($savedExternalId !== '' && !hash_equals($savedExternalId, $authExternalId)) {
                return 'Reverse-verification order.external_id does not match saved order.';
            }
            $savedCurrency = isset($savedOrder['currency']) && is_string($savedOrder['currency'])
                ? strtoupper(trim($savedOrder['currency']))
                : '';
            if ($savedCurrency !== '' && $savedCurrency !== $authCurrency) {
                return 'Reverse-verification order.currency does not match saved order.';
            }
            $savedAmount = isset($savedOrder['amount']) && is_string($savedOrder['amount'])
                ? trim($savedOrder['amount'])
                : '';
            if ($savedAmount !== '' && !PaymosClient::decimalStringsEqual($savedAmount, $authAmount)) {
                return 'Reverse-verification order.amount does not match saved order.';
            }
        }

        if (isset($webhookOrder['external_id']) && is_string($webhookOrder['external_id']) && trim($webhookOrder['external_id']) !== '') {
            if ($authExternalId === '' || !hash_equals(trim($webhookOrder['external_id']), $authExternalId)) {
                return 'Webhook order.external_id does not match reverse-verification response.';
            }
        }
        if (isset($webhookOrder['currency']) && is_string($webhookOrder['currency']) && trim($webhookOrder['currency']) !== '') {
            if ($authCurrency === '' || strtoupper(trim($webhookOrder['currency'])) !== $authCurrency) {
                return 'Webhook order.currency does not match reverse-verification response.';
            }
        }
        if (isset($webhookOrder['amount']) && is_string($webhookOrder['amount']) && trim($webhookOrder['amount']) !== '') {
            if ($authAmount === '' || !PaymosClient::decimalStringsEqual(trim($webhookOrder['amount']), $authAmount)) {
                return 'Webhook order.amount does not match reverse-verification response.';
            }
        }

        return null;
    }

    /**
     * Record manual_review flag + idempotent sanitized note, DO NOT settle order, and let caller
     * commit dedup and return HTTP 200 OK to prevent retry storms.
     *
     * @param array<string, mixed>|null $order
     * @return array{outcome:string, manual_review:bool}
     */
    private function quarantineManualReview(
        string $eventId,
        string $eventType,
        string $resourceId,
        string $externalOrderId,
        ?array $order,
        string $reason,
        int $now
    ): array {
        $safeReason = Redactor::sanitizeForDisplay($reason);
        $note = $this->formatNote($eventId, "Manual review required ({$eventType} / {$resourceId}): {$safeReason}");

        if ($order !== null && $externalOrderId !== '') {
            $notes = $this->appendNoteIdempotent($order['notes'] ?? [], $note, $eventId);
            $this->store->saveOrderAttempt($externalOrderId, [
                'manual_review' => true,
                'notes'         => $notes,
                'updated_at'    => $now,
            ]);
            $order['manual_review'] = true;
            $order['notes'] = $notes;
        }

        $this->emitTransition([
            'action'            => 'manual_review',
            'event_id'          => $eventId,
            'event_type'        => $eventType,
            'invoice_id'        => $resourceId,
            'external_order_id' => $externalOrderId,
            'order'             => $order,
            'reason'            => $safeReason,
            'note'              => $note,
        ]);

        return ['outcome' => 'manual_review', 'manual_review' => true];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitTransition(array $payload): void
    {
        if ($this->onTransition !== null) {
            ($this->onTransition)($payload);
        }
    }

    private function formatNote(string $eventId, string $message): string
    {
        return '[' . Redactor::sanitizeForDisplay($eventId) . '] ' . Redactor::sanitizeForDisplay($message);
    }

    /**
     * @param mixed $existingNotes
     * @return list<string>
     */
    private function appendNoteIdempotent(mixed $existingNotes, string $note, string $eventId): array
    {
        $notes = [];
        if (is_array($existingNotes)) {
            foreach ($existingNotes as $item) {
                if (is_string($item)) {
                    $notes[] = $item;
                }
            }
        }
        $prefix = '[' . $eventId . ']';
        foreach ($notes as $item) {
            if (str_starts_with($item, $prefix)) {
                return $notes;
            }
        }
        $notes[] = $note;

        return $notes;
    }

    /**
     * @return array{
     *   status:int,
     *   headers:array<string, string>,
     *   body:string,
     *   outcome:string,
     *   event_id:?string,
     *   event_type:?string,
     *   manual_review:bool
     * }
     */
    private function problemResponse(
        ProblemDetails $problem,
        string $outcome,
        ?string $eventId = null,
        ?string $eventType = null
    ): array {
        $http = $problem->toHttpResponse();

        return [
            'status'        => $http['status'],
            'headers'       => $http['headers'],
            'body'          => $http['body'],
            'outcome'       => $outcome,
            'event_id'      => $eventId,
            'event_type'    => $eventType,
            'manual_review' => false,
        ];
    }

    /**
     * @return array{
     *   status:int,
     *   headers:array<string, string>,
     *   body:string,
     *   outcome:string,
     *   event_id:string,
     *   event_type:string,
     *   manual_review:bool
     * }
     */
    private function okResponse(
        string $outcome,
        string $eventId,
        string $eventType,
        bool $manualReview
    ): array {
        $body = json_encode(
            [
                'ok'            => true,
                'outcome'       => $outcome,
                'event_id'      => $eventId,
                'event_type'    => $eventType,
                'manual_review' => $manualReview,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        return [
            'status'  => 200,
            'headers' => [
                'Content-Type'           => 'application/json; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control'          => 'no-store',
            ],
            'body'          => $body,
            'outcome'       => $outcome,
            'event_id'      => $eventId,
            'event_type'    => $eventType,
            'manual_review' => $manualReview,
        ];
    }
}
