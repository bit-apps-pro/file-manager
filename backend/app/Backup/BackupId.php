<?php

namespace BitApps\FM\Backup;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * Backup IDs: UTC time plus 6 random hex characters, e.g. 20261220-153000-a1b2c3; safe as a folder name.
 */
final class BackupId
{
    public const PATTERN = '/^\d{8}-\d{6}-[a-f0-9]{6}\z/';

    public const ISO_FORMAT = 'Y-m-d\TH:i:s\Z';

    private const RANDOM_BYTES = 3;

    private const TIME_FORMAT = 'Ymd-His';

    private const TIME_LENGTH = 15;

    /**
     * Returns a new ID for the given time.
     */
    public static function create(int $time): string
    {
        return gmdate(self::TIME_FORMAT, $time) . '-' . bin2hex(random_bytes(self::RANDOM_BYTES));
    }

    /**
     * Tells whether the text is exactly a backup ID.
     */
    public static function isValid(string $id): bool
    {
        return preg_match(self::PATTERN, $id) === 1;
    }

    /**
     * Returns the ID, or throws when it is not exactly a backup ID.
     */
    public static function assertValid(string $id): string
    {
        if (!self::isValid($id)) {
            throw new InvalidArgumentException('This is not a valid backup.');
        }

        return $id;
    }

    /**
     * Returns the creation time written in a valid ID, in ISO 8601 UTC.
     */
    public static function isoTime(string $id): string
    {
        $time = DateTimeImmutable::createFromFormat('!' . self::TIME_FORMAT, substr(self::assertValid($id), 0, self::TIME_LENGTH), new DateTimeZone('UTC'));

        return $time === false ? '' : $time->format(self::ISO_FORMAT);
    }
}
