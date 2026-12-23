<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupJobs;
use BitApps\FM\Backup\Job\BackupJobStore;
use BitApps\FM\Backup\Job\BackupLog;
use BitApps\FM\Backup\Job\BackupRunner;
use BitApps\FM\Backup\Job\BackupSite;
use BitApps\FM\Backup\Job\SitePause;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Backup\ManifestSignature;
use BitApps\FM\Backup\Restore\RestoreJobStore;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Http\Services\ActivityLog;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Tests\Drive\InMemoryDriveRecords;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use WP_Mock;

require_once __DIR__ . '/../Drive/InMemoryStorage.php';
require_once __DIR__ . '/../Drive/InMemoryDriveRecords.php';
require_once __DIR__ . '/BackupTempDir.php';
require_once __DIR__ . '/FakeDatabase.php';
require_once __DIR__ . '/../../backend/functions/global.php';

/**
 * A small site, a drive in memory, a fake database and stored options, for backup job tests.
 */
trait BackupJobFixture
{
    use BackupTempDir;

    private array $options = [];

    /**
     * Option values this request already read, like WordPress's object cache; they hide what another request saved.
     */
    private array $cachedOptions = [];

    private int $now = 1797760800;

    private InMemoryStorage $storage;

    private InMemoryDriveRecords $drives;

    private FakeDatabase $db;

    private int $driveId;

    private bool $multisite = false;

    private float $diskFree = 1.0e15;

    private ?ServiceRegistry $services = null;

    private int $currentUser = 7;

    private array $logged = [];

    /**
     * Builds the site tree, the drive, the database and the option mocks.
     */
    private function setUpBackupFixture(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        $this->options       = [];
        $this->cachedOptions = [];
        $this->logged        = [];
        WP_Mock::userFunction('get_option')->andReturnUsing(fn (string $name, $default = false) => $this->cachedOptions[$name] ?? $this->options[$name] ?? $default);
        WP_Mock::userFunction('wp_cache_delete')->andReturnUsing(function (string $name): bool {
            unset($this->cachedOptions[$name]);

            return true;
        });
        WP_Mock::userFunction('update_option')->andReturnUsing(function (string $name, $value): bool {
            $this->options[$name] = $value;
            unset($this->cachedOptions[$name]);

            return true;
        });
        WP_Mock::userFunction('delete_option')->andReturnUsing(function (string $name): bool {
            unset($this->options[$name]);

            return true;
        });
        WP_Mock::userFunction('is_multisite')->andReturnUsing(fn (): bool => $this->multisite);

        $this->makeTempDir();
        $this->writeFiles([
            'site/wp-content/plugins/a/a.php'        => str_repeat('a', 600),
            'site/wp-content/plugins/a/b.php'        => str_repeat('b', 600),
            'site/wp-content/themes/t/style.css'     => str_repeat('c', 600),
            'site/wp-content/uploads/2026/photo.jpg' => str_repeat('d', 300),
        ]);
        mkdir($this->dir . '/jobs', 0700);

        $this->storage                 = new InMemoryStorage();
        $this->storage->uploadPartSize = 512;
        $this->drives                  = new InMemoryDriveRecords();
        $this->driveId                 = (int) $this->drives->save(new DriveRecord(null, 'Backups', 's3', DriveStatus::CONNECTED, [], '', [], 1))->id();
        $this->db                      = new FakeDatabase();
        $this->db->addTable('wp_posts', ['id' => [false, false], 'title' => [false, false]], [['id' => '1', 'title' => 'Hello'], ['id' => '2', 'title' => 'World']]);
    }

    /**
     * Removes the temp tree and the mocks.
     */
    private function tearDownBackupFixture(): void
    {
        $this->removeTempDir();
        WP_Mock::tearDown();
    }

    /**
     * Returns the job store over the temp jobs folder.
     */
    private function store(): BackupJobStore
    {
        return new BackupJobStore($this->jobFolder(), fn (): int => $this->now);
    }

    /**
     * Returns the restore job store over the temp jobs folder.
     */
    private function restoreStore(): RestoreJobStore
    {
        return new RestoreJobStore($this->jobFolder(), 'backup-test-secret', fn (): int => $this->now);
    }

    /**
     * Returns the temp jobs folder; its disk has $diskFree bytes free.
     */
    private function jobFolder(): ZipJobFolder
    {
        return new ZipJobFolder($this->dir . '/jobs', fn (): float => $this->diskFree, [BackupId::class, 'isValid']);
    }

