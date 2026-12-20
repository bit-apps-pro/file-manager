<?php

namespace BitApps\FM\Backup\Abilities;

use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupError;
use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\BackupSummary;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Job\BackupJobs;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Restore\RestoreRequests;
use BitApps\FM\Config;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Vendor\BitApps\WPKit\Hooks\Hooks;
use Throwable;
use WP_Error;

\defined('ABSPATH') || exit();

/**
 * Backup abilities for the WordPress Abilities API (and so for MCP clients); single sites only, admins only, and a restore only by admin approval.
 */
final class BackupAbilities
{
    public const CATEGORY = 'bit-file-manager';

    private const NAME_PREFIX = 'bit-file-manager/';

    private const CONFIRM_DELETE = 'Set confirm to true to delete this backup.';

    private const CREATE_DEFAULTS = ['database' => true, 'files' => true];

    private const BACKUPS_SCREEN = 'admin.php?page=' . Config::SLUG . '#/backups';

    private ?BackupJobs $jobs;

    private ?BackupDrives $drives;

    private ?BackupBackgroundRunner $background;

    private ?BackupSettings $settings;

    private ?RestoreRequests $requests;

    /**
     * Keeps the services; any left out is built on first use, so loading the plugin builds nothing.
     */
    public function __construct(?BackupJobs $jobs = null, ?BackupDrives $drives = null, ?BackupBackgroundRunner $background = null, ?BackupSettings $settings = null, ?RestoreRequests $requests = null)
    {
        $this->jobs       = $jobs;
        $this->drives     = $drives;
        $this->background = $background;
        $this->settings   = $settings;
        $this->requests   = $requests;
    }

