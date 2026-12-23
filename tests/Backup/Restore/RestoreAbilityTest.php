<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Abilities\BackupAbilities;
use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Restore\RestoreRequests;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_Mock;

require_once __DIR__ . '/RestoreJobFixture.php';
require_once __DIR__ . '/../../Drive/WpErrorStub.php';

/**
 * The request-restore ability only leaves a request for an admin; it never starts a job and never shows a server path.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreAbilityTest extends TestCase
{
    use RestoreJobFixture;

    private array $posts = [];

    protected function setUp(): void
    {
        $this->setUpRestoreFixture();
        $this->posts = [];
        WP_Mock::userFunction('get_current_user_id')->andReturn(7);
        WP_Mock::userFunction('admin_url')->andReturnUsing(static fn (string $path): string => 'https://example.com/wp-admin/' . $path);
        WP_Mock::userFunction('wp_salt')->andReturn('test-auth-salt');
        WP_Mock::userFunction('wp_schedule_single_event')->andReturn(true);
        WP_Mock::userFunction('wp_clear_scheduled_hook')->andReturn(1);
        WP_Mock::userFunction('wp_remote_post')->andReturnUsing(function (string $url, array $request): array {
            $this->posts[] = $request['body'];

            return [];
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testRequestRestoreNeverStartsAJob(): void
    {
        $result = $this->abilities()->requestRestore(['driveId' => $this->driveId, 'backupId' => $this->backupId]);

        $this->assertTrue($result['requested']);
        $this->assertNull($this->restoreJobs()->status());
        $this->assertSame([], $this->posts);
        $this->assertSame(7, $this->requests()->pending()['requestedBy']);
    }

    public function testRequestRestoreOutputHasNoPaths(): void
    {
        $result = $this->abilities()->requestRestore(['driveId' => $this->driveId, 'backupId' => $this->backupId]);

        $this->assertSame(['requested', 'backupId', 'createdAt', 'size', 'approveAt'], array_keys($result));
        $this->assertSame('https://example.com/wp-admin/admin.php?page=file-manager#/backups', $result['approveAt']);
        $json = (string) json_encode($result, JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString($this->dir, $json);
        $this->assertStringNotContainsString('"/', $json);
    }

    public function testRequestRestoreRefusesATraversalId(): void
    {
        $result = $this->abilities()->requestRestore(['driveId' => $this->driveId, 'backupId' => '../x']);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame('backup_refused', $result->get_error_code());
        $this->assertNull($this->requests()->pending());
    }

    /**
     * Returns the abilities over the test site, drive, jobs and requests.
     */
    private function abilities(): BackupAbilities
    {
        return new BackupAbilities(
            $this->jobs(),
            new BackupDrives($this->drives, fn (DriveRecord $drive): BackupCatalog => new BackupCatalog($this->storage, $this->siteFolderName(), new DriveTempFolder($this->dir . '/tmp'))),
            new BackupBackgroundRunner(fn () => $this->jobs(), fn () => $this->restoreJobs()),
            new BackupSettings(),
            $this->requests()
        );
    }

    /**
     * Returns the restore requests over the test restore jobs and clock.
     */
    private function requests(): RestoreRequests
    {
        return new RestoreRequests($this->restoreJobs(), fn (): int => $this->now);
    }
}
