<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Zip job records in user meta, under a key with the site's table prefix (so each multisite site has its own slot).
 *
 * One meta row per user: requests of different users never write the same row, so they cannot lose each
 * other's updates, and one slot per user makes "one job per user" hold by design.
 */
final class WpZipJobRecords implements ZipJobRecords
{
    private const META_KEY = 'bitapps_fm_zip_job';

    private const META_CACHE_GROUP = 'user_meta';

    private string $metaKey;

    /**
     * Uses the given site table prefix in the meta key.
     */
    public function __construct(string $sitePrefix)
    {
        $this->metaKey = $sitePrefix . self::META_KEY;
    }

    /**
     * Returns the store for the current site.
     */
    public static function forCurrentSite(): self
    {
        global $wpdb;

        return new self($wpdb->get_blog_prefix());
    }

    /**
     * Returns the user's job record, or null when there is none or it is damaged; reads past the request cache, so a parallel cancel is seen.
     */
    public function forUser(int $userId): ?ZipJobRecord
    {
        wp_cache_delete($userId, self::META_CACHE_GROUP);
        $data = get_user_meta($userId, $this->metaKey, true);

        return \is_array($data) ? ZipJobRecord::fromArray($data) : null;
    }

    /**
     * Stores the record in its owner's meta row.
     */
    public function save(ZipJobRecord $record): void
    {
        update_user_meta($record->ownerId(), $this->metaKey, $record->toArray());
    }

    /**
     * Deletes the user's meta row.
     */
    public function delete(int $userId): void
    {
        delete_user_meta($userId, $this->metaKey);
    }

    /**
     * Deletes this site's meta row of every user.
     */
    public function deleteAll(): void
    {
        delete_metadata('user', 0, $this->metaKey, '', true);
    }

    /**
     * Returns the records of every user with a job on this site, members of the site or not.
     *
     * @return ZipJobRecord[]
     */
    public function all(): array
    {
        $userIds = get_users(['blog_id' => 0, 'meta_key' => $this->metaKey, 'fields' => 'ID', 'number' => -1, 'count_total' => false]);

        return array_values(array_filter(array_map(fn ($userId) => $this->forUser((int) $userId), $userIds)));
    }
}
