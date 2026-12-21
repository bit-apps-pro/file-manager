<?php

namespace BitApps\FM\Backup\Restore;

\defined('ABSPATH') || exit();

/**
 * Keeps foreign key and check constraint names free while a restore stages tables next to the live ones.
 *
 * Constraint names are unique per database, so a staged table cannot reuse the live names. Generated names
 * (<table>_ibfk_N, <table>_chk_N) get the staged table's name, and MySQL renames them back with the table. Other
 * names get a temporary name that the restore gives back after the old tables are dropped.
 */
final class ConstraintNames
{
    private const CONSTRAINT = 'CONSTRAINT';

    private const REFERENCES = 'REFERENCES';

    private const KEYWORD_BEFORE = '/\b(' . self::CONSTRAINT . '|' . self::REFERENCES . ') \z/';

    private const KEYWORD_WINDOW = 12;

    private const SCHEMA_SEPARATOR = '.';

    private const GENERATED_SUFFIX = '/\A_(ibfk|chk)_\d+\z/';

    private const TEMPORARY_SUFFIX = '_c';

    private const DEFINITION_LINE = '/^\s*CONSTRAINT `((?:[^`]|``)+)` (FOREIGN KEY|CHECK) (.*?),?$/m';

    private const DROP = ['FOREIGN KEY' => 'DROP FOREIGN KEY', 'CHECK' => 'DROP CONSTRAINT'];

    /**
     * Returns the staged CREATE TABLE with free constraint names and staged referenced tables, and the temporary names mapped to the custom ones.
     *
     * @param callable(string): ?string $stagedTable the staged name of a referenced table, or null to keep the name
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public static function stage(string $sql, string $table, string $stagedName, callable $stagedTable): array
    {
        $custom  = [];
        $renamed = self::renameNames($sql, function (string $keyword, string $name, bool $qualified) use ($table, $stagedName, $stagedTable, &$custom): string {
            if ($keyword === self::REFERENCES) {
                return $qualified ? $name : ($stagedTable($name) ?? $name);
            }

            $suffix = strncmp($name, $table, \strlen($table)) === 0 ? substr($name, \strlen($table)) : '';
            if (preg_match(self::GENERATED_SUFFIX, $suffix) === 1) {
                return $stagedName . $suffix;
            }

            $temporary          = $stagedName . self::TEMPORARY_SUFFIX . (\count($custom) + 1);
            $custom[$temporary] = $name;

            return $temporary;
        });

        return [$renamed, $custom];
    }

    /**
     * Returns the ALTER TABLE clauses that give the custom names back, for the temporary names still in the table definition.
     *
     * @param array<string, string> $custom temporary name => custom name
     *
     * @return string[]
     */
    public static function restoreClauses(string $definition, array $custom): array
    {
        preg_match_all(self::DEFINITION_LINE, $definition, $lines, PREG_SET_ORDER);
        $clauses = [];
        foreach ($lines as [, $name, $kind, $body]) {
            if (isset($custom[$name])) {
                $clauses[] = self::DROP[$kind] . ' `' . $name . '`';
                $clauses[] = 'ADD CONSTRAINT `' . $custom[$name] . '` ' . $kind . ' ' . $body;
            }
        }

        return $clauses;
    }

    /**
     * Returns the SQL with each backtick name after CONSTRAINT or REFERENCES passed through $rename; quoted text never matches.
     *
     * @param callable(string, string, bool): string $rename gets the keyword, the name and whether a schema-qualified name follows
     */
    private static function renameNames(string $sql, callable $rename): string
    {
        $out    = '';
        $from   = 0;
        $length = \strlen($sql);
        while ($from < $length) {
            $at = $from + strcspn($sql, SqlScan::QUOTE . SqlScan::BACKTICK, $from);
            $out .= substr($sql, $from, $at - $from);
            if ($at >= $length) {
                break;
            }

            $end    = SqlScan::skipQuoted($sql, $at) ?? $length;
            $quoted = substr($sql, $at, $end - $at);
            if ($sql[$at] === SqlScan::BACKTICK && $end < $length && preg_match(self::KEYWORD_BEFORE, substr($out, -self::KEYWORD_WINDOW), $keyword) === 1) {
                $quoted = SqlScan::BACKTICK . $rename($keyword[1], substr($quoted, 1, -1), $sql[$end] === self::SCHEMA_SEPARATOR) . SqlScan::BACKTICK;
            }

            $out .= $quoted;
            $from = $end;
        }

        return $out;
    }
}
