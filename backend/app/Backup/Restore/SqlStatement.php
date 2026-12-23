<?php

namespace BitApps\FM\Backup\Restore;

\defined('ABSPATH') || exit();

/**
 * One statement of backup SQL, accepted only in a form the exporter writes: SET, DROP, CREATE TABLE, CREATE VIEW or INSERT of literal values.
 */
final class SqlStatement
{
    public const SET = 'set';

    public const DROP = 'drop';

    public const CREATE_TABLE = 'create_table';

    public const CREATE_VIEW = 'create_view';

    public const INSERT = 'insert';

    private const NAME = '`([A-Za-z0-9_$]{1,64})`';

    private const SET_RUNNABLE = [
        '/^SET NAMES [A-Za-z0-9_]+\z/',
        '/^SET foreign_key_checks = 0\z/',
        '/^SET time_zone = \'\+00:00\'\z/',
        '/^SET sql_mode = \'(NO_AUTO_VALUE_ON_ZERO)?\'\z/',
    ];

    private const SET_KNOWN = '/^SET sql_mode = \'[A-Z_,]*\'\z/';

    private const DROP_PATTERN = '/^DROP (TABLE|VIEW) IF EXISTS ' . self::NAME . '\z/';

    private const CREATE_TABLE_PATTERN = '/^CREATE TABLE ' . self::NAME . ' \(/';

    private const CREATE_VIEW_PATTERN = '/^CREATE (?:ALGORITHM=(?:UNDEFINED|MERGE|TEMPTABLE) )?(?:SQL SECURITY (?:DEFINER|INVOKER) )?VIEW ' . self::NAME . ' AS /';

    private const INSERT_PATTERN = '/^INSERT INTO ' . self::NAME . ' \((`(?:[^`]|``)+`(?:, `(?:[^`]|``)+`)*)\) VALUES /';

    private const TABLE_DENIED_WORDS = '/\b(SELECT|DIRECTORY|CONNECTION|UNION|INSERT_METHOD|PARTITION|TABLESPACE)\b/i';

    private const TABLE_ENGINE = '/\bENGINE\s*=\s*(\w+)/i';

    private const ALLOWED_ENGINES = ['innodb', 'myisam', 'aria', 'memory'];

    private const COLUMN_SEPARATOR = '`, `';

    private const VALUE_SEPARATOR = ', ';

    private const NULL_VALUE = 'NULL';

    private const HEX_PREFIX = '0x';

    private const HEX_DIGITS = '0123456789abcdefABCDEF';

    private string $sql;

    private string $kind;

    private ?string $table;

    private int $nameOffset;

    private bool $runnable;

    /**
     * Keeps the parsed parts.
     */
    private function __construct(string $sql, string $kind, ?string $table, int $nameOffset, bool $runnable)
    {
        $this->sql        = $sql;
        $this->kind       = $kind;
        $this->table      = $table;
        $this->nameOffset = $nameOffset;
        $this->runnable   = $runnable;
    }

    /**
     * Reads one statement (without its ";\n"), or throws DamagedSql for any form the exporter does not write.
     */
    public static function parse(string $sql): self
    {
        if (strncmp($sql, 'SET ', 4) === 0) {
            return self::set($sql);
        }

        foreach ([self::DROP_PATTERN => self::DROP, self::CREATE_TABLE_PATTERN => self::CREATE_TABLE, self::CREATE_VIEW_PATTERN => self::CREATE_VIEW, self::INSERT_PATTERN => self::INSERT] as $pattern => $kind) {
            if (preg_match($pattern, $sql, $match, PREG_OFFSET_CAPTURE) === 1) {
                $nameGroup = $kind === self::DROP ? 2 : 1;
                self::assertBody($kind, $sql, $match);

                return new self($sql, $kind, $match[$nameGroup][0], $match[$nameGroup][1], true);
            }
        }

        throw DamagedSql::because('a statement is not one a backup writes');
    }

    /**
     * Returns the kind: set, drop, create_table, create_view or insert.
     */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * Returns the statement text, without its ";\n".
     */
    public function sql(): string
    {
        return $this->sql;
    }

    /**
     * Returns the table or view name, or null for SET.
     */
    public function table(): ?string
    {
        return $this->table;
    }

