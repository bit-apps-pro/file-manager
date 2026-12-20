<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Database\DatabaseReader;

use RuntimeException;

/**
 * A database kept in arrays, recording row queries, for exporter tests.
 */
final class FakeDatabase implements DatabaseReader
{
    /**
     * @var array<string, array{type: string, create: string, columns: array, key: ?string, order: string[], rows: array}>
     */
    public array $objects = [];

    /**
     * @var string[] row queries as "table:after" or "table@offset"
     */
    public array $queries = [];

    /**
     * @var array<int, array{0: string, 1: string}>
     */
    public array $unsupported = [];

    public ?RuntimeException $unsupportedError = null;

    /**
     * How many times the export zone was entered, and whether any rows were read outside it.
     */
    public int $zoneEntries = 0;

    public bool $readOutsideZone = false;

    private bool $inZone = false;

    /**
     * Adds a table with its columns (name => [binary, generated]) and rows.
     */
    public function addTable(string $name, array $columns, array $rows, ?string $key = 'id', array $order = []): void
    {
        $this->objects[$name] = ['type' => 'table', 'create' => 'CREATE TABLE `' . $name . '` (x)', 'columns' => $columns, 'key' => $key, 'order' => $order, 'rows' => $rows];
    }

    /**
     * Adds a view.
     */
    public function addView(string $name): void
    {
        $this->objects[$name] = ['type' => 'view', 'create' => 'CREATE VIEW `' . $name . '` AS select 1', 'columns' => [], 'key' => null, 'order' => [], 'rows' => []];
    }

    public function objects(): array
    {
        return array_map(static fn (string $name, array $o): array => ['name' => $name, 'type' => $o['type']], array_keys($this->objects), $this->objects);
    }

    public function createStatement(string $name, string $type): ?string
    {
        return $this->objects[$name]['create'] ?? null;
    }

    public function columns(string $table): array
    {
        $columns = [];
        foreach ($this->objects[$table]['columns'] ?? [] as $name => [$binary, $generated]) {
            $columns[] = ['name' => $name, 'binary' => $binary, 'generated' => $generated];
        }

        return $columns;
    }

    public function integerKey(string $table): ?string
    {
        return $this->objects[$table]['key'] ?? null;
    }

    public function orderColumns(string $table): array
    {
        return $this->objects[$table]['order'] ?? [];
    }

    public function inExportZone(callable $work)
    {
        ++$this->zoneEntries;
        $this->inZone = true;

        try {
            return $work();
        } finally {
            $this->inZone = false;
        }
    }

    public function rowsAfterKey(string $table, array $columns, string $key, ?string $after, int $limit): ?array
    {
        $this->readOutsideZone = $this->readOutsideZone || !$this->inZone;
        $this->queries[]       = $table . ':' . ($after ?? '-');
        if (!isset($this->objects[$table])) {
            return null;
        }

        $rows = array_values(array_filter($this->objects[$table]['rows'], static fn (array $row): bool => $after === null || (int) $row[$key] > (int) $after));

        return self::pick(\array_slice($rows, 0, $limit), $columns);
    }

    public function rowsAtOffset(string $table, array $columns, array $order, int $offset, int $limit): ?array
    {
        $this->readOutsideZone = $this->readOutsideZone || !$this->inZone;
        $this->queries[]       = $table . '@' . $offset;
        if (!isset($this->objects[$table])) {
            return null;
        }

        return self::pick(\array_slice($this->objects[$table]['rows'], $offset, $limit), $columns);
    }

    public function rowSizesAfterKey(string $table, array $columns, string $key, ?string $after, int $limit): ?array
    {
        if (!isset($this->objects[$table])) {
            return null;
        }

        $rows = array_values(array_filter($this->objects[$table]['rows'], static fn (array $row): bool => $after === null || (int) $row[$key] > (int) $after));

        return self::sizes(\array_slice($rows, 0, $limit), $columns);
    }

    public function rowSizesAtOffset(string $table, array $columns, array $order, int $offset, int $limit): ?array
    {
        if (!isset($this->objects[$table])) {
            return null;
        }

        return self::sizes(\array_slice($this->objects[$table]['rows'], $offset, $limit), $columns);
    }

    public function quote(string $value): string
    {
        return "'" . strtr($value, ['\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z']) . "'";
    }

    public function charset(): string
    {
        return 'utf8mb4';
    }

    public function unsupportedObjects(): array
    {
        if ($this->unsupportedError !== null) {
            throw $this->unsupportedError;
        }

        return $this->unsupported;
    }

    public function estimatedBytes(): int
    {
        return 1000;
    }

    /**
     * Returns the byte size of each row: the summed length of the chosen columns.
     */
    private static function sizes(array $rows, array $columns): array
    {
        return array_map(static fn (array $row): int => array_sum(array_map('strlen', array_map('strval', self::pick([$row], $columns)[0]))), $rows);
    }

    private static function pick(array $rows, array $columns): array
    {
        return array_map(static fn (array $row): array => array_intersect_key($row, array_flip($columns)), $rows);
    }
}
