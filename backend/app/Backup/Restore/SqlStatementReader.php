<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Providers\FileManager\Zip\FileOps;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

/**
 * Reads backup SQL one statement at a time from a byte offset: a statement ends at ";\n" outside quotes, and only one statement is held in memory.
 *
 * Comments and a ";" that is not followed by a new line are refused, so no second statement can hide in a line.
 */
final class SqlStatementReader
{
    public const MAX_STATEMENT_BYTES = 32 * 1048576;

    private const READ_CHUNK = 1048576;

    private const END = ";\n";

    private const PLAIN_STOPS = "'`;#-/";

    /**
     * @var resource
     */
    private $handle;

    private string $buffer = '';

    private int $bufferOffset;

    private int $scanned = 0;

    /**
     * Opens the file at a statement start.
     */
    public function __construct(string $file, int $offset)
    {
        $this->handle       = FileOps::open($file, 'rb');
        $this->bufferOffset = $offset;
        FileOps::seek($this->handle, $offset);
    }

    /**
     * Closes the file.
     */
    public function __destruct()
    {
        FileOps::close($this->handle);
    }

    /**
     * Returns the next statement, null at the end of the file, or throws DamagedSql.
     */
    public function next(): ?SqlStatement
    {
        while (($end = $this->findEnd()) === null) {
            if (\strlen($this->buffer) > self::MAX_STATEMENT_BYTES) {
                throw DamagedSql::because('a statement is too large');
            }

            $chunk = (string) fread($this->handle, self::READ_CHUNK);
            if ($chunk === '') {
                if ($this->buffer === '') {
                    return null;
                }

                throw DamagedSql::because('the last statement has no end');
            }

            $this->buffer .= $chunk;
        }

        if ($end > self::MAX_STATEMENT_BYTES) {
            throw DamagedSql::because('a statement is too large');
        }

        $sql          = substr($this->buffer, 0, $end);
        $this->buffer = (string) substr($this->buffer, $end + \strlen(self::END));
        $this->bufferOffset += $end + \strlen(self::END);
        $this->scanned = 0;

        return SqlStatement::parse($sql);
    }

    /**
     * Returns the file offset where the next statement starts.
     */
    public function offset(): int
    {
        return $this->bufferOffset;
    }

    /**
     * Returns where the first statement in the buffer ends, or null when more text is needed; throws DamagedSql for a comment or a second statement.
     */
    private function findEnd(): ?int
    {
        $text   = $this->buffer;
        $length = \strlen($text);
        $at     = $this->scanned;
        while (($at += strcspn($text, self::PLAIN_STOPS, $at)) < $length) {
            if ($at + 1 >= $length) {
                break;
            }

            $char = $text[$at];
            if ($char === SqlScan::QUOTE || $char === SqlScan::BACKTICK) {
                $end = SqlScan::skipQuoted($text, $at);
                if ($end === null) {
                    break;
                }

                $at = $end;

                continue;
            }

            if ($char === ';') {
                if ($text[$at + 1] !== "\n") {
                    throw DamagedSql::because('two statements share one line');
                }

                return $at;
            }

            if ($char === '#' || ($char === '-' && $text[$at + 1] === '-') || ($char === '/' && $text[$at + 1] === '*')) {
                throw DamagedSql::because('the file holds a comment');
            }

            ++$at;
        }

        $this->scanned = min($at, $length);

        return null;
    }
}
