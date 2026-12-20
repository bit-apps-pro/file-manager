<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupId;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * Names the temporary tables of a restore: bfmn<4 hex>_<index> for new data, bfmo<4 hex>_<index> for old data.
 */
final class TempTables
{
    private const NEW_DATA = 'bfmn';

    private const OLD_DATA = 'bfmo';

    private const TAG_START = -6;

    private const TAG_LENGTH = 4;

    private const INDEX_FORMAT = '%s%06d';

    /**
     * Returns the name prefix of the tables that hold the backup's data.
     */
    public static function newPrefix(string $restoreId): string
    {
        return self::prefix(self::NEW_DATA, $restoreId);
    }

    /**
     * Returns the name prefix of the tables that hold the site's old data after the swap.
     */
    public static function oldPrefix(string $restoreId): string
    {
        return self::prefix(self::OLD_DATA, $restoreId);
    }

    /**
     * Returns the temporary name for a table index, counted from 1.
     */
    public static function name(string $prefix, int $index): string
    {
        return \sprintf(self::INDEX_FORMAT, $prefix, $index);
    }

    /**
     * Returns a prefix built from 4 hex digits of the restore ID's random part.
     */
    private static function prefix(string $kind, string $restoreId): string
    {
        if (!BackupId::isValid($restoreId)) {
            throw new InvalidArgumentException('The restore ID is not valid.');
        }

        return $kind . substr($restoreId, self::TAG_START, self::TAG_LENGTH) . '_';
    }
}
