<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Backup\Manifest;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * What one restore brings back: the database, the files, or both, as far as the backup holds them; plus the safety backup and trust choices.
 */
final class RestoreOptions
{
    public const NAMES = ['database', 'files', 'safetyBackup', 'trustUnsigned'];

    private const DEFAULTS = ['database' => true, 'files' => true, 'safetyBackup' => true, 'trustUnsigned' => false];

    private const FILE_SOURCES = [SiteSources::CONTENT, SiteSources::UPLOADS];

    private bool $database;

    /**
     * @var string[]
     */
    private array $sources;

    private bool $safetyBackup;

    private bool $trustUnsigned;

    /**
     * Keeps the choices.
     *
     * @param string[] $sources the file sources to restore
     */
    private function __construct(bool $database, array $sources, bool $safetyBackup, bool $trustUnsigned)
    {
        $this->database      = $database;
        $this->sources       = $sources;
        $this->safetyBackup  = $safetyBackup;
        $this->trustUnsigned = $trustUnsigned;
    }

    /**
     * Builds the choices from request or ability input and drops what the backup does not hold, or throws InvalidArgumentException.
     */
    public static function fromInput(array $input, Manifest $manifest): self
    {
        $unknown = array_diff(array_keys($input), self::NAMES);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown restore option: ' . implode(', ', $unknown));
        }

        $choices    = array_map(static fn ($value): bool => filter_var($value, FILTER_VALIDATE_BOOLEAN), $input + self::DEFAULTS);
        $partSource = array_unique(array_column($manifest->parts(), 'source'));
        $database   = $choices['database'] && \in_array(BackupPaths::DATABASE, $partSource, true);
        $sources    = $choices['files'] ? array_values(array_intersect(self::FILE_SOURCES, $partSource)) : [];
        if (!$database && $sources === []) {
            throw new InvalidArgumentException('Choose the database, the files, or both.');
        }

        return new self($database, $sources, $choices['safetyBackup'], $choices['trustUnsigned']);
    }

    /**
     * Rebuilds the choices from toArray() output.
     */
    public static function fromArray(array $data): self
    {
        return new self((bool) $data['database'], array_map('strval', (array) $data['sources']), (bool) $data['safetyBackup'], (bool) $data['trustUnsigned']);
    }

    /**
     * Returns the choices as a plain array.
     */
    public function toArray(): array
    {
        return ['database' => $this->database, 'sources' => $this->sources, 'safetyBackup' => $this->safetyBackup, 'trustUnsigned' => $this->trustUnsigned];
    }

    /**
     * Tells whether the database is restored.
     */
    public function database(): bool
    {
        return $this->database;
    }

    /**
     * Tells whether any files are restored.
     */
    public function files(): bool
    {
        return $this->sources !== [];
    }

    /**
     * Returns the file sources to restore, in backup order.
     *
     * @return string[]
     */
    public function sources(): array
    {
        return $this->sources;
    }

    /**
     * Returns every part source the restore reads: the database and the chosen file sources.
     *
     * @return string[]
     */
    public function partSources(): array
    {
        return $this->database ? array_merge([BackupPaths::DATABASE], $this->sources) : $this->sources;
    }

    /**
     * Returns the manifest parts of the chosen sources, in manifest order.
     */
    public function selectParts(array $parts): array
    {
        return array_values(array_filter($parts, fn (array $part): bool => \in_array($part['source'], $this->partSources(), true)));
    }

    /**
     * Tells whether a safety backup runs first.
     */
    public function safetyBackup(): bool
    {
        return $this->safetyBackup;
    }

    /**
     * Tells whether the admin chose to trust a backup whose signature does not match.
     */
    public function trustUnsigned(): bool
    {
        return $this->trustUnsigned;
    }
}
