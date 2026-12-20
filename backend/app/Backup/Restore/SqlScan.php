<?php

namespace BitApps\FM\Backup\Restore;

\defined('ABSPATH') || exit();

/**
 * Lexical helpers for backup SQL: where a quoted text or a backtick name ends, and the text with all quoted parts emptied.
 */
final class SqlScan
{
    public const QUOTE = "'";

    public const BACKTICK = '`';

    private const ESCAPE = '\\';

    /**
     * Returns the index right after the quoted part that opens at $start, or null when the text ends first.
     *
     * Text quotes take backslash escapes and a doubled quote; backtick names take only a doubled backtick.
     */
    public static function skipQuoted(string $text, int $start): ?int
    {
        $quote  = $text[$start];
        $stops  = $quote === self::QUOTE ? self::ESCAPE . self::QUOTE : self::BACKTICK;
        $length = \strlen($text);
        for ($at = $start + 1; ; $at += 2) {
            $at += strcspn($text, $stops, $at);
            if ($at + 1 >= $length) {
                return null;
            }

            if ($text[$at] !== self::ESCAPE && $text[$at + 1] !== $quote) {
                return $at + 1;
            }
        }
    }

    /**
     * Returns the text with every quoted text emptied to '' and every backtick name to ``, so keyword checks never see their content; a quote that ends the text masks the rest.
     */
    public static function masked(string $sql): string
    {
        $masked = '';
        $from   = 0;
        $length = \strlen($sql);
        while ($from < $length) {
            $at = $from + strcspn($sql, self::QUOTE . self::BACKTICK, $from);
            $masked .= substr($sql, $from, $at - $from);
            if ($at >= $length) {
                break;
            }

            $end = self::skipQuoted($sql, $at);
            $masked .= $sql[$at] . $sql[$at];
            $from = $end ?? $length;
        }

        return $masked;
    }
}
