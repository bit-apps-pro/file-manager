<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Abilities\AbilitySchemas;
use BitApps\FM\Backup\Abilities\BackupAbilities;
use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Error;
use WP_Mock;

require_once __DIR__ . '/BackupJobFixture.php';
require_once __DIR__ . '/../Drive/WpErrorStub.php';

/**
 * The backup abilities: when they are registered, who may run them, and that bad input never reaches the drive.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupAbilitiesTest extends TestCase
{
    use BackupJobFixture;

    private const ID = '20261220-153000-a1b2c3';

    private bool $isAdmin = true;

    private array $registered = [];

    private array $categories = [];

    private array $posts = [];

    protected function setUp(): void
    {
        $this->setUpBackupFixture();
        $this->registered = [];
        $this->categories = [];
        $this->posts      = [];
        WP_Mock::userFunction('current_user_can')->andReturnUsing(fn (string $cap): bool => $this->isAdmin && $cap === 'manage_options');
        WP_Mock::userFunction('wp_salt')->andReturn('test-auth-salt');
        WP_Mock::userFunction('admin_url')->andReturn('https://example.com/wp-admin/admin-ajax.php');
        WP_Mock::userFunction('wp_schedule_single_event')->andReturn(true);
        WP_Mock::userFunction('wp_remote_post')->andReturnUsing(function (string $url, array $request): array {
            $this->posts[] = $request['body'];

            return [];
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNothingRegisteredWithoutAbilitiesApi(): void
    {
        WP_Mock::expectActionNotAdded('wp_abilities_api_init', [$abilities = $this->abilities(), 'registerAbilities']);

        $abilities->register();
        $abilities->registerCategory();
        $abilities->registerAbilities();

        $this->assertFalse(\function_exists('wp_register_ability'));
    }

    public function testNothingRegisteredOnMultisite(): void
    {
        $this->mockAbilitiesApi();
        $this->multisite = true;

        $this->abilities()->registerCategory();
        $this->abilities()->registerAbilities();

        $this->assertSame([], $this->categories);
        $this->assertSame([], $this->registered);
    }

    public function testRegisterHooksTheAbilitiesApi(): void
    {
        $this->mockAbilitiesApi();
        $abilities = $this->abilities();
        WP_Mock::expectActionAdded('wp_abilities_api_categories_init', [$abilities, 'registerCategory']);
        WP_Mock::expectActionAdded('wp_abilities_api_init', [$abilities, 'registerAbilities']);

        $abilities->register();

        WP_Mock::assertHooksAdded();
    }

    public function testRegistersSixAbilitiesWithAnnotations(): void
    {
        $this->register();

        $this->assertSame([BackupAbilities::CATEGORY], array_keys($this->categories));
        $annotations = array_map(static fn (array $ability): array => $ability['meta']['annotations'], $this->registered);
        $this->assertSame([
            'bit-file-manager/list-drives'       => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            'bit-file-manager/list-backups'      => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            'bit-file-manager/create-backup'     => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
            'bit-file-manager/get-backup-status' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
            'bit-file-manager/delete-backup'     => ['readonly' => false, 'destructive' => true, 'idempotent' => true],
            'bit-file-manager/request-restore'   => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
        ], $annotations);
        foreach ($this->registered as $ability) {
            $this->assertSame(BackupAbilities::CATEGORY, $ability['category']);
            $this->assertTrue($ability['meta']['show_in_rest']);
        }
    }

    public function testRequestRestoreSaysAnAdminMustApprove(): void
    {
        $this->register();
        $request = $this->registered['bit-file-manager/request-restore'];

        $this->assertSame("Asks an admin to restore a backup. It never restores by itself: an admin must approve the request on the Backups screen. A restore replaces the site's database and files.", $request['description']);
        $this->assertSame(['driveId', 'backupId'], $request['input_schema']['required']);
        $this->assertSame('^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$', $request['input_schema']['properties']['backupId']['pattern']);
        $this->assertSame(['requested', 'backupId', 'createdAt', 'size', 'approveAt'], array_keys($request['output_schema']['properties']));
    }

    public function testAbilitiesWithoutInputAcceptNoInput(): void
    {
        $this->register();

        foreach (['bit-file-manager/list-drives', 'bit-file-manager/get-backup-status'] as $name) {
            $this->assertSame([], $this->registered[$name]['input_schema']['default'], $name);
        }
    }

    public function testPermissionNeedsManageOptions(): void
    {
        $this->register();

        foreach ($this->registered as $ability) {
            $this->assertTrue(($ability['permission_callback'])());
        }

        $this->isAdmin = false;
        foreach ($this->registered as $ability) {
            $this->assertFalse(($ability['permission_callback'])());
        }
    }

    public function testDeleteNeedsConfirmTrue(): void
    {
        $this->register();
        $delete = $this->registered['bit-file-manager/delete-backup'];

        $this->assertSame(['type' => 'boolean', 'enum' => [true]], $delete['input_schema']['properties']['confirm']);
        $this->assertSame(['driveId', 'backupId', 'confirm'], $delete['input_schema']['required']);
        $this->assertSame('^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$', $delete['input_schema']['properties']['backupId']['pattern']);
        $this->assertStringContainsString('Permanently deletes this backup from the drive. It cannot be undone.', $delete['description']);

        $result = $this->abilities()->deleteBackup(['driveId' => $this->driveId, 'backupId' => self::ID, 'confirm' => false]);

        $this->assertError('backup_refused', 422, $result);
        $this->assertSame([], $this->storage->calls);
    }

    public function testDeleteTakesConfirmFromAQueryString(): void
    {
        $this->storage->add('bit-file-manager-backups/example.com/' . self::ID . '/database-001.zip', 'db');

        $this->assertError('backup_refused', 422, $this->abilities()->deleteBackup(['driveId' => (string) $this->driveId, 'backupId' => self::ID, 'confirm' => 'false']));
        $this->assertSame(['deleted' => self::ID], $this->abilities()->deleteBackup(['driveId' => (string) $this->driveId, 'backupId' => self::ID, 'confirm' => 'true']));
    }

    public function testListDrivesShowsOnlySafeFields(): void
    {
        $this->assertSame(
            ['drives' => [['id' => $this->driveId, 'name' => 'Backups', 'service' => 's3', 'status' => 'connected']]],
            $this->abilities()->listDrives([])
        );
    }

    public function testCreateRunsInTheBackground(): void
    {
        $job = $this->abilities()->createBackup(['driveId' => $this->driveId]);

        $this->assertSame('running', $job['status']);
        $this->assertSame($job['id'], $this->posts[0]['id']);
        $this->assertSame(['job' => $job], $this->abilities()->getBackupStatus([]));
    }

    public function testCreateDefaultsToDatabaseAndFiles(): void
    {
        $job = $this->abilities()->createBackup(['driveId' => $this->driveId]);

        $state   = (string) file_get_contents($this->dir . '/jobs/' . $job['id'] . '/state.json');
        $options = json_decode(substr($state, (int) strpos($state, '{')), true)['options'];
        $this->assertTrue($options['database']);
        $this->assertTrue($options['files']);
        $this->assertArrayNotHasKey('core', $options);
        $this->assertArrayNotHasKey('wpConfig', $options);
    }

    public function testCreateBackupSchemaHasNoCoreOrConfig(): void
    {
        $schema = AbilitySchemas::createInput();

        $this->assertSame(['driveId', 'database', 'files'], array_keys($schema['properties']));
        $this->assertFalse($schema['additionalProperties']);
    }

    public function testCreateWhileBusyIsWpError(): void
    {
        $this->abilities()->createBackup(['driveId' => $this->driveId]);

        $result = $this->abilities()->createBackup(['driveId' => $this->driveId]);

        $this->assertError('backup_busy', 409, $result);
        $this->assertSame('A backup is already running.', $result->get_error_message());
    }

    public function testListAndDeleteBackups(): void
    {
        $this->storage->add('bit-file-manager-backups/example.com/' . self::ID . '/database-001.zip', 'db');

        $this->assertSame([self::ID], array_column($this->abilities()->listBackups(['driveId' => $this->driveId])['backups'], 'id'));
        $this->assertSame(['deleted' => self::ID], $this->abilities()->deleteBackup(['driveId' => $this->driveId, 'backupId' => self::ID, 'confirm' => true]));
        $this->assertArrayNotHasKey('bit-file-manager-backups/example.com/' . self::ID, $this->storage->items);
    }

    public function testDeleteIsLogged(): void
    {
        $this->storage->add('bit-file-manager-backups/example.com/' . self::ID . '/database-001.zip', 'db');

        $this->abilities()->deleteBackup(['driveId' => $this->driveId, 'backupId' => self::ID, 'confirm' => true]);

        $this->assertSame(['backup.delete'], array_column($this->logged, 'command'));
    }

    public function testJobAnswersNeverHoldThePauseKey(): void
    {
        $job = $this->abilities()->createBackup(['driveId' => $this->driveId]);

        $this->assertArrayNotHasKey('pauseKey', $job);
        $this->assertArrayNotHasKey('startedBy', $job);
        $this->assertArrayNotHasKey('pauseKey', $this->abilities()->getBackupStatus([])['job']);
    }

    public function testListShowsEncryptedAndNoAbilityTakesAPassphrase(): void
    {
        $this->register();
        $this->storage->add('bit-file-manager-backups/example.com/' . self::ID . '/database-001.zip', 'db');

        foreach ($this->registered as $ability) {
            $this->assertStringNotContainsString('passphrase', strtolower((string) json_encode($ability['input_schema'] ?? [])));
        }

        $this->assertArrayHasKey('encrypted', $this->abilities()->listBackups(['driveId' => $this->driveId])['backups'][0]);
    }

    public function testUnknownDriveIsRefused(): void
    {
        $this->assertError('backup_refused', 422, $this->abilities()->listBackups(['driveId' => 999]));
    }

    public function testUnexpectedErrorsHideDetails(): void
    {
        $abilities = $this->abilities(static function (): BackupCatalog {
            throw new RuntimeException('/var/www/html/wp-config.php secret-key');
        });

        $result = $abilities->listBackups(['driveId' => $this->driveId]);

        $this->assertError('backup_failed', 500, $result);
        $this->assertSame('The backup action failed. Try again.', $result->get_error_message());
    }

    /**
     * Backup IDs an ability call may send to reach other folders.
     */
    public static function traversalIds(): array
    {
        $ids = [];
        foreach (['../x', '..\\x', '/etc/passwd', 'x/../../y', '%2e%2e%2f', "a\0b", self::ID . '/', self::ID . '/../x', ''] as $id) {
            $ids[json_encode($id)] = [$id];
        }

        return $ids;
    }

    #[DataProvider('traversalIds')]
    public function testDeleteRefusesTraversalId(string $backupId): void
    {
        $result = $this->abilities()->deleteBackup(['driveId' => $this->driveId, 'backupId' => $backupId, 'confirm' => true]);

        $this->assertError('backup_refused', 422, $result);
        $this->assertSame([], $this->storage->calls);
    }

    /**
     * Returns the abilities over the test site, drive and options.
     *
     * @param null|callable(DriveRecord): BackupCatalog $catalogFor
     */
    private function abilities(?callable $catalogFor = null): BackupAbilities
    {
        return new BackupAbilities(
            $this->jobs(),
            new BackupDrives($this->drives, $catalogFor ?? fn (DriveRecord $drive): BackupCatalog => new BackupCatalog($this->storage, 'example.com', new DriveTempFolder($this->dir . '/temp')), $this->backupLog()),
            new BackupBackgroundRunner(fn () => $this->jobs()),
            new BackupSettings()
        );
    }

    /**
     * Mocks the Abilities API and keeps what is registered.
     */
    private function mockAbilitiesApi(): void
    {
        WP_Mock::userFunction('wp_register_ability_category')->andReturnUsing(function (string $slug, array $args): bool {
            $this->categories[$slug] = $args;

            return true;
        });
        WP_Mock::userFunction('wp_register_ability')->andReturnUsing(function (string $name, array $args): bool {
            $this->registered[$name] = $args;

            return true;
        });
    }

    /**
     * Registers the category and the abilities on a single site.
     */
    private function register(): void
    {
        $this->mockAbilitiesApi();
        $abilities = $this->abilities();
        $abilities->registerCategory();
        $abilities->registerAbilities();
    }

    /**
     * Checks that a result is a WP_Error with this code and HTTP status.
     *
     * @param mixed $result
     */
    private function assertError(string $code, int $status, $result): void
    {
        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame($code, $result->get_error_code());
        $this->assertSame(['status' => $status], $result->get_error_data());
    }
}
