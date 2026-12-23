<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Drive\Cloud\CloudStorage;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\OAuth\OAuthTokens;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Http\Services\ActivityLog;
use InvalidArgumentException;

/**
 * Creates, changes, turns on and off, and removes drives; a drive is saved only after its connection test passes,
 * except a sign-in drive that has no tokens yet.
 */
final class DriveManager
{
    private const MAX_NAME_LENGTH = 100;

    private DriveRecords $records;

    private SecretBox $secrets;

    private StorageFactory $factory;

    private DriveTokenStore $tokens;

    /**
     * @var callable(DriveRecord): bool
     */
    private $hasBackups;

    /**
     * @var callable(): int
     */
    private $currentUserId;

    private ?ActivityLog $log;

    /**
     * Uses the drive records, the secret box, the storage factory, a function that returns the current user id, the token store, a backup check and the activity log (null logs nothing).
     */
    public function __construct(DriveRecords $records, SecretBox $secrets, StorageFactory $factory, callable $currentUserId, ?DriveTokenStore $tokens = null, ?callable $hasBackups = null, ?ActivityLog $log = null)
    {
        $this->records       = $records;
        $this->secrets       = $secrets;
        $this->factory       = $factory;
        $this->currentUserId = $currentUserId;
        $this->tokens        = $tokens     ?? new DriveTokenStore($records, $secrets, new DriveLock(), $log);
        $this->hasBackups    = $hasBackups ?? static fn (DriveRecord $drive): bool => false;
        $this->log           = $log;
    }

    /**
     * Returns the manager for this site.
     */
    public static function forSite(): self
    {
        $factory    = StorageFactory::forSite();
        $hasBackups = static fn (DriveRecord $drive): bool => (new BackupCatalog($factory->forDrive($drive), BackupPaths::siteFolder(home_url()), DriveTempFolder::forSite()))->list() !== [];

        return new self(new WpDriveRecords(), SecretBox::forSite(), $factory, 'get_current_user_id', null, $hasBackups, ActivityLog::forSite());
    }

    /**
     * Returns every drive, oldest first.
     *
     * @return DriveRecord[]
     */
    public function all(): array
    {
        return $this->records->all();
    }

    /**
     * Tests a connection; for a saved drive ($id), empty secret fields use its saved secrets. Throws StorageException on failure.
     */
    public function test(?int $id, string $service, array $settings, array $secrets): void
    {
        $saved      = $id === null ? null : $this->tokens->find($id);
        $definition = $this->factory->services()->get($service);
        $this->assertSameService($saved, $service);
        $settings = $definition->cleanSettings($settings) + ($saved === null ? [] : $definition->signInSettings($saved->settings()));
        $this->factory->forSettings($service, $settings, $this->secretsFor($saved, $definition, $secrets), $id)->test();
    }

    /**
     * Tests the connection, then creates the drive or changes the saved one ($id); nothing is saved when the test fails.
     */
    public function save(?int $id, string $name, string $service, array $settings, array $secrets, array $access): DriveRecord
    {
        $saved      = $id === null ? null : $this->tokens->find($id);
        $name       = self::validName($name);
        $definition = $this->factory->services()->get($service);
        $settings   = $definition->cleanSettings($settings);
        $this->assertSameService($saved, $service);

        $secrets = $this->secretsFor($saved, $definition, $secrets);
        $drive   = $definition->kind() === ServiceDefinition::OAUTH
            ? $this->saveSignInDrive($saved, $definition, $name, $settings, $secrets, $access)
            : $this->saveKeyDrive($saved, $service, $name, $settings, $secrets, $access);
        $this->record($saved === null ? 'drive.add' : 'drive.edit', $drive);

        return $drive;
    }

    /**
     * Returns a sign-in drive's start folder choices (no parent) or the folders inside a parent; the parent goes through the service's checks as a start folder.
     *
     * @return array<int, array{id: string, name: string, driveId?: string}>
     */
    public function folders(int $id, ?string $parentId, ?string $sharedDriveId = null): array
    {
        $saved    = $this->tokens->find($id);
        $settings = $saved->settings();
        if ($parentId !== null) {
            $settings['startFolder'] = ['id' => $parentId, 'name' => $parentId] + ($sharedDriveId === null ? [] : ['driveId' => $sharedDriveId]);
        }

        $storage = $this->factory->forSettings($saved->service(), $settings, $this->secrets->open($saved->secrets()), $saved->id());
        if (!$storage instanceof CloudStorage) {
            throw new InvalidArgumentException('This drive has no start folder to pick.');
        }

        return $storage->roots($parentId);
    }

