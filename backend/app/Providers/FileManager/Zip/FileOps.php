<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

/**
 * File operations that check every result and throw on failure, so a full disk never yields a broken zip.
 */
final class FileOps
{
    public const PRIVATE_DIR_MODE = 0700;

    public const PRIVATE_FILE_MODE = 0600;

    /**
     * Creates a folder (and missing parents), or reuses it, so that only the owner can enter it.
     */
    public static function makePrivateDir(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, self::PRIVATE_DIR_MODE, true)) {
            throw new ZipWriterException('Could not create the folder ' . $path);
        }

        if (!chmod($path, self::PRIVATE_DIR_MODE)) {
            throw new ZipWriterException('Could not set safe permissions on ' . $path);
        }
    }

    /**
     * Creates or empties a file that only the owner can read, and opens it.
     *
     * @return resource
     */
    public static function createPrivateFile(string $path, string $mode)
    {
        $handle = self::open($path, $mode);
        self::chmodPrivate($path);

        return $handle;
    }

    /**
     * Replaces a private file in one step (temp file + rename), so a killed process never leaves half a file.
     */
    public static function putPrivateFile(string $path, string $contents): void
    {
        $temp   = $path . '.tmp';
        $handle = self::createPrivateFile($temp, 'wb');

        try {
            self::write($handle, $contents);
            self::flush($handle);
        } finally {
            self::close($handle);
        }

        if (!rename($temp, $path)) {
            throw new ZipWriterException('Could not replace the file ' . $path);
        }
    }

    /**
     * Opens a file.
     *
     * @return resource
     */
    public static function open(string $path, string $mode)
    {
        $handle = fopen($path, $mode);
        if ($handle === false) {
            throw new ZipWriterException('Could not open the file ' . $path);
        }

        return $handle;
    }

    /**
     * Writes all bytes or throws.
     *
     * @param resource $handle
     */
    public static function write($handle, string $data): void
    {
        if (fwrite($handle, $data) !== \strlen($data)) {
            throw new ZipWriterException('Could not write to a zip job file; the disk may be full.');
        }
    }

    /**
     * Reads exactly $length bytes or throws when the file ends early.
     *
     * @param resource $handle
     */
    public static function readExactly($handle, int $length): string
    {
        $data = '';
        while (\strlen($data) < $length) {
            $part = fread($handle, $length - \strlen($data));
            if ($part === false || $part === '') {
                throw new ZipWriterException('A source file became shorter while it was zipped.');
            }

            $data .= $part;
        }

        return $data;
    }

    /**
     * Moves the file position to an absolute offset.
     *
     * @param resource $handle
     */
    public static function seek($handle, int $offset): void
    {
        if (fseek($handle, $offset) !== 0) {
            throw new ZipWriterException('Could not move to offset ' . $offset . ' in a zip job file.');
        }
    }

    /**
     * Moves the file position to the end.
     *
     * @param resource $handle
     */
    public static function seekEnd($handle): void
    {
        if (fseek($handle, 0, SEEK_END) !== 0) {
            throw new ZipWriterException('Could not move to the end of a zip job file.');
        }
    }

    /**
     * Returns the current file position.
     *
     * @param resource $handle
     */
    public static function tell($handle): int
    {
        $position = ftell($handle);
        if ($position === false) {
            throw new ZipWriterException('Could not read the position in a zip job file.');
        }

        return $position;
    }

    /**
     * Returns the current file size.
     *
     * @param resource $handle
     */
    public static function size($handle): int
    {
        $stat = fstat($handle);
        if ($stat === false) {
            throw new ZipWriterException('Could not read the size of a zip job file.');
        }

        return $stat['size'];
    }

    /**
     * Cuts the file to the given size.
     *
     * @param resource $handle
     */
    public static function truncate($handle, int $size): void
    {
        if (!ftruncate($handle, $size)) {
            throw new ZipWriterException('Could not cut a zip job file back to ' . $size . ' bytes.');
        }
    }

    /**
     * Pushes buffered writes to the operating system.
     *
     * @param resource $handle
     */
    public static function flush($handle): void
    {
        if (!fflush($handle)) {
            throw new ZipWriterException('Could not flush a zip job file; the disk may be full.');
        }
    }

    /**
     * Closes the file.
     *
     * @param resource $handle
     */
    public static function close($handle): void
    {
        if (!fclose($handle)) {
            throw new ZipWriterException('Could not close a zip job file.');
        }
    }

    /**
     * Copies exactly $length bytes from the current position of one file to another.
     *
     * @param resource $from
     * @param resource $to
     */
    public static function copy($from, $to, int $length): void
    {
        if (stream_copy_to_stream($from, $to, $length) !== $length) {
            throw new ZipWriterException('Could not copy data inside a zip job; the disk may be full.');
        }
    }

    /**
     * Limits a file to its owner where the host supports file modes.
     */
    private static function chmodPrivate(string $path): void
    {
        if (!chmod($path, self::PRIVATE_FILE_MODE)) {
            throw new ZipWriterException('Could not set safe permissions on ' . $path);
        }
    }
}
