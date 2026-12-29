<?php

declare(strict_types=1);

namespace Paymos\Bagisto\Internal;

/**
 * Pure-PHP in-memory DbDriverInterface implementation matching PdoDbDriver semantics
 * (5 tables, unique constraints, keyset pagination, savepoint-safe rollback, advisory locks).
 */
final class InMemoryDbDriver implements DbDriverInterface
{
    /** @var array<string, list<string>> */
    private const ALLOWED_TABLES = [
        PdoEventStore::TABLE => [
            'event_id',
            'owner_token',
            'state',
            'expires_at',
            'created_at',
        ],
        SnapshotStore::TABLE => [
            'external_order_id',
            'paymos_invoice_id',
            'platform_ref',
            'client_id',
            'payload_meta',
            'amount',
            'invoice_total',
            'currency',
            'environment',
            'project_id',
            'payment_url',
            'transaction_id',
            'expires_at',
            'renewal_attempt',
            'status',
            'paid_late_noted',
            'created_at',
            'updated_at',
        ],
        CredentialStore::TABLE => [
            'setting_key',
            'setting_value',
            'updated_at',
        ],
        RefundIntentStore::TABLE => [
            'operation_id',
            'installation_id',
            'request_token',
            'external_order_id',
            'native_payment_key',
            'withdrawal_id',
            'payload',
            'version',
            'created_at',
            'next_check',
        ],
        RefundIntentStore::EXTERNAL_TABLE => [
            'withdrawal_id',
            'native_payment_key',
            'payload',
            'updated_at',
        ],
    ];

    /** @var array<string, string> */
    private const PRIMARY_KEYS = [
        PdoEventStore::TABLE => 'event_id',
        SnapshotStore::TABLE => 'external_order_id',
        CredentialStore::TABLE => 'setting_key',
        RefundIntentStore::TABLE => 'operation_id',
        RefundIntentStore::EXTERNAL_TABLE => 'withdrawal_id',
    ];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $tables = [];

    /** @var list<array<string, array<string, array<string, mixed>>>> */
    private array $txSnapshots = [];

    /** @var array<string, bool> */
    private array $locks = [];

    /** @var array<string, bool> External locks held by another simulated worker. */
    private array $externalLocks = [];

    private bool $schemaEnsured = false;

    public function __construct()
    {
        foreach (array_keys(self::ALLOWED_TABLES) as $table) {
            $this->tables[$table] = [];
        }
    }

    public function ensureSchema(): void
    {
        if ($this->schemaEnsured) {
            return;
        }
        foreach (array_keys(self::ALLOWED_TABLES) as $table) {
            if (!isset($this->tables[$table])) {
                $this->tables[$table] = [];
            }
        }
        $this->schemaEnsured = true;
    }

    public function insertUnique(string $table, array $row, string $primaryKey): bool
    {
        $this->assertTable($table);
        $this->assertColumn($table, $primaryKey);
        if ($row === []) {
            throw new \InvalidArgumentException('Insert row must not be empty.');
        }

        foreach (array_keys($row) as $column) {
            $this->assertColumn($table, $column);
        }

        $pkValue = (string) ($row[$primaryKey] ?? '');
        if ($pkValue === '' || isset($this->tables[$table][$pkValue])) {
            return false;
        }

        if ($this->violatesUniqueConstraints($table, $row, null)) {
            return false;
        }

        $this->tables[$table][$pkValue] = $this->normalizeRow($table, $row);

        return true;
    }

    public function upsert(string $table, array $row, string $primaryKey): void
    {
        $this->assertTable($table);
        $this->assertColumn($table, $primaryKey);
        if ($row === []) {
            throw new \InvalidArgumentException('Upsert row must not be empty.');
        }

        foreach (array_keys($row) as $column) {
            $this->assertColumn($table, $column);
        }

        $pkValue = (string) ($row[$primaryKey] ?? '');
        if ($this->violatesUniqueConstraints($table, $row, $pkValue)) {
            throw new \RuntimeException('Paymos database upsert violated unique constraint.');
        }

        $existing = $this->tables[$table][$pkValue] ?? [];
        $this->tables[$table][$pkValue] = $this->normalizeRow($table, array_merge($existing, $row));
    }

    public function selectOne(string $table, array $where, ?string $orderBy = null): ?array
    {
        $rows = $this->selectAll($table, $where, $orderBy, 1);

        return $rows[0] ?? null;
    }

