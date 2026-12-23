<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Encryption\BackupEncryption;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Http\Controllers\BackupController;
use BitApps\FM\Http\Requests\Backups\BackupDeleteRequest;
use BitApps\FM\Http\Requests\Backups\BackupDownloadRequest;
use BitApps\FM\Http\Requests\Backups\BackupListRequest;
use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Requests\Backups\BackupSettingsRequest;
use BitApps\FM\Http\Requests\Backups\BackupStartRequest;
use BitApps\FM\Http\Services\Backups\BackupFileSender;
use BitApps\FM\Http\Services\Backups\DecryptToolSender;
use BitApps\FM\Http\Services\ZipJob\DownloadOutput;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use WP_Mock;

require_once __DIR__ . '/BackupJobFixture.php';

/**
 * The backups REST routes and the download route: who may call them, how errors answer, and that bad IDs or file names never reach the drive.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupRoutesTest extends TestCase
{
    use BackupJobFixture;

    private const ID = '20261220-153000-a1b2c3';

    private bool $isAdmin = true;

    private array $posts = [];

    /**
     * @var null|callable(DriveRecord): BackupCatalog
     */
    private $catalogFor;

    protected function setUp(): void
    {
        $this->setUpBackupFixture();
        $this->posts      = [];
        $this->catalogFor = null;
        WP_Mock::userFunction('current_user_can')->andReturnUsing(fn (string $cap): bool => $this->isAdmin && $cap === 'manage_options');
        WP_Mock::userFunction('wp_salt')->andReturn('test-auth-salt');
        WP_Mock::userFunction('admin_url')->andReturn('https://example.com/wp-admin/admin-ajax.php');
        WP_Mock::userFunction('wp_schedule_single_event')->andReturn(true);
        WP_Mock::userFunction('wp_clear_scheduled_hook')->andReturn(1);
        WP_Mock::userFunction('wp_remote_post')->andReturnUsing(function (string $url, array $request): array {
            $this->posts[] = $request['body'];

            return [];
        });
    }

    protected function tearDown(): void
    {
        Response::reset();
        $this->tearDownBackupFixture();
    }

    /**
     * Every backups route request class.
     */
    public static function requests(): array
    {
        return [
            'get, step, cancel, decrypt-tool' => [BackupRequest::class],
            'start'                           => [BackupStartRequest::class],
            'list'                            => [BackupListRequest::class],
            'delete'                          => [BackupDeleteRequest::class],
            'settings'                        => [BackupSettingsRequest::class],
            'download'                        => [BackupDownloadRequest::class],
        ];
    }

    #[DataProvider('requests')]
    public function testAllRoutesRefuseNonAdmins(string $class): void
    {
        $this->isAdmin = false;

        $this->assertFalse(self::request($class, [])->authorize());
    }

    #[DataProvider('requests')]
    public function testAllRoutesRefuseMultisite(string $class): void
    {
        $this->multisite = true;

        $this->assertFalse(self::request($class, [])->authorize());
    }

    #[DataProvider('requests')]
    public function testAdminsMayUseEveryRoute(string $class): void
    {
        $this->assertTrue(self::request($class, [])->authorize());
    }

    public function testGetShowsDrivesSettingsAndJob(): void
    {
        $this->controller()->get(self::request(BackupRequest::class, []));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame([
            'drives'   => [['id' => $this->driveId, 'name' => 'Backups', 'status' => 'connected']],
            'settings' => ['partSizeMb' => 500, 'skipPatterns' => [], 'encrypt' => false, 'passphraseStatus' => 'none', 'encryptionAvailable' => true],
            'job'      => null,
        ], Response::getData());
    }

    public function testStartKicksTheBackgroundRun(): void
    {
        $this->diskFree = 1.0e15;

        $this->controller()->start($this->startRequest());

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame('running', Response::getData()['status']);
        $this->assertSame(Response::getData()['id'], $this->posts[0]['id']);
    }

    public function testStartWhileRunningIs409(): void
    {
        $this->controller()->start($this->startRequest());
        Response::reset();

        $this->controller()->start($this->startRequest());

        $this->assertSame(409, Response::getHttpStatusCode());
        $this->assertSame('A backup is already running.', Response::getMessage());
    }

    public function testStartWithoutPartsChosenIs422(): void
    {
        $this->controller()->start(self::request(BackupStartRequest::class, ['driveId' => $this->driveId]));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame('Choose the database, the files, or both.', Response::getMessage());
    }

    public function testStepAndCancelAnswerTheJob(): void
    {
        $this->controller()->start($this->startRequest());

        $this->controller()->step(self::request(BackupRequest::class, []));
        $this->assertContains(Response::getData()['status'], ['running', 'complete']);

        $this->controller()->cancel(self::request(BackupRequest::class, []));
        $this->assertContains(Response::getData()['status'], ['cancelled', 'complete']);
    }

    public function testJobViewsHoldThePauseKeyWhileTheJobRuns(): void
    {
        $this->controller()->start($this->startRequest());
        $key = $this->runner()->pauseKey($this->store()->current());
        $this->assertSame($key, Response::getData()['pauseKey']);

        $this->controller()->get(self::request(BackupRequest::class, []));
        $this->assertSame($key, Response::getData()['job']['pauseKey']);

        $this->controller()->step(self::request(BackupRequest::class, []));
        $this->assertSame(Response::getData()['status'] === 'running' ? $key : null, Response::getData()['pauseKey']);

        $this->controller()->cancel(self::request(BackupRequest::class, []));
        $this->assertNull(Response::getData()['pauseKey']);
    }

    public function testDeleteIsLogged(): void
    {
        $this->addCompleteBackup();

        $this->controller()->delete(self::request(BackupDeleteRequest::class, ['driveId' => $this->driveId, 'backupId' => self::ID]));

        $this->assertSame([[
            'command' => 'backup.delete',
            'service' => 's3',
            'drive'   => 'Backups',
            'notes'   => ['Backup ID: ' . self::ID],
            'userId'  => null,
        ]], $this->logged);
    }

    public function testSettingsAreSavedAndBadOnesAre422(): void
    {
        $this->controller()->settings(self::request(BackupSettingsRequest::class, ['partSizeMb' => 200, 'skipPatterns' => ['*.log']]));
        $this->assertSame(['partSizeMb' => 200, 'skipPatterns' => ['*.log'], 'encrypt' => false, 'passphraseStatus' => 'none', 'encryptionAvailable' => true], Response::getData());
        $this->assertSame(['partSizeMb' => 200, 'skipPatterns' => ['*.log'], 'encrypt' => false], $this->options[BackupSettings::OPTION]);

        $this->controller()->settings(self::request(BackupSettingsRequest::class, ['partSizeMb' => 5]));
        $this->assertSame(422, Response::getHttpStatusCode());
    }

    public function testSettingsRefuseEncryptWithoutPassphrase(): void
    {
        $this->controller()->settings(self::request(BackupSettingsRequest::class, ['partSizeMb' => 200, 'encrypt' => true]));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame(BackupEncryption::NOT_SET, Response::getMessage());
        $this->assertArrayNotHasKey(BackupSettings::OPTION, $this->options);
    }

    public function testShortPassphraseIsRefusedAndNothingIsSaved(): void
    {
        $this->controller()->settings(self::request(BackupSettingsRequest::class, ['partSizeMb' => 200, 'encrypt' => true, 'passphrase' => 'too short']));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame(BackupEncryption::TOO_SHORT, Response::getMessage());
        $this->assertArrayNotHasKey(BackupSettings::OPTION, $this->options);
        $this->assertArrayNotHasKey(BackupPassphrase::OPTION, $this->options);
    }

    public function testSettingsSaveThePassphraseSealedAndNeverEchoIt(): void
    {
        $passphrase = '  a long passphrase 1 ';

        $this->controller()->settings(self::request(BackupSettingsRequest::class, ['partSizeMb' => 200, 'encrypt' => true, 'passphrase' => $passphrase]));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame([true, 'set'], [Response::getData()['encrypt'], Response::getData()['passphraseStatus']]);
        $this->assertStringNotContainsString(trim($passphrase), (string) json_encode(Response::getData()));
        $this->assertStringNotContainsString(trim($passphrase), (string) $this->options[BackupPassphrase::OPTION]);
        $this->assertSame($passphrase, $this->sitePassphrase()->read());
    }

    public function testEmptyPassphraseKeepsTheSavedOne(): void
    {
        $this->sitePassphrase()->set('the saved passphrase');

        $this->controller()->settings(self::request(BackupSettingsRequest::class, ['partSizeMb' => 200, 'encrypt' => true, 'passphrase' => '']));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame('the saved passphrase', $this->sitePassphrase()->read());
    }

    public function testRemovePassphraseTurnsEncryptionOff(): void
    {
        $this->sitePassphrase()->set('the saved passphrase');

        $this->controller()->settings(self::request(BackupSettingsRequest::class, ['partSizeMb' => 200, 'encrypt' => true, 'removePassphrase' => true]));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame([false, 'none'], [Response::getData()['encrypt'], Response::getData()['passphraseStatus']]);
        $this->assertArrayNotHasKey(BackupPassphrase::OPTION, $this->options);
    }

    public function testGetShowsPassphraseStatusOnly(): void
    {
        $this->sitePassphrase()->set('the saved passphrase');

        $this->controller()->get(self::request(BackupRequest::class, []));

        $this->assertSame(['set', true], [Response::getData()['settings']['passphraseStatus'], Response::getData()['settings']['encryptionAvailable']]);
        $this->assertStringNotContainsString('the saved passphrase', (string) json_encode(Response::getData()));
    }

    public function testListAndDelete(): void
    {
        $this->storage->add('bit-file-manager-backups/example.com/' . self::ID . '/database-001.zip', 'db');

        $this->controller()->list(self::request(BackupListRequest::class, ['driveId' => $this->driveId]));
        $this->assertSame([self::ID], array_column(Response::getData()['backups'], 'id'));

        $this->controller()->delete(self::request(BackupDeleteRequest::class, ['driveId' => $this->driveId, 'backupId' => self::ID]));
        $this->assertSame(['backupId' => self::ID], Response::getData());
        $this->assertArrayNotHasKey('bit-file-manager-backups/example.com/' . self::ID, $this->storage->items);
    }

    public function testUnknownDriveIs422(): void
    {
        $this->controller()->list(self::request(BackupListRequest::class, ['driveId' => 999]));

        $this->assertSame(422, Response::getHttpStatusCode());
    }

    public function testErrorsNeverHoldServerPathsOrSecrets(): void
    {
        $this->catalogFor = static function (): BackupCatalog {
            throw new RuntimeException('/var/www/html/wp-config.php secret-key');
        };

        $this->controller()->list(self::request(BackupListRequest::class, ['driveId' => $this->driveId]));

        $this->assertSame(500, Response::getHttpStatusCode());
        $this->assertSame('The backup action failed. Try again.', Response::getMessage());
        $this->assertStringNotContainsString('/var/www', (string) json_encode(Response::getData()));
    }

    public function testDownloadRedirectsWhenALinkExists(): void
    {
        $this->addCompleteBackup();
        $this->storage->linkBase = 'https://drive.example/';
        $output                  = self::recordingOutput();

        (new BackupFileSender())->send($this->catalog(), self::ID, 'database-001.zip', $output);

        $this->assertSame(302, $output->status);
        $this->assertSame('https://drive.example/bit-file-manager-backups/example.com/' . self::ID . '/database-001.zip', $output->headers['Location']);
        $this->assertSame('', $output->body);
    }

    public function testDownloadRelaysWhenNoLink(): void
    {
        $this->addCompleteBackup();
        $output = self::recordingOutput();

        (new BackupFileSender())->send($this->catalog(), self::ID, 'database-001.zip', $output);

        $this->assertSame(200, $output->status);
        $this->assertSame('application/zip', $output->headers['Content-Type']);
        $this->assertSame('6', $output->headers['Content-Length']);
        $this->assertStringContainsString('database-001.zip', $output->headers['Content-Disposition']);
        $this->assertSame('dbdata', $output->body);
    }

    public function testManifestIsSentAsJson(): void
    {
        $this->addCompleteBackup();
        $output = self::recordingOutput();

        (new BackupFileSender())->send($this->catalog(), self::ID, 'manifest.json', $output);

        $this->assertSame('application/json', $output->headers['Content-Type']);
    }

    public function testDecryptToolRouteNeedsAnAdminAndSendsTheScript(): void
    {
        $this->isAdmin = false;
        $this->assertFalse(self::request(BackupRequest::class, [])->authorize());
        $output = self::recordingOutput();

        (new DecryptToolSender())->send($output);

        $this->assertSame(200, $output->status);
        $this->assertSame('text/plain; charset=utf-8', $output->headers['Content-Type']);
        $this->assertStringStartsWith('attachment; filename="bfm-decrypt.php"', $output->headers['Content-Disposition']);
        $this->assertSame('nosniff', $output->headers['X-Content-Type-Options']);
        $this->assertSame(file_get_contents(__DIR__ . '/../../backend/tools/bfm-decrypt.php'), $output->body);
        $this->assertSame((string) \strlen($output->body), $output->headers['Content-Length']);
        $this->assertStringContainsString("Route::middleware('nonce:admin')->get('backups/decrypt-tool', [BackupController::class, 'decryptTool']);", (string) file_get_contents(__DIR__ . '/../../backend/hooks/ajax.php'));
    }

    public function testDownloadRefusesUnknownFile(): void
    {
        $this->addCompleteBackup();
        $this->storage->add('bit-file-manager-backups/example.com/' . self::ID . '/uploads-001.zip', 'not listed');

        $this->controller()->download(self::request(BackupDownloadRequest::class, ['driveId' => $this->driveId, 'backupId' => self::ID, 'file' => 'uploads-001.zip']));

        $this->assertSame(422, Response::getHttpStatusCode());
    }

    public static function attacks(): array
    {
        $attacks = [];
        foreach (['../x', '..\\x', '/etc/passwd', 'x/../../y', '%2e%2e%2f', "a\0b", self::ID . '/', self::ID . '/../x', ''] as $value) {
            $attacks['delete id ' . json_encode($value)]   = ['delete', $value, 'database-001.zip'];
            $attacks['download id ' . json_encode($value)] = ['download', $value, 'database-001.zip'];
        }

        foreach (['../manifest.json', 'manifest.json/../x', 'database-001.zip/', '..\\database-001.zip', '/etc/passwd', "database-001.zip\0", 'state.json'] as $value) {
            $attacks['download file ' . json_encode($value)] = ['download', self::ID, $value];
        }

        return $attacks;
    }

    #[DataProvider('attacks')]
    public function testTraversalInputsAre422(string $route, string $backupId, string $file): void
    {
        $fields = ['driveId' => $this->driveId, 'backupId' => $backupId, 'file' => $file];

        $route === 'delete'
            ? $this->controller()->delete(self::request(BackupDeleteRequest::class, $fields))
            : $this->controller()->download(self::request(BackupDownloadRequest::class, $fields));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame([], $this->storage->calls);
    }

    /**
     * Returns the controller over the test site, drive and options.
     */
    private function controller(): BackupController
    {
        return new BackupController($this->jobs(), new BackupDrives($this->drives, $this->catalogFor ?? fn (DriveRecord $drive): BackupCatalog => $this->catalog(), $this->backupLog()), new BackupBackgroundRunner(fn () => $this->jobs()), new BackupSettings(), $this->sitePassphrase());
    }

    /**
     * Returns the catalog of the test site on the in-memory drive.
     */
    private function catalog(): BackupCatalog
    {
        return new BackupCatalog($this->storage, 'example.com', new DriveTempFolder($this->dir . '/temp'));
    }

    /**
     * Returns a start request for a full backup on the test drive.
     */
    private function startRequest(): BackupStartRequest
    {
        return self::request(BackupStartRequest::class, ['driveId' => $this->driveId, 'database' => true, 'files' => true]);
    }

    /**
     * Stores a complete backup with one database part.
     */
    private function addCompleteBackup(): void
    {
        $root = 'bit-file-manager-backups/example.com/' . self::ID . '/';
        $this->storage->add($root . 'database-001.zip', 'dbdata');
        $this->storage->add($root . 'manifest.json', (string) json_encode([
            'format' => 1,
            'id'     => self::ID,
            'parts'  => [['file' => 'database-001.zip', 'source' => 'database', 'size' => 6, 'sha256' => hash('sha256', 'dbdata')]],
        ]));
        $this->storage->calls = [];
    }

    /**
     * Returns an output that records the status, headers and body.
     */
    private static function recordingOutput(): DownloadOutput
    {
        return new class() implements DownloadOutput {
            public int $status = 0;

            public array $headers = [];

            public string $body = '';

            public function begin(int $status, array $headers): void
            {
                $this->status  = $status;
                $this->headers = $headers;
            }

            public function write(string $bytes): void
            {
                $this->body .= $bytes;
            }
        };
    }

    /**
     * Builds a request without the router, with these fields.
     *
     * @template T of Request
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function request(string $class, array $fields)
    {
        $request = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach ($fields as $name => $value) {
            $request->{$name} = $value;
        }

        return $request;
    }
}