    /**
     * Tells whether the statement may run; SET runs only for the session settings a backup needs.
     */
    public function runnable(): bool
    {
        return $this->runnable;
    }

    /**
     * Returns the statement with its table or view name replaced; quoted text and other names stay.
     */
    public function withTable(string $newName): string
    {
        return substr_replace($this->sql, $newName, $this->nameOffset, \strlen((string) $this->table));
    }

    /**
     * Reads a SET statement: known session settings only; sql_mode runs only when it is empty or NO_AUTO_VALUE_ON_ZERO.
     */
    private static function set(string $sql): self
    {
        foreach (self::SET_RUNNABLE as $pattern) {
            if (preg_match($pattern, $sql) === 1) {
                return new self($sql, self::SET, null, 0, true);
            }
        }

        if (preg_match(self::SET_KNOWN, $sql) === 1) {
            return new self($sql, self::SET, null, 0, false);
        }

        throw DamagedSql::because('a SET statement is not one a backup writes');
    }

    /**
     * Checks what follows the statement head: CREATE TABLE options, or INSERT values.
     */
    private static function assertBody(string $kind, string $sql, array $match): void
    {
        if ($kind === self::CREATE_TABLE) {
            self::assertTableDefinition($sql);
        }

        if ($kind === self::INSERT) {
            $columns = substr_count($match[2][0], self::COLUMN_SEPARATOR) + 1;
            self::assertTuples($sql, \strlen($match[0][0]), $columns);
        }
    }

    /**
     * Refuses CREATE TABLE options that read other data, reach other servers or write files elsewhere, and engines other than common local ones.
     */
    private static function assertTableDefinition(string $sql): void
    {
        $masked = SqlScan::masked($sql);
        if (preg_match(self::TABLE_DENIED_WORDS, $masked) === 1) {
            throw DamagedSql::because('a table uses an option a backup never writes');
        }

        if (preg_match(self::TABLE_ENGINE, $masked, $engine) === 1 && !\in_array(strtolower($engine[1]), self::ALLOWED_ENGINES, true)) {
            throw DamagedSql::because('a table uses an engine a backup never restores');
        }
    }

    /**
     * Checks the INSERT values: tuples of exactly $columns literals (NULL, quoted text or hex), "(a, b)" joined by ",".
     */
    private static function assertTuples(string $sql, int $at, int $columns): void
    {
        $length = \strlen($sql);
        do {
            $at = self::expect($sql, $at, '(');
            for ($value = 1; $value <= $columns; ++$value) {
                $at = self::literalEnd($sql, $at);
                if ($value < $columns) {
                    $at = self::expect($sql, $at, self::VALUE_SEPARATOR);
                }
            }

            $at = self::expect($sql, $at, ')');
        } while ($at < $length && ($at = self::expect($sql, $at, ',')) < $length);

        if ($at !== $length) {
            throw DamagedSql::because('an INSERT ends in the middle of its values');
        }
    }

    /**
     * Returns the index after one literal value starting at $at, or throws DamagedSql.
     */
    private static function literalEnd(string $sql, int $at): int
    {
        if (substr_compare($sql, self::NULL_VALUE, $at, \strlen(self::NULL_VALUE)) === 0) {
            return $at + \strlen(self::NULL_VALUE);
        }

        if (substr_compare($sql, self::HEX_PREFIX, $at, \strlen(self::HEX_PREFIX)) === 0) {
            $digits = strspn($sql, self::HEX_DIGITS, $at + \strlen(self::HEX_PREFIX));
            if ($digits > 0) {
                return $at + \strlen(self::HEX_PREFIX) + $digits;
            }
        }

        $end = ($sql[$at] ?? '') === SqlScan::QUOTE ? SqlScan::skipQuoted($sql, $at) : null;
        if ($end === null) {
            throw DamagedSql::because('an INSERT holds a value that is not plain data');
        }

        return $end;
    }

    /**
     * Returns the index after the expected text at $at, or throws DamagedSql.
     */
    private static function expect(string $sql, int $at, string $text): int
    {
        if (substr_compare($sql, $text, $at, \strlen($text)) !== 0) {
            throw DamagedSql::because('an INSERT holds a value that is not plain data');
        }

        return $at + \strlen($text);
    }
}
