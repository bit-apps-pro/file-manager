<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Config;
use RuntimeException;

/**
 * Drive records in the {prefix}bitapps_fm_drives table, read and written with prepared $wpdb calls.
 */
final class WpDriveRecords implements DriveRecords
{
    public const TABLE = 'drives';

    private const TIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Returns the drive with this id, or null when there is none.
     */
    public function find(int $id): ?DriveRecord
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.

        return \is_array($row) ? self::fromRow($row) : null;
    }

    /**
     * Returns every drive of this site, oldest first.
     */
    public function all(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . self::table() . ' ORDER BY id ASC', ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.

        return array_map([self::class, 'fromRow'], \is_array($rows) ? $rows : []);
    }

    /**
     * Stores the drive and returns it with its id and stored times.
     */
    public function save(DriveRecord $drive): DriveRecord
    {
        global $wpdb;
        $now       = gmdate(self::TIME_FORMAT);
        $createdAt = $drive->createdAt() !== '' ? $drive->createdAt() : $now;
        $row       = self::toRow($drive->withTimes($createdAt, $now));

        if ($drive->id() === null) {
            $done = $wpdb->insert(self::table(), $row);
            $id   = (int) $wpdb->insert_id;
        } else {
            $done = $wpdb->update(self::table(), $row, ['id' => $drive->id()]);
            $id   = $drive->id();
        }

        if ($done === false) {
            throw new RuntimeException('The drive could not be saved.');
        }

        return $drive->withId($id)->withTimes($createdAt, $now);
    }

    /**
     * Removes the drive with this id; cloud files are never touched.
     */
    public function delete(int $id): void
    {
        global $wpdb;
        $wpdb->delete(self::table(), ['id' => $id], ['%d']);
    }

    /**
     * Returns the full table name for this site.
     */
    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . Config::VAR_PREFIX . self::TABLE;
    }

    /**
     * Turns a table row into a record; damaged JSON reads as an empty array.
     */
    private static function fromRow(array $row): DriveRecord
    {
        return new DriveRecord(
            (int) $row['id'],
            (string) $row['name'],
            (string) $row['service'],
            (string) $row['status'],
            self::decode($row['settings'] ?? ''),
            (string) $row['secrets'],
            self::decode($row['access'] ?? ''),
            (int) $row['created_by'],
            (string) $row['created_at'],
            (string) $row['updated_at']
        );
    }

    /**
     * Turns a record into table columns (the id column is left out).
     */
    private static function toRow(DriveRecord $drive): array
    {
        return [
            'name'       => $drive->name(),
            'service'    => $drive->service(),
            'status'     => $drive->status(),
            'settings'   => wp_json_encode($drive->settings()),
            'secrets'    => $drive->secrets(),
            'access'     => wp_json_encode($drive->access()),
            'created_by' => $drive->createdBy(),
            'created_at' => $drive->createdAt(),
            'updated_at' => $drive->updatedAt(),
        ];
    }

    /**
     * Decodes a JSON column into an array.
     */
    private static function decode(string $json): array
    {
        $value = json_decode($json, true);

        return \is_array($value) ? $value : [];
    }
}
