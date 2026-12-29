<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Webhook;

/**
 * Persistence contract for atomic webhook event_id deduplication claims and
 * order payment attempt snapshots (invoice_id, is_test, project_id, amount, currency, status, manual_review).
 */
interface StateStoreInterface
{
    public const CLAIM_CLAIMED = 'claimed';
    public const CLAIM_IN_PROGRESS = 'in_progress';
    public const CLAIM_PROCESSED = 'processed';

    /**
     * Atomically attempt to claim a webhook event_id before dispatch.
     *
     * @return 'claimed'|'in_progress'|'processed'
     */
    public function tryClaimEvent(string $eventId, int $now): string;

    /**
     * Mark a claimed event_id as durably processed.
     */
    public function markEventProcessed(string $eventId, int $now): void;

    /**
     * Release an in-progress claim on transient processing error so webhook retries succeed.
     */
    public function releaseEventClaim(string $eventId): void;

    /**
     * Persist or update an order payment attempt snapshot keyed by external_order_id.
     *
     * @param array<string, mixed> $record
     */
    public function saveOrderAttempt(string $externalOrderId, array $record): void;

    /**
     * Look up a saved order payment attempt by external_order_id.
     *
     * @return array<string, mixed>|null
     */
    public function findOrderAttempt(string $externalOrderId): ?array;

    /**
     * Look up a saved order payment attempt by Paymos invoice_id.
     *
     * @return array<string, mixed>|null
     */
    public function findOrderAttemptByInvoiceId(string $invoiceId): ?array;
}
