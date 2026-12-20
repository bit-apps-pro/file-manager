<?php

namespace BitApps\FM\Backup;

use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * What one backup holds and where it goes; part size and skip patterns come from the saved settings, never from a request.
 */
final class BackupOptions
{
    private int $driveId;

    private bool $database;

    private bool $files;

    private bool $core;

    private bool $wpConfig;

    private bool $pauseSite;

    /**
     * @var string[]
     */
    private array $skipPatterns;

    private int $partSize;

    /**
     * Keeps the options; core and wp-config.php count only with files.
     *
     * @param string[] $skipPatterns
     */
    public function __construct(int $driveId, bool $database, bool $files, bool $core, bool $wpConfig, bool $pauseSite, array $skipPatterns, int $partSize)
    {
        $this->driveId      = $driveId;
        $this->database     = $database;
        $this->files        = $files;
        $this->core         = $files && $core;
        $this->wpConfig     = $files && $wpConfig;
        $this->pauseSite    = $pauseSite;
        $this->skipPatterns = $skipPatterns;
        $this->partSize     = $partSize;
    }

    /**
     * Builds options from a request or ability input, or throws InvalidArgumentException with a message for the admin.
     */
    public static function fromInput(array $input, BackupSettings $settings): self
    {
        $driveId = filter_var($input['driveId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($driveId === false) {
            throw new InvalidArgumentException('Choose a drive for the backup.');
        }

        $options = new self(
            $driveId,
            self::flag($input, 'database'),
            self::flag($input, 'files'),
            self::flag($input, 'core'),
            self::flag($input, 'wpConfig'),
            self::flag($input, 'pauseSite'),
            $settings->get()['skipPatterns'],
            $settings->partSizeBytes()
        );
        if (!$options->database && !$options->files) {
            throw new InvalidArgumentException('Choose the database, the files, or both.');
        }

        return $options;
    }

    /**
     * Rebuilds options from toArray() output.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['driveId'],
            (bool) $data['database'],
            (bool) $data['files'],
            (bool) $data['core'],
            (bool) $data['wpConfig'],
            (bool) $data['pauseSite'],
            array_map('strval', (array) $data['skipPatterns']),
            (int) $data['partSize']
        );
    }

    /**
     * Returns the options as a plain array.
     */
    public function toArray(): array
    {
        return [
            'driveId'      => $this->driveId,
            'database'     => $this->database,
            'files'        => $this->files,
            'core'         => $this->core,
            'wpConfig'     => $this->wpConfig,
            'pauseSite'    => $this->pauseSite,
            'skipPatterns' => $this->skipPatterns,
            'partSize'     => $this->partSize,
        ];
    }

    /**
     * Returns the drive ID.
     */
    public function driveId(): int
    {
        return $this->driveId;
    }

    /**
     * Tells whether the database is backed up.
     */
    public function database(): bool
    {
        return $this->database;
    }

    /**
     * Tells whether site files are backed up.
     */
    public function files(): bool
    {
        return $this->files;
    }

    /**
     * Tells whether WordPress core files are backed up.
     */
    public function core(): bool
    {
        return $this->core;
    }

    /**
     * Tells whether wp-config.php is backed up.
     */
    public function wpConfig(): bool
    {
        return $this->wpConfig;
    }

    /**
     * Tells whether the site is paused during the database export.
     */
    public function pauseSite(): bool
    {
        return $this->pauseSite;
    }

    /**
     * Returns the admin's skip patterns.
     *
     * @return string[]
     */
    public function skipPatterns(): array
    {
        return $this->skipPatterns;
    }

    /**
     * Returns the size of one backup part in bytes.
     */
    public function partSize(): int
    {
        return $this->partSize;
    }

    /**
     * Reads a yes/no input value; a missing or unreadable value is no.
     */
    private static function flag(array $input, string $key): bool
    {
        return filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