    /**
     * Returns a runner wired like one new request.
     */
    private function runner(): BackupRunner
    {
        $site = new BackupSite(
            new SiteSources($this->dir . '/site/wp-content', $this->dir . '/site/wp-content/uploads'),
            $this->siteFolderName(),
            [],
            new SitePause($this->dir . '/site', fn (): int => $this->now),
            ['siteUrl' => 'https://example.com', 'wordpress' => '7.2', 'php' => '8.4', 'plugin' => '7.1', 'tablePrefix' => 'wp_', 'dbCharset' => 'utf8mb4', 'dbCollate' => ''],
            $this->manifestSignature(),
            $this->secretBox()
        );

        return new BackupRunner($this->store(), fn (DriveRecord $drive): Storage => $this->driveStorage(), $this->drives, $this->db, $site, 'backup-test-secret', fn (): int => $this->now, $this->services, $this->backupLog());
    }

    /**
     * Returns the manifest signature of the test site.
     */
    private function manifestSignature(): ManifestSignature
    {
        return new ManifestSignature('backup-test-salt');
    }

    /**
     * Returns the box that seals the test site's secrets.
     */
    private function secretBox(): SecretBox
    {
        return new SecretBox('backup-test-salt');
    }

    /**
     * Returns the test site's saved backup passphrase.
     */
    private function sitePassphrase(): BackupPassphrase
    {
        return new BackupPassphrase($this->secretBox());
    }

    /**
     * Returns the plain zip bytes of an uploaded encrypted part, decrypted with the passphrase.
     */
    private function decryptedPart(string $id, string $file, string $passphrase): string
    {
        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'));
        $source   = $this->dir . '/check-' . bin2hex(random_bytes(4)) . '.enc';
        $plain    = $source . '.zip';
        file_put_contents($source, $this->backupFile($id, $file));
        $decryptor = PartKey::forPassphrase($passphrase, $manifest->keyParams(), $this->secretBox())->decryptor();
        $out       = fopen($plain, 'wb');
        $decryptor->decryptRange($source, $out);
        fclose($out);
        $decryptor->assertFinished();

        return (string) file_get_contents($plain);
    }

    /**
     * Returns the storage of the test drive.
     */
    private function driveStorage(): Storage
    {
        return $this->storage;
    }

    /**
     * Returns the site folder name on the drive.
     */
    private function siteFolderName(): string
    {
        return 'example.com';
    }

    /**
     * Returns the backup jobs service wired like one new request.
     */
    private function jobs(): BackupJobs
    {
        return new BackupJobs($this->store(), $this->runner(), $this->drives, $this->restoreStore(), fn (): int => $this->currentUser);
    }

    /**
     * Returns the backup log that keeps its rows in $logged.
     */
    private function backupLog(): BackupLog
    {
        return new BackupLog(new ActivityLog(function (string $command, array $details, ?int $userId): void {
            $this->logged[] = ['command' => $command] + $details + ['userId' => $userId];
        }), $this->drives);
    }

    /**
     * Returns options for a database and files backup with 1 KB parts.
     */
    private function backupOptions(bool $database = true, bool $files = true, bool $encrypt = false): BackupOptions
    {
        return new BackupOptions($this->driveId, $database, $files, false, [], 1024, $encrypt);
    }

    /**
     * Runs the current job in steps of the given budget until it stops; a fresh runner per step, like separate requests.
     */
    private function runToEnd(float $budget = 30.0, ?callable $afterStep = null): BackupJobRecord
    {
        for ($i = 0; $i < 2000; ++$i) {
            $record = $this->runner()->run($budget);
            if ($afterStep !== null) {
                $afterStep($record);
            }

            if ($record->status() !== BackupJobRecord::RUNNING) {
                return $record;
            }
        }

        self::fail('The backup did not finish.');
    }

    /**
     * Returns the drive paths of the backup's files, in the order they were stored.
     *
     * @return string[]
     */
    private function backupFiles(string $id): array
    {
        $folder = 'bit-file-manager-backups/example.com/' . $id . '/';
        $names  = [];
        foreach ($this->storage->items as $path => $content) {
            if ($content !== null && strpos($path, $folder) === 0) {
                $names[] = substr($path, \strlen($folder));
            }
        }

        return $names;
    }

    /**
     * Returns the content of one backup file on the drive.
     */
    private function backupFile(string $id, string $name): string
    {
        return $this->storage->items['bit-file-manager-backups/example.com/' . $id . '/' . $name];
    }
}