    public function selectAll(
        string $table,
        array $where,
        ?string $orderBy = null,
        ?int $limit = null,
        array $gteWhere = [],
        array $lteWhere = [],
        array $gtWhere = [],
        array $notInWhere = [],
        ?array $keysetDesc = null
    ): array {
        $this->assertTable($table);
        if ($limit !== null && $limit < 1) {
            return [];
        }

        $matched = [];
        foreach ($this->tables[$table] as $row) {
            if (!$this->matchesPredicates($table, $row, $where, [], $lteWhere, $gteWhere, $gtWhere, $notInWhere, $keysetDesc)) {
                continue;
            }
            $matched[] = $row;
        }

        if ($orderBy !== null && trim($orderBy) !== '') {
            $specs = $this->parseOrderBy($table, $orderBy);
            usort($matched, static function (array $a, array $b) use ($specs): int {
                foreach ($specs as [$col, $dir]) {
                    $cmp = self::compareValues($a[$col] ?? null, $b[$col] ?? null);
                    if ($cmp !== 0) {
                        return $dir === 'DESC' ? -$cmp : $cmp;
                    }
                }
                return 0;
            });
        }

        if ($limit !== null && count($matched) > $limit) {
            return array_slice($matched, 0, $limit);
        }

        return array_values($matched);
    }

    public function updateWhere(string $table, array $values, array $where, array $lteWhere = []): int
    {
        $this->assertTable($table);
        if ($values === []) {
            throw new \InvalidArgumentException('Update values must not be empty.');
        }
        foreach (array_keys($values) as $column) {
            $this->assertColumn($table, $column);
        }

        $affected = 0;
        foreach ($this->tables[$table] as $pk => $row) {
            if (!$this->matchesPredicates($table, $row, $where, [], $lteWhere, [], [], [], null)) {
                continue;
            }
            $updated = array_merge($row, $values);
            if ($this->violatesUniqueConstraints($table, $updated, (string) $pk)) {
                throw new \RuntimeException('Paymos database update violated unique constraint.');
            }
            $this->tables[$table][$pk] = $updated;
            $affected++;
        }

        return $affected;
    }

    public function deleteWhere(
        string $table,
        array $where,
        array $ltWhere = [],
        ?int $limit = null,
        array $lteWhere = []
    ): int {
        $this->assertTable($table);
        if ($limit !== null && $limit < 1) {
            return 0;
        }

        $deleted = 0;
        foreach (array_keys($this->tables[$table]) as $pk) {
            $row = $this->tables[$table][$pk];
            if (!$this->matchesPredicates($table, $row, $where, $ltWhere, $lteWhere, [], [], [], null)) {
                continue;
            }
            unset($this->tables[$table][$pk]);
            $deleted++;
            if ($limit !== null && $deleted >= $limit) {
                break;
            }
        }

        return $deleted;
    }

    public function acquireNamedLock(string $name, int $timeoutSeconds = 10): bool
    {
        if (!empty($this->externalLocks[$name])) {
            return false;
        }
        $this->locks[$name] = true;

        return true;
    }

    public function ownsNamedLock(string $name): bool
    {
        return !empty($this->locks[$name]) && empty($this->externalLocks[$name]);
    }

    public function releaseNamedLock(string $name): void
    {
        unset($this->locks[$name]);
    }

    /**
     * Test helper: simulate a lock held by another worker (or lock loss).
     */
    public function setExternalLock(string $name, bool $held): void
    {
        if ($held) {
            $this->externalLocks[$name] = true;
            unset($this->locks[$name]);
        } else {
            unset($this->externalLocks[$name]);
        }
    }

    public function inTransaction(): bool
    {
        return $this->txSnapshots !== [];
    }

    public function beginTransaction(): void
    {
        $this->txSnapshots[] = $this->tables;
    }

    public function commit(): bool
    {
        if ($this->txSnapshots === []) {
            return false;
        }
        array_pop($this->txSnapshots);

        return true;
    }

    public function rollBack(): void
    {
        if ($this->txSnapshots === []) {
            return;
        }
        $snapshot = array_pop($this->txSnapshots);
        if (is_array($snapshot)) {
            $this->tables = $snapshot;
        }
    }

    /**
     * @return list<string>
     */
    public function tableNames(): array
    {
        return array_keys(self::ALLOWED_TABLES);
    }

