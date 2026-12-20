<?php

namespace BitApps\FM\Backup\Abilities;

use BitApps\FM\Backup\BackupSummary;
use BitApps\FM\Backup\Job\BackupJobRecord;

\defined('ABSPATH') || exit();

/**
 * JSON Schemas of the backup abilities; WordPress checks input and output against them, the code still checks input again.
 */
final class AbilitySchemas
{
    private const BACKUP_ID_PATTERN = '^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$';

    /**
     * Returns the input of an ability that takes nothing; the default lets WordPress accept a call with no input at all.
     */
    public static function noInput(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'default' => []];
    }

    /**
     * Returns the list of drives.
     */
    public static function drivesOutput(): array
    {
        return self::object(['drives' => self::listOf(self::object([
            'id'      => ['type' => 'integer'],
            'name'    => ['type' => 'string'],
            'service' => ['type' => 'string'],
            'status'  => ['type' => 'string'],
        ]))]);
    }

    /**
     * Returns the input that names one drive.
     */
    public static function driveInput(): array
    {
        return self::object(['driveId' => self::driveId()], ['driveId']);
    }

    /**
     * Returns the list of backups on a drive.
     */
    public static function backupsOutput(): array
    {
        return self::object(['backups' => self::listOf(self::object([
            'id'           => ['type' => 'string'],
            'createdAt'    => ['type' => 'string'],
            'status'       => ['type' => 'string', 'enum' => [BackupSummary::COMPLETE, BackupSummary::INCOMPLETE]],
            'size'         => ['type' => 'integer'],
            'contents'     => ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'boolean']],
            'warningCount' => ['type' => 'integer'],
            'files'        => self::listOf(self::object(['name' => ['type' => 'string'], 'size' => ['type' => 'integer']])),
            'format'       => ['type' => ['integer', 'null']],
            'encrypted'    => ['type' => 'boolean'],
        ]))]);
    }

    /**
     * Returns the input of a new backup.
     */
    public static function createInput(): array
    {
        return self::object([
            'driveId'  => self::driveId(),
            'database' => self::flag('Back up the database.', true),
            'files'    => self::flag('Back up wp-content and uploads.', true),
        ], ['driveId']);
    }

    /**
     * Returns the public fields of a backup job.
     */
    public static function jobOutput(): array
    {
        return self::object([
            'id'           => ['type' => 'string'],
            'driveId'      => ['type' => 'integer'],
            'status'       => ['type' => 'string', 'enum' => [BackupJobRecord::RUNNING, BackupJobRecord::COMPLETE, BackupJobRecord::FAILED, BackupJobRecord::CANCELLED, BackupJobRecord::STALLED]],
            'phase'        => ['type' => 'string'],
            'percent'      => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
            'warningCount' => ['type' => 'integer'],
            'message'      => ['type' => 'string'],
            'startedAt'    => ['type' => 'integer'],
            'updatedAt'    => ['type' => 'integer'],
        ]);
    }

    /**
     * Returns the status answer: the current job, or null.
     */
    public static function statusOutput(): array
    {
        $job         = self::jobOutput();
        $job['type'] = ['object', 'null'];

        return self::object(['job' => $job]);
    }

    /**
     * Returns the input of a delete; confirm must be true.
     */
    public static function deleteInput(): array
    {
        return self::object([
            'driveId'  => self::driveId(),
            'backupId' => self::backupId(),
            'confirm'  => ['type' => 'boolean', 'enum' => [true]],
        ], ['driveId', 'backupId', 'confirm']);
    }

    /**
     * Returns the delete answer.
     */
    public static function deleteOutput(): array
    {
        return self::object(['deleted' => ['type' => 'string']]);
    }

    /**
     * Returns the input of a restore request.
     */
    public static function requestRestoreInput(): array
    {
        return self::object(['driveId' => self::driveId(), 'backupId' => self::backupId()], ['driveId', 'backupId']);
    }

    /**
     * Returns the restore request answer: what was requested and where an admin approves it.
     */
    public static function requestRestoreOutput(): array
    {
        return self::object([
            'requested' => ['type' => 'boolean', 'enum' => [true]],
            'backupId'  => ['type' => 'string'],
            'createdAt' => ['type' => 'string'],
            'size'      => ['type' => 'integer'],
            'approveAt' => ['type' => 'string', 'format' => 'uri'],
        ]);
    }

    /**
     * Returns the backup ID field.
     */
    private static function backupId(): array
    {
        return ['type' => 'string', 'pattern' => self::BACKUP_ID_PATTERN, 'description' => 'The backup ID from list-backups.'];
    }

    /**
     * Returns the drive ID field.
     */
    private static function driveId(): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'description' => 'The drive ID from list-drives.'];
    }

    /**
     * Returns a yes/no field with a default.
     */
    private static function flag(string $description, bool $default): array
    {
        return ['type' => 'boolean', 'default' => $default, 'description' => $description];
    }

    /**
     * Returns a list of items.
     */
    private static function listOf(array $items): array
    {
        return ['type' => 'array', 'items' => $items];
    }

    /**
     * Returns an object with these fields and no others; an empty required list is left out for older schema readers.
     */
    private static function object(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];

        return $required === [] ? $schema : $schema + ['required' => $required];
    }
}
