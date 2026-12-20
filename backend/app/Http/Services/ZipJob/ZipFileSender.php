<?php

namespace BitApps\FM\Http\Services\ZipJob;

use BitApps\FM\Providers\FileManager\Zip\FinishedZip;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;
use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Sends a finished zip as a download: the whole file (200) or one byte range (206), in chunks, never all in memory.
 */
final class ZipFileSender
{
    public const CHUNK_BYTES = 8 * 1024 * 1024;

    private const CONTENT_TYPE = 'application/zip';

    private DownloadOutput $output;

    private int $chunkBytes;

    /**
     * Sends to the given output, in chunks of the given size.
     */
    public function __construct(DownloadOutput $output, int $chunkBytes = self::CHUNK_BYTES)
    {
        $this->output     = $output;
        $this->chunkBytes = $chunkBytes;
    }

    /**
     * Sends the zip; a Range header is used only when If-Range is absent or matches the zip's ETag.
     *
     * @throws ZipWriterException before any output, when the zip file cannot be read
     * @throws RuntimeException   after the headers, when a read fails (the client sees a short download)
     */
    public function send(FinishedZip $zip, string $rangeHeader = '', string $ifRange = ''): void
    {
        $handle = @fopen($zip->path(), 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions -- stream a large file.
        if ($handle === false) {
            throw new ZipWriterException('The finished zip cannot be read.');
        }

        try {
            $rangeHeader = ($ifRange === '' || $ifRange === $zip->etag()) ? $rangeHeader : '';
            $this->sendOpenFile($handle, self::size($handle), $zip, $rangeHeader);
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions
        }
    }

    /**
     * Returns the size of the open file.
     *
     * @param resource $handle
     *
     * @throws ZipWriterException when the size is unknown
     */
    private static function size($handle): int
    {
        $stat = fstat($handle);
        if ($stat === false) {
            throw new ZipWriterException('The finished zip cannot be read.');
        }

        return (int) $stat['size'];
    }

    /**
     * Sends the headers and the body for the requested range, or a bare 416.
     *
     * @param resource $handle
     */
    private function sendOpenFile($handle, int $size, FinishedZip $zip, string $rangeHeader): void
    {
        $headers = $this->headers($zip);

        try {
            $range = ByteRange::fromHeader($rangeHeader, $size);
        } catch (UnsatisfiableRangeException $e) {
            $this->output->begin(416, ['Content-Length' => '0', 'Content-Range' => 'bytes */' . $size] + $headers);

            return;
        }

        if ($range === null) {
            $this->output->begin(200, ['Content-Length' => (string) $size] + $headers);
            $this->copy($handle, 0, $size);

            return;
        }

        $this->output->begin(206, ['Content-Length' => (string) $range->length(), 'Content-Range' => $range->contentRange($size)] + $headers);
        $this->copy($handle, $range->first(), $range->length());
    }

    /**
     * Returns the headers every answer carries.
     *
     * @return array<string, string>
     */
    private function headers(FinishedZip $zip): array
    {
        return [
            'Content-Type'           => self::CONTENT_TYPE,
            'Content-Disposition'    => ContentDisposition::attachment($zip->fileName()),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'no-store',
            'Accept-Ranges'          => 'bytes',
            'ETag'                   => $zip->etag(),
        ];
    }

    /**
     * Copies length bytes from the offset to the output, one chunk at a time.
     *
     * @param resource $handle
     */
    private function copy($handle, int $offset, int $length): void
    {
        if (fseek($handle, $offset) !== 0) {
            throw new RuntimeException('Could not seek in the finished zip.');
        }

        while ($length > 0) {
            $chunk = fread($handle, min($this->chunkBytes, $length)); // phpcs:ignore WordPress.WP.AlternativeFunctions
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Short read while sending the finished zip.');
            }

            $this->output->write($chunk);
            $length -= \strlen($chunk);
        }
    }
}
