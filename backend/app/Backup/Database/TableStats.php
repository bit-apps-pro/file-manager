<?php

namespace BitApps\FM\Backup\Database;

\defined('ABSPATH') || exit();

/**
 * One exported table or view and the number of rows written for it.
 */
final class TableStats
{
    private string $name;

    private string $type;

    private int $rows;

    /**
     * Keeps the values.
     */
    public function __construct(string $name, string $type, int $rows)
    {
        $this->name = $name;
        $this->type = $type;
        $this->rows = $rows;
    }

    /**
     * Rebuilds stats from toArray() output.
     */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['name'], (string) $data['type'], (int) $data['rows']);
    }

    /**
     * Returns the stats as a plain array.
     *
     * @return array{name: string, type: string, rows: int}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'type' => $this->type, 'rows' => $this->rows];
    }
}