    /**
     * Tells whether new settings move a saved drive's start folder away from backups this site keeps there; an unreadable drive never blocks the change.
     */
    public function startFolderChangeHidesBackups(int $id, array $settings): bool
    {
        $saved     = $this->tokens->find($id);
        $newFolder = $this->factory->services()->get($saved->service())->cleanSettings($settings)['startFolder']['id'] ?? '';
        if ((string) ($saved->settings()['startFolder']['id'] ?? '') === (string) $newFolder) {
            return false;
        }

        try {
            return ($this->hasBackups)($saved);
        } catch (StorageException|SecretUnreadable|InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * Turns a drive off, or on after a new connection test (connected, error, or needs_reconnect when its secrets cannot be read).
     */
    public function toggle(int $id, bool $enabled): DriveRecord
    {
        $drive  = $this->tokens->find($id);
        $status = $enabled ? $this->factory->statusAfterTest($drive) : DriveStatus::DISABLED;
        // The test may have refreshed or dropped the tokens, so only the status goes into the newest record.
        $save = fn (): DriveRecord => $this->records->save($this->tokens->find($id)->withStatus($status));

        $toggled = $this->factory->services()->get($drive->service())->kind() === ServiceDefinition::OAUTH ? $this->tokens->withLock($id, $save) : $save();
        $notes   = $enabled && $status !== DriveStatus::CONNECTED ? [DriveStatus::TEST_FAILED_NOTE] : [];
        $this->record($enabled ? 'drive.on' : 'drive.off', $toggled, $notes);

        return $toggled;
    }

    /**
     * Removes the drive record, after ending its sign-in where the service allows it; files in the cloud are never touched.
     */
    public function remove(int $id): void
    {
        $drive = $this->tokens->find($id);
        $this->revokeSignIn($drive);
        $this->records->delete($drive->id());
        $this->record('drive.remove', $drive);
    }

    /**
     * Puts a drive event on the Logs screen.
     *
     * @param string[] $notes
     */
    private function record(string $command, DriveRecord $drive, array $notes = []): void
    {
        $this->log?->record($command, $drive->service(), $drive->name(), $notes);
    }

    /**
     * Ends a sign-in drive's sign-in, best effort: a failing service or unreadable secrets never block the removal.
     */
    private function revokeSignIn(DriveRecord $drive): void
    {
        $client = $this->factory->oauthClient($drive->service());
        if ($client === null) {
            return;
        }

        try {
            $secrets = $this->secrets->open($drive->secrets());
            if (OAuthTokens::fromSecrets($secrets) !== null) {
                $client->revoke($drive->settings(), $secrets);
            }
        } catch (StorageException|SecretUnreadable $e) {
            return;
        }
    }

    /**
     * Creates or changes a drive that signs in with keys, after its connection test passes.
     */
    private function saveKeyDrive(?DriveRecord $saved, string $service, string $name, array $settings, array $secrets, array $access): DriveRecord
    {
        $this->factory->forSettings($service, $settings, $secrets)->test();

        $sealed = $this->secrets->seal($secrets);
        $drive  = $saved === null
            ? new DriveRecord(null, $name, $service, DriveStatus::CONNECTED, $settings, $sealed, $access, ($this->currentUserId)())
            : $saved->withName($name)->withSettings($settings)->withSecrets($sealed)->withAccess($access)->withStatus(self::statusAfterSave($saved));

        return $this->records->save($drive);
    }

    /**
     * Creates a sign-in drive without tokens, or changes a saved one: its tokens (re-read under the lock) stay unless a sign-in field changed, and it is tested only with tokens.
     */
    private function saveSignInDrive(?DriveRecord $saved, ServiceDefinition $definition, string $name, array $settings, array $secrets, array $access): DriveRecord
    {
        if ($saved === null) {
            return $this->records->save(new DriveRecord(null, $name, $definition->key(), DriveStatus::NEEDS_RECONNECT, $settings, $this->secrets->seal($secrets), $access, ($this->currentUserId)()));
        }

        $stored     = $this->secrets->open($saved->secrets());
        $keepTokens = !self::signInChanged($definition, $saved->settings() + $stored, $settings + $secrets);
        $tokens     = $keepTokens ? OAuthTokens::fromSecrets($stored) : null;
        if ($tokens !== null) {
            $this->factory->forSettings($definition->key(), $settings + $definition->signInSettings($saved->settings()), $secrets + $tokens->toSecrets(), $saved->id())->test();
        }

        return $this->tokens->update($saved->id(), static function (DriveRecord $current, array $currentSecrets) use ($definition, $keepTokens, $name, $settings, $secrets, $access): array {
            $kept   = $keepTokens ? array_intersect_key($currentSecrets, array_flip(OAuthTokens::SECRET_KEYS)) : [];
            $status = OAuthTokens::fromSecrets($kept) === null && $current->status() !== DriveStatus::DISABLED
                ? DriveStatus::NEEDS_RECONNECT
                : self::statusAfterSave($current);
            $settings += $keepTokens ? $definition->signInSettings($current->settings()) : [];

            return [$current->withName($name)->withSettings($settings)->withAccess($access)->withStatus($status), $secrets + $kept];
        });
    }

    /**
     * Tells whether any value a sign-in depends on differs between the saved and the new settings and secrets.
     */
    private static function signInChanged(ServiceDefinition $definition, array $old, array $new): bool
    {
        foreach ($definition->signInKeys() as $key) {
            if ((string) ($old[$key] ?? '') !== (string) ($new[$key] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the status of a drive whose connection test just passed: a turned-off drive stays off.
     */
    private static function statusAfterSave(DriveRecord $saved): string
    {
        return $saved->status() === DriveStatus::DISABLED ? DriveStatus::DISABLED : DriveStatus::CONNECTED;
    }

    /**
     * Returns the service's secrets to use: the given ones, with empty fields filled from the saved drive.
     */
    private function secretsFor(?DriveRecord $saved, ServiceDefinition $definition, array $input): array
    {
        $secrets = [];
        foreach ($definition->secretKeys() as $key) {
            $secrets[$key] = trim((string) ($input[$key] ?? ''));
        }

        if ($saved === null || !\in_array('', $secrets, true)) {
            return $secrets;
        }

        $stored = $this->secrets->open($saved->secrets());
        foreach ($secrets as $key => $value) {
            $secrets[$key] = $value !== '' ? $value : (string) ($stored[$key] ?? '');
        }

        return $secrets;
    }

    /**
     * Refuses a service change on a saved drive; its saved secrets belong to the old service.
     */
    private function assertSameService(?DriveRecord $saved, string $service): void
    {
        if ($saved !== null && $saved->service() !== $service) {
            throw new InvalidArgumentException('The service of a saved drive cannot change.');
        }
    }

    /**
     * Returns the trimmed name, or throws when it is empty or too long.
     */
    private static function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException('Please enter a drive name of 1 to 100 characters.');
        }

        return $name;
    }
}