    /**
     * @param array<string, scalar|null> $row
     * @return array<string, mixed>
     */
    private function normalizeRow(string $table, array $row): array
    {
        $normalized = [];
        foreach (self::ALLOWED_TABLES[$table] as $col) {
            $normalized[$col] = array_key_exists($col, $row) ? $row[$col] : null;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function violatesUniqueConstraints(string $table, array $row, ?string $ignorePk): bool
    {
        if ($table !== RefundIntentStore::TABLE) {
            return false;
        }

        foreach ($this->tables[$table] as $pk => $existing) {
            if ($ignorePk !== null && (string) $pk === $ignorePk) {
                continue;
            }
            if (
                isset($row['external_order_id'], $existing['external_order_id'])
                && (string) $row['external_order_id'] === (string) $existing['external_order_id']
            ) {
                return true;
            }
            if (
                isset($row['withdrawal_id'])
                && $row['withdrawal_id'] !== null
                && isset($existing['withdrawal_id'])
                && $existing['withdrawal_id'] !== null
                && (string) $row['withdrawal_id'] === (string) $existing['withdrawal_id']
            ) {
                return true;
            }
            if (
                isset($row['installation_id'], $row['request_token'], $existing['installation_id'], $existing['request_token'])
                && (string) $row['installation_id'] === (string) $existing['installation_id']
                && (string) $row['request_token'] === (string) $existing['request_token']
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>                                                       $row
     * @param array<string, scalar|null>                                                 $where
     * @param array<string, scalar>                                                      $ltWhere
     * @param array<string, scalar>                                                      $lteWhere
     * @param array<string, scalar>                                                      $gteWhere
     * @param array<string, scalar>                                                      $gtWhere
     * @param array<string, list<scalar>>                                                $notInWhere
     * @param array{columns: array{0: string, 1: string}, values: array{0: scalar, 1: scalar}}|null $keysetDesc
     */
    private function matchesPredicates(
        string $table,
        array $row,
        array $where,
        array $ltWhere,
        array $lteWhere,
        array $gteWhere,
        array $gtWhere,
        array $notInWhere,
        ?array $keysetDesc
    ): bool {
        foreach ($where as $col => $expected) {
            $this->assertColumn($table, $col);
            $actual = $row[$col] ?? null;
            if ($expected === null) {
                if ($actual !== null) {
                    return false;
                }
            } elseif ($actual === null || self::compareValues($actual, $expected) !== 0) {
                return false;
            }
        }

        foreach ($ltWhere as $col => $bound) {
            $this->assertColumn($table, $col);
            $actual = $row[$col] ?? null;
            if ($actual === null || self::compareValues($actual, $bound) >= 0) {
                return false;
            }
        }

        foreach ($lteWhere as $col => $bound) {
            $this->assertColumn($table, $col);
            $actual = $row[$col] ?? null;
            if ($actual === null || self::compareValues($actual, $bound) > 0) {
                return false;
            }
        }

        foreach ($gteWhere as $col => $bound) {
            $this->assertColumn($table, $col);
            $actual = $row[$col] ?? null;
            if ($actual === null || self::compareValues($actual, $bound) < 0) {
                return false;
            }
        }

        foreach ($gtWhere as $col => $bound) {
            $this->assertColumn($table, $col);
            $actual = $row[$col] ?? null;
            if ($actual === null || self::compareValues($actual, $bound) <= 0) {
                return false;
            }
        }

        foreach ($notInWhere as $col => $excluded) {
            $this->assertColumn($table, $col);
            $actual = $row[$col] ?? null;
            foreach ($excluded as $val) {
                if ($actual !== null && self::compareValues($actual, $val) === 0) {
                    return false;
                }
            }
        }

        if ($keysetDesc !== null) {
            $c1 = $keysetDesc['columns'][0];
            $c2 = $keysetDesc['columns'][1];
            $this->assertColumn($table, $c1);
            $this->assertColumn($table, $c2);
            $v1 = $keysetDesc['values'][0];
            $v2 = $keysetDesc['values'][1];
            $cmp1 = self::compareValues($row[$c1] ?? null, $v1);
            if ($cmp1 > 0) {
                return false;
            }
            if ($cmp1 === 0 && self::compareValues($row[$c2] ?? null, $v2) >= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function parseOrderBy(string $table, string $orderBy): array
    {
        $parts = array_filter(array_map('trim', explode(',', $orderBy)), static fn (string $p): bool => $p !== '');
        if ($parts === []) {
            throw new \InvalidArgumentException('Invalid ORDER BY clause.');
        }

        $specs = [];
        foreach ($parts as $part) {
            $tokens = preg_split('/\s+/', $part);
            if (!is_array($tokens) || count($tokens) < 1 || count($tokens) > 2) {
                throw new \InvalidArgumentException('Invalid ORDER BY segment.');
            }
            $col = $tokens[0];
            $this->assertColumn($table, $col);
            $dir = isset($tokens[1]) ? strtoupper($tokens[1]) : 'ASC';
            if (!in_array($dir, ['ASC', 'DESC'], true)) {
                throw new \InvalidArgumentException('Invalid ORDER BY direction.');
            }
            $specs[] = [$col, $dir];
        }

        return $specs;
    }

    private static function compareValues(mixed $a, mixed $b): int
    {
        if ($a === $b) {
            return 0;
        }
        if ($a === null) {
            return -1;
        }
        if ($b === null) {
            return 1;
        }
        if (is_int($a) && is_int($b)) {
            return $a <=> $b;
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a <=> $b;
        }
        if (is_numeric($a) && is_numeric($b) && !str_contains((string) $a, '-') && !str_contains((string) $b, '-')) {
            if (ctype_digit((string) $a) && ctype_digit((string) $b)) {
                return ((int) $a) <=> ((int) $b);
            }
        }

        return strcmp((string) $a, (string) $b);
    }

    private function assertTable(string $table): void
    {
        if (!isset(self::ALLOWED_TABLES[$table])) {
            throw new \InvalidArgumentException('Unknown Paymos database table: ' . $table);
        }
    }

    private function assertColumn(string $table, string $column): void
    {
        if (!in_array($column, self::ALLOWED_TABLES[$table], true)) {
            throw new \InvalidArgumentException('Unknown Paymos database column: ' . $column);
        }
    }
}
