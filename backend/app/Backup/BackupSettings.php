<?php

namespace BitApps\FM\Backup;

use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * The saved backup preferences: part size, the admin's skip patterns and whether new backups are encrypted, in one non-autoloaded option.
 */
final class BackupSettings
{
    public const OPTION = 'bitapps_fm_backup_settings';

    public const DEFAULT_PART_MB = 500;

    public const MIN_PART_MB = 100;

    public const MAX_PART_MB = 2000;

    public const MAX_PATTERNS = 50;

    public const MAX_PATTERN_LENGTH = 200;

    public const BYTES_PER_MB = 1048576;

    /**
     * Returns the saved settings; a missing or broken value reads as the defaults.
     *
     * @return array{partSizeMb: int, skipPatterns: string[], encrypt: bool}
     */
    public function get(): array
    {
        try {
            return self::clean((array) get_option(self::OPTION, []));
        } catch (InvalidArgumentException $e) {
            return self::defaults();
        }
    }

    /**
     * Validates and saves the settings, and returns the clean values.
     *
     * @throws InvalidArgumentException with a message for the admin
     *
     * @return array{partSizeMb: int, skipPatterns: string[], encrypt: bool}
     */
    public function save(array $input): array
    {
        $settings = $this->validated($input);
        update_option(self::OPTION, $settings, false);

        return $settings;
    }

    /**
     * Returns the clean values without saving them.
     *
     * @throws InvalidArgumentException with a message for the admin
     *
     * @return array{partSizeMb: int, skipPatterns: string[], encrypt: bool}
     */
    public function validated(array $input): array
    {
        return self::clean($input);
    }

    /**
     * Returns the part size in bytes.
     */
    public function partSizeBytes(): int
    {
        return $this->get()['partSizeMb'] * self::BYTES_PER_MB;
    }

    /**
     * Returns the default settings.
     */
    private static function defaults(): array
    {
        return ['partSizeMb' => self::DEFAULT_PART_MB, 'skipPatterns' => [], 'encrypt' => false];
    }

    /**
     * Returns clean settings, with defaults for missing keys, or throws for a bad value.
     */
    private static function clean(array $input): array
    {
        return [
            'partSizeMb'   => self::partSize($input['partSizeMb'] ?? self::DEFAULT_PART_MB),
            'skipPatterns' => self::patterns($input['skipPatterns'] ?? []),
            'encrypt'      => filter_var($input['encrypt'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Returns the part size in MB, or throws when it is not a whole number in range.
     *
     * @param mixed $value
     */
    private static function partSize($value): int
    {
        $size = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => self::MIN_PART_MB, 'max_range' => self::MAX_PART_MB]]);
        if ($size === false) {
            throw new InvalidArgumentException(\sprintf('The part size must be a whole number from %d to %d MB.', self::MIN_PART_MB, self::MAX_PART_MB));
        }

        return $size;
    }

    /**
     * Returns the trimmed, non-empty patterns, or throws for too many, too long, or broken ones.
     *
     * @param mixed $value
     *
     * @return string[]
     */
    private static function patterns($value): array
    {
        if (!\is_array($value)) {
            throw new InvalidArgumentException('The skip patterns must be a list.');
        }

        $patterns = [];
        foreach ($value as $pattern) {
            if (!\is_string($pattern) || strpos($pattern, "\0") !== false || \strlen(trim($pattern)) > self::MAX_PATTERN_LENGTH) {
                throw new InvalidArgumentException(\sprintf('Each skip pattern must be text of at most %d characters.', self::MAX_PATTERN_LENGTH));
            }

            if (trim($pattern) !== '') {
                $patterns[] = trim($pattern);
            }
        }

        if (\count($patterns) > self::MAX_PATTERNS) {
            throw new InvalidArgumentException(\sprintf('Use at most %d skip patterns.', self::MAX_PATTERNS));
        }

        return $patterns;
    }
}
