<?php

namespace BitApps\FM\Http\Services\ZipJob;

\defined('ABSPATH') || exit();

/**
 * One byte range of a file (first and last byte, both included), read from a single-range "Range: bytes=" header.
 */
final class ByteRange
{
    private const SINGLE_RANGE = '/\Abytes=(\d*)-(\d*)\z/';

    private int $first;

    private int $last;

    /**
     * Holds a range that is known to fit the file.
     */
    private function __construct(int $first, int $last)
    {
        $this->first = $first;
        $this->last  = $last;
    }

    /**
     * Returns the range asked for, or null to send the whole file (no header, several ranges, or a form we do not read).
     *
     * Forms: "bytes=a-b", "bytes=a-" (to the end) and "bytes=-n" (the last n bytes); a last byte past the end is cut.
     *
     * @throws UnsatisfiableRangeException when the range starts past the end, ends before it starts, or is empty
     */
    public static function fromHeader(string $header, int $size): ?self
    {
        if (preg_match(self::SINGLE_RANGE, trim($header), $match) !== 1 || ($match[1] === '' && $match[2] === '')) {
            return null;
        }

        if ($match[1] === '') {
            return self::suffix((int) $match[2], $size);
        }

        $first = (int) $match[1];
        $last  = $match[2] === '' ? $size - 1 : (int) $match[2];
        if ($first >= $size || $last < $first) {
            throw new UnsatisfiableRangeException();
        }

        return new self($first, min($last, $size - 1));
    }

    /**
     * Returns the first byte to send.
     */
    public function first(): int
    {
        return $this->first;
    }

    /**
     * Returns how many bytes the range holds.
     */
    public function length(): int
    {
        return $this->last - $this->first + 1;
    }

    /**
     * Returns the Content-Range header value for a file of this size.
     */
    public function contentRange(int $size): string
    {
        return 'bytes ' . $this->first . '-' . $this->last . '/' . $size;
    }

    /**
     * Returns the range of the last bytes of the file.
     */
    private static function suffix(int $length, int $size): self
    {
        if ($length === 0 || $size === 0) {
            throw new UnsatisfiableRangeException();
        }

        return new self(max(0, $size - $length), $size - 1);
    }
}
