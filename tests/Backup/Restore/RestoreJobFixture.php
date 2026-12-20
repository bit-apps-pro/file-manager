<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Backup\Job\SitePause;
use BitApps\FM\Backup\Restore\ProtectedPaths;
use BitApps\FM\Backup\Restore\RestoreCheck;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Backup\Restore\RestoreJobs;
use BitApps\FM\Backup\Restore\RestoreRunner;
use BitApps\FM\Backup\Restore\RestoreSite;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Tests\Backup\BackupJobFixture;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WP_Mock;

require_once __DIR__ . '/../BackupJobFixture.php';

/**
 * A site with one finished backup on the drive, then changed, ready to be restored; failures can be switched on.
 */
trait RestoreJobFixture
{
    use BackupJobFixture;

    private string $backupId;

    private bool $pauseFails = false;

    private bool $flushFails = false;

    /**
     * Builds the site, takes a backup of it (encrypted when a passphrase is given, which is saved for the site), then changes a file, adds one, and changes the posts table.
     */
    private function setUpRestoreFixture(?string $passphrase = null): void
    {
        $this->setUpBackupFixture();
        WP_Mock::userFunction('wp_cache_flush')->andReturnUsing(function (): bool {
            if ($this->flushFails) {
                $this->flushFails = false;

                throw new RuntimeException('The cache could not be flushed.');
            }

            return true;
        });
        WP_Mock::userFunction('wp_cache_delete')->andReturn(true);
        mkdir($this->dir . '/tmp', 0700);

        if ($passphrase !== null) {
            $this->sitePassphrase()->set($passphrase);
        }

        $this->backupId = $this->jobs()->start($this->backupOptions(true, true, $passphrase !== null))->id();
        $this->runToEnd();
        $this->now += 60;
        $this->writeFiles([
            'site/wp-content/plugins/a/a.php' => 'changed after the backup',
            'site/wp-content/plugins/new.php' => 'added after the backup',
        ]);
        $this->db->objects['wp_posts']['create'] = 'CREATE TABLE `wp_posts` (changed)';
        $this->db->addTable('wp_extra', [], []);
    }

    /**
     * Returns the restore runner wired like one new request.
     */
    private function restoreRunner(): RestoreRunner
    {
        return new RestoreRunner($this->restoreStore(), fn (DriveRecord $drive): Storage => $this->driveStorage(), $this->drives, $this->db, $this->restoreSite(), $this->jobs(), 'restore-test-secret', fn (): int => $this->now);
    }

    /**
     * Returns the restore jobs service wired like one new request.
     */
    private function restoreJobs(): RestoreJobs
    {
        $drives = new BackupDrives($this->drives, fn (DriveRecord $drive): BackupCatalog => new BackupCatalog($this->driveStorage(), $this->siteFolderName(), new DriveTempFolder($this->dir . '/tmp')));
        $check  = new RestoreCheck(
            static fn (): array => ['multisite' => false, 'siteUrl' => 'https://example.com', 'tablePrefix' => 'wp_'],
            $this->manifestSignature(),
            fn (): float => $this->diskFree
        );

        return new RestoreJobs($this->restoreStore(), $this->restoreRunner(), $drives, $this->jobs(), $check, new BackupSettings(), $this->sitePassphrase());
    }

    /**
     * Returns the test site as a restore sees it; its pause clock throws while $pauseFails is on.
     */
    private function restoreSite(): RestoreSite
    {
        $content = $this->dir . '/site/wp-content';
        $pause   = new SitePause($this->dir . '/site', fn (): int => $this->pauseFails ? throw new RuntimeException('The pause clock failed.') : $this->now);

        return new RestoreSite(
            new SiteSources($content, $content . '/uploads'),
            $pause,
            ProtectedPaths::forFolders($content, $content . '/uploads', $content . '/plugins/file-manager'),
            $this->siteFolderName(),
            'wp_',
            'file-manager/file-manager.php',
            $this->secretBox()
        );
    }

    /**
     * Saves the passphrase for the site, makes a finished encrypted backup with it and returns its ID.
     */
    private function encryptedBackup(string $passphrase): string
    {
        $this->sitePassphrase()->set($passphrase);
        $id = $this->jobs()->start($this->backupOptions(true, true, true))->id();
        $this->runToEnd();

        return $id;
    }

    /**
     * Turns backup encryption on in the saved settings.
     */
    private function turnEncryptionOn(): void
    {
        (new BackupSettings())->save(['encrypt' => true] + (new BackupSettings())->get());
    }

    /**
     * Starts a restore of the fixture backup.
     */
    private function startRestore(array $input = []): RestoreJobRecord
    {
        return $this->restoreJobs()->start($this->driveId, $this->backupId, $input, '');
    }

    /**
     * Runs the restore in steps of the given budget until it stops running or $until says so; a fresh runner per step, like separate requests.
     */
    private function runRestore(float $budget = 30.0, ?callable $until = null): RestoreJobRecord
    {
        for ($i = 0; $i < 2000; ++$i) {
            $record = $this->restoreRunner()->run($budget);
            if ($record->status() !== RestoreJobRecord::RUNNING || ($until !== null && $until($record))) {
                return $record;
            }
        }

        self::fail('The restore did not stop.');
    }

    /**
     * Changes the stored manifest's signature, as a manifest made with other site keys would have.
     */
    private function breakSignature(): void
    {
        $path                        = 'bit-file-manager-backups/example.com/' . $this->backupId . '/' . BackupPaths::MANIFEST;
        $manifest                    = json_decode($this->storage->items[$path], true);
        $manifest['signature']       = str_repeat('0', 64);
        $this->storage->items[$path] = (string) json_encode($manifest);
    }

    /**
     * Returns the site's files (path => content) and folders (path => 'dir'), sorted.
     */
    private function siteTree(): array
    {
        $root  = $this->dir . '/site';
        $tree  = [];
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            $tree[substr($item->getPathname(), \strlen($root) + 1)] = $item->isDir() ? 'dir' : file_get_contents($item->getPathname());
        }

        ksort($tree);

        return $tree;
    }

    /**
     * Returns the CREATE text of every table and view whose name starts with the prefix, by name.
     */
    private function tables(string $prefix = 'wp_'): array
    {
        $tables = [];
        foreach ($this->db->objects as $name => $object) {
            if (strncmp($name, $prefix, \strlen($prefix)) === 0) {
                $tables[$name] = $object['create'];
            }
        }

        ksort($tables);

        return $tables;
    }
}