    /**
     * Hooks the category and the abilities, only when WordPress has the Abilities API and this is a single site.
     */
    public function register(): void
    {
        if (!self::isAvailable()) {
            return;
        }

        Hooks::addAction('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        Hooks::addAction('wp_abilities_api_init', [$this, 'registerAbilities']);
    }

    /**
     * Registers the ability category; runs on wp_abilities_api_categories_init.
     */
    public function registerCategory(): void
    {
        if (!self::isAvailable()) {
            return;
        }

        wp_register_ability_category(self::CATEGORY, [
            'label'       => __('Bit File Manager', 'file-manager'),
            'description' => __('Back up this site to a connected drive, list or delete its backups, and ask an admin to restore one.', 'file-manager'),
        ]);
    }

    /**
     * Registers the backup abilities; runs on wp_abilities_api_init.
     */
    public function registerAbilities(): void
    {
        if (!self::isAvailable()) {
            return;
        }

        foreach ($this->definitions() as $name => $definition) {
            wp_register_ability(self::NAME_PREFIX . $name, $definition);
        }
    }

    /**
     * Lists the saved drives without settings or secrets.
     *
     * @return array|WP_Error
     */
    public function listDrives(array $input)
    {
        return self::run(fn (): array => ['drives' => array_map(static fn (DriveRecord $drive): array => [
            'id'      => (int) $drive->id(),
            'name'    => $drive->name(),
            'service' => $drive->service(),
            'status'  => $drive->status(),
        ], $this->drives()->all())]);
    }

    /**
     * Lists this site's backups on a connected drive.
     *
     * @return array|WP_Error
     */
    public function listBackups(array $input)
    {
        return self::run(fn (): array => ['backups' => array_map(
            static fn (BackupSummary $summary): array => $summary->toPublicArray(),
            $this->drives()->catalog(self::driveId($input))->list()
        )]);
    }

    /**
     * Starts a backup and its background run; the caller polls get-backup-status.
     *
     * @return array|WP_Error
     */
    public function createBackup(array $input)
    {
        return self::run(function () use ($input): array {
            $job = $this->jobs()->start(BackupOptions::fromInput(array_merge(self::CREATE_DEFAULTS, $input), $this->settings()));
            $this->background()->kick($job);

            return $job->toPublicArray();
        });
    }

    /**
     * Returns the current backup job, or null.
     *
     * @return array|WP_Error
     */
    public function getBackupStatus(array $input)
    {
        return self::run(function (): array {
            $job = $this->jobs()->status();

            return ['job' => $job === null ? null : $job->toPublicArray()];
        });
    }

    /**
     * Deletes one backup; confirm must be true (also "true" from a query string, before WordPress 7.2 casts input) and the ID is checked before the drive is touched.
     *
     * @return array|WP_Error
     */
    public function deleteBackup(array $input)
    {
        return self::run(function () use ($input): array {
            if (filter_var($input['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
                throw new BackupRefused(self::CONFIRM_DELETE);
            }

            $backupId = BackupId::assertValid((string) ($input['backupId'] ?? ''));
            $this->drives()->catalog(self::driveId($input))->delete($backupId);

            return ['deleted' => $backupId];
        });
    }

    /**
     * Leaves a request for an admin to restore a backup; it never starts a restore, and its answer has no server paths.
     *
     * @return array|WP_Error
     */
    public function requestRestore(array $input)
    {
        return self::run(function () use ($input): array {
            $request = $this->requests()->create(self::driveId($input), (string) ($input['backupId'] ?? ''), get_current_user_id());

            return [
                'requested' => true,
                'backupId'  => $request['backupId'],
                'createdAt' => $request['createdAt'],
                'size'      => $request['size'],
                'approveAt' => admin_url(self::BACKUPS_SCREEN),
            ];
        });
    }

    /**
     * Returns the ability definitions by short name.
     */
    private function definitions(): array
    {
        return [
            'list-drives' => self::definition(
                __('List drives', 'file-manager'),
                __('Lists the drives saved in Bit File Manager. Use a connected drive for backups.', 'file-manager'),
                AbilitySchemas::noInput(),
                AbilitySchemas::drivesOutput(),
                [$this, 'listDrives'],
                self::annotations(true, false, true)
            ),
            'list-backups' => self::definition(
                __('List backups', 'file-manager'),
                __('Lists the backups of this site on a connected drive, newest first.', 'file-manager'),
                AbilitySchemas::driveInput(),
                AbilitySchemas::backupsOutput(),
                [$this, 'listBackups'],
                self::annotations(true, false, true)
            ),
            'create-backup' => self::definition(
                __('Create backup', 'file-manager'),
                __('Starts a full backup of this site to a connected drive. The backup runs in the background: poll get-backup-status until the status is not "running".', 'file-manager'),
                AbilitySchemas::createInput(),
                AbilitySchemas::jobOutput(),
                [$this, 'createBackup'],
                self::annotations(false, false, false)
            ),
            'get-backup-status' => self::definition(
                __('Get backup status', 'file-manager'),
                __('Returns the current or last backup job, or null when there is none.', 'file-manager'),
                AbilitySchemas::noInput(),
                AbilitySchemas::statusOutput(),
                [$this, 'getBackupStatus'],
                self::annotations(true, false, true)
            ),
            'delete-backup' => self::definition(
                __('Delete backup', 'file-manager'),
                __('Permanently deletes this backup from the drive. It cannot be undone.', 'file-manager'),
                AbilitySchemas::deleteInput(),
                AbilitySchemas::deleteOutput(),
                [$this, 'deleteBackup'],
                self::annotations(false, true, true)
            ),
            'request-restore' => self::definition(
                __('Request restore', 'file-manager'),
                __('Asks an admin to restore a backup. It never restores by itself: an admin must approve the request on the Backups screen. A restore replaces the site\'s database and files.', 'file-manager'),
                AbilitySchemas::requestRestoreInput(),
                AbilitySchemas::requestRestoreOutput(),
                [$this, 'requestRestore'],
                self::annotations(false, true, false)
            ),
        ];
    }

    /**
     * Returns one ability definition; the capability is checked on every call.
     */
    private static function definition(string $label, string $description, array $input, array $output, callable $execute, array $annotations): array
    {
        return [
            'label'               => $label,
            'description'         => $description,
            'category'            => self::CATEGORY,
            'input_schema'        => $input,
            'output_schema'       => $output,
            'execute_callback'    => $execute,
            'permission_callback' => static fn (): bool => current_user_can('manage_options'),
            'meta'                => ['annotations' => $annotations, 'show_in_rest' => true],
        ];
    }

    /**
     * Returns the hints MCP clients read before they call an ability.
     */
    private static function annotations(bool $readonly, bool $destructive, bool $idempotent): array
    {
        return ['readonly' => $readonly, 'destructive' => $destructive, 'idempotent' => $idempotent];
    }

    /**
     * Runs an ability body and turns a failure into a WP_Error with a safe message.
     *
     * @return array|WP_Error
     */
    private static function run(callable $action)
    {
        try {
            return $action();
        } catch (Throwable $e) {
            $error = BackupError::of($e);

            return new WP_Error($error->code(), $error->message(), ['status' => $error->status()]);
        }
    }

    /**
     * Returns the drive ID of the input, or 0 so the drive lookup refuses it.
     */
    private static function driveId(array $input): int
    {
        return (int) filter_var($input['driveId'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['default' => 0]]);
    }

    /**
     * Tells if the Abilities API exists and this is a single site.
     */
    private static function isAvailable(): bool
    {
        return \function_exists('wp_register_ability') && \function_exists('wp_register_ability_category') && !is_multisite();
    }

    /**
     * Returns the backup jobs.
     */
    private function jobs(): BackupJobs
    {
        return $this->jobs ??= BackupJobs::forSite();
    }

    /**
     * Returns the backup drives.
     */
    private function drives(): BackupDrives
    {
        return $this->drives ??= BackupDrives::forSite();
    }

    /**
     * Returns the background runner.
     */
    private function background(): BackupBackgroundRunner
    {
        return $this->background ??= new BackupBackgroundRunner();
    }

    /**
     * Returns the backup settings.
     */
    private function settings(): BackupSettings
    {
        return $this->settings ??= new BackupSettings();
    }

    /**
     * Returns the restore requests.
     */
    private function requests(): RestoreRequests
    {
        return $this->requests ??= RestoreRequests::forSite();
    }
}
