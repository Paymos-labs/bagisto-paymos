<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Webhook;

use InvalidArgumentException;
use RuntimeException;

/**
 * Atomic flock(LOCK_EX)-backed JSON implementation of StateStoreInterface.
 *
 * Persists webhook event deduplication claims (in_progress | processed) and
 * order payment attempt snapshots with 0600 file permissions.
 */
final class FileStateStore implements StateStoreInterface
{
    private string $filePath;
    private int $inProgressTtlSeconds;

    public function __construct(string $filePath, int $inProgressTtlSeconds = 300)
    {
        $trimmed = trim($filePath);
        if ($trimmed === '' || str_contains($trimmed, "\x00")) {
            throw new InvalidArgumentException('State store file path must be a non-empty path without NUL bytes.');
        }
        $this->filePath = $trimmed;
        $this->inProgressTtlSeconds = max(1, $inProgressTtlSeconds);
    }

    public function getFilePath(): string
    {
        return $this->filePath;
    }

    public function tryClaimEvent(string $eventId, int $now): string
    {
        /** @var 'claimed'|'in_progress'|'processed' $outcome */
        $outcome = $this->withLock(function (array &$state) use ($eventId, $now): string {
            $existing = $state['events'][$eventId] ?? null;
            if (is_array($existing)) {
                $status = (string) ($existing['status'] ?? '');
                if ($status === self::CLAIM_PROCESSED) {
                    return self::CLAIM_PROCESSED;
                }
                if ($status === self::CLAIM_IN_PROGRESS) {
                    $updatedAt = (int) ($existing['updated_at'] ?? 0);
                    if (($now - $updatedAt) < $this->inProgressTtlSeconds) {
                        return self::CLAIM_IN_PROGRESS;
                    }
                }
            }

            $state['events'][$eventId] = [
                'status'     => self::CLAIM_IN_PROGRESS,
                'updated_at' => $now,
            ];

            return self::CLAIM_CLAIMED;
        }, true);

        return $outcome;
    }

    public function markEventProcessed(string $eventId, int $now): void
    {
        $this->withLock(static function (array &$state) use ($eventId, $now): void {
            $state['events'][$eventId] = [
                'status'     => self::CLAIM_PROCESSED,
                'updated_at' => $now,
            ];
        }, true);
    }

    public function releaseEventClaim(string $eventId): void
    {
        $this->withLock(static function (array &$state) use ($eventId): void {
            if (
                isset($state['events'][$eventId])
                && is_array($state['events'][$eventId])
                && ($state['events'][$eventId]['status'] ?? null) === self::CLAIM_IN_PROGRESS
            ) {
                unset($state['events'][$eventId]);
            }
        }, true);
    }

    public function saveOrderAttempt(string $externalOrderId, array $record): void
    {
        $this->withLock(static function (array &$state) use ($externalOrderId, $record): void {
            $existing = isset($state['orders'][$externalOrderId]) && is_array($state['orders'][$externalOrderId])
                ? $state['orders'][$externalOrderId]
                : [];

            $merged = array_merge($existing, $record);
            $merged['external_order_id'] = $externalOrderId;
            if (!array_key_exists('manual_review', $merged) || !is_bool($merged['manual_review'])) {
                $merged['manual_review'] = (bool) ($existing['manual_review'] ?? false);
            }
            if (!isset($merged['notes']) || !is_array($merged['notes'])) {
                $merged['notes'] = is_array($existing['notes'] ?? null) ? $existing['notes'] : [];
            }

            $state['orders'][$externalOrderId] = $merged;
        }, true);
    }

    public function findOrderAttempt(string $externalOrderId): ?array
    {
        /** @var array<string, mixed>|null $found */
        $found = $this->withLock(static function (array &$state) use ($externalOrderId): ?array {
            $row = $state['orders'][$externalOrderId] ?? null;

            return is_array($row) ? $row : null;
        }, false);

        return $found;
    }

    public function findOrderAttemptByInvoiceId(string $invoiceId): ?array
    {
        if ($invoiceId === '') {
            return null;
        }

        /** @var array<string, mixed>|null $found */
        $found = $this->withLock(static function (array &$state) use ($invoiceId): ?array {
            foreach ($state['orders'] as $row) {
                if (
                    is_array($row)
                    && isset($row['invoice_id'])
                    && is_string($row['invoice_id'])
                    && hash_equals($row['invoice_id'], $invoiceId)
                ) {
                    return $row;
                }
            }

            return null;
        }, false);

        return $found;
    }

    /**
     * @param callable(array<string, array<string, mixed>>&): mixed $operation
     */
    private function withLock(callable $operation, bool $write): mixed
    {
        $dir = dirname($this->filePath);
        clearstatcache(true, $dir);
        clearstatcache(true, $this->filePath);

        if (is_link($dir)) {
            throw new RuntimeException('Paymos state store directory must not be a symbolic link.');
        }
        if (is_link($this->filePath)) {
            throw new RuntimeException('Paymos state store file must not be a symbolic link.');
        }

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create Paymos state store directory.');
        }

        clearstatcache(true, $dir);
        clearstatcache(true, $this->filePath);
        if (is_link($dir) || is_link($this->filePath)) {
            throw new RuntimeException('Paymos state store path must not be a symbolic link.');
        }

        $fp = @fopen($this->filePath, 'c+b');
        if ($fp === false) {
            throw new RuntimeException('Unable to open Paymos state store file.');
        }

        try {
            clearstatcache(true, $this->filePath);
            if (is_link($this->filePath)) {
                throw new RuntimeException('Paymos state store file must not be a symbolic link.');
            }
            $stat = fstat($fp);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
                throw new RuntimeException('Paymos state store path must be a regular file.');
            }

            @chmod($this->filePath, 0600);

            if (!flock($fp, LOCK_EX)) {
                throw new RuntimeException('Unable to acquire exclusive lock on Paymos state store.');
            }

            rewind($fp);
            $raw = stream_get_contents($fp);
            $state = ['events' => [], 'orders' => []];

            if (is_string($raw) && trim($raw) !== '') {
                try {
                    $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        $state['events'] = isset($decoded['events']) && is_array($decoded['events']) ? $decoded['events'] : [];
                        $state['orders'] = isset($decoded['orders']) && is_array($decoded['orders']) ? $decoded['orders'] : [];
                    }
                } catch (\JsonException) {
                    throw new RuntimeException('Corrupted Paymos state store JSON.');
                }
            }

            $result = $operation($state);

            if ($write) {
                $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                rewind($fp);
                if (!ftruncate($fp, 0)) {
                    throw new RuntimeException('Unable to truncate Paymos state store file.');
                }
                $written = fwrite($fp, $encoded);
                if ($written === false || $written !== strlen($encoded)) {
                    throw new RuntimeException('Unable to persist Paymos state store file.');
                }
                fflush($fp);
            }

            return $result;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
