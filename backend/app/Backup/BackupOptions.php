<?php

namespace BitApps\FM\Backup;

use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * What one backup holds and where it goes; part size and skip patterns come from the saved settings, never from a request.
 */
final class BackupOptions
{
    private const RETIRED_INPUTS = ['core', 'wpConfig'];

    private int $driveId;

    private bool $database;

    private bool $files;

    private bool $pauseSite;

    /**
     * @var string[]
     */
    private array $skipPatterns;

    private int $partSize;

    private bool $encrypt;

    /**
     * Keeps the options.
     *
     * @param string[] $skipPatterns
     */
    public function __construct(int $driveId, bool $database, bool $files, bool $pauseSite, array $skipPatterns, int $partSize, bool $encrypt = false)
    {
        $this->driveId      = $driveId;
        $this->database     = $database;
        $this->files        = $files;
        $this->pauseSite    = $pauseSite;
        $this->skipPatterns = $skipPatterns;
        $this->partSize     = $partSize;
        $this->encrypt      = $encrypt;
    }

    /**
     * Builds options from a request or ability input, or throws InvalidArgumentException with a message for the admin; core files and wp-config.php are never backed up.
     */
    public static function fromInput(array $input, BackupSettings $settings): self
    {
        if (array_intersect(self::RETIRED_INPUTS, array_keys($input)) !== []) {
            throw new InvalidArgumentException('A backup holds only the database and wp-content.');
        }

        $driveId = filter_var($input['driveId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($driveId === false) {
            throw new InvalidArgumentException('Choose a drive for the backup.');
        }

        $options = new self(
            $driveId,
            self::flag($input, 'database'),
            self::flag($input, 'files'),
            self::flag($input, 'pauseSite'),
            $settings->get()['skipPatterns'],
            $settings->partSizeBytes(),
            $settings->get()['encrypt']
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
            (bool) $data['pauseSite'],
            array_map('strval', (array) $data['skipPatterns']),
            (int) $data['partSize'],
            (bool) ($data['encrypt'] ?? false)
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
            'pauseSite'    => $this->pauseSite,
            'skipPatterns' => $this->skipPatterns,
            'partSize'     => $this->partSize,
            'encrypt'      => $this->encrypt,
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
     * Tells whether the backup parts are encrypted; it comes from the saved settings, never from the input.
     */
    public function encrypt(): bool
    {
        return $this->encrypt;
    }

    /**
     * Reads a yes/no input value; a missing or unreadable value is no.
     */
    private static function flag(array $input, string $key): bool
    {
        return filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
