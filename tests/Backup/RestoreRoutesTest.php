<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Job\BackgroundJob;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Job\BackupLock;
use BitApps\FM\Backup\Job\SitePause;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Backup\Restore\RestoreRequests;
use BitApps\FM\Http\Controllers\RestoreController;
use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Requests\Restore\RestoreBackupRequest;
use BitApps\FM\Http\Requests\Restore\RestoreStartRequest;
use BitApps\FM\Http\Rules\RestoreOptionsRule;
use BitApps\FM\Tests\Backup\Restore\RestoreJobFixture;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_Mock;

require_once __DIR__ . '/Restore/RestoreJobFixture.php';

/**
 * The restore REST routes: who may call them, what the screen sees, and that bad IDs never reach the drive.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreRoutesTest extends TestCase
{
    use RestoreJobFixture;

    private bool $isAdmin = true;

    private array $posts = [];

    protected function setUp(): void
    {
        $this->setUpRestoreFixture();
        $this->posts = [];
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
     * Every restore route request class.
     */
    public static function routeRequests(): array
    {
        return [
            'get, step, cancel, keep, undo, reject'          => [BackupRequest::class],
            'preview, approve'                               => [RestoreBackupRequest::class],
            'start'                                          => [RestoreStartRequest::class],
        ];
    }

    #[DataProvider('routeRequests')]
    public function testAllRoutesRefuseNonAdmins(string $class): void
    {
        $this->isAdmin = false;

        $this->assertFalse(self::request($class, [])->authorize());
    }

    #[DataProvider('routeRequests')]
    public function testAllRoutesRefuseMultisite(string $class): void
    {
        $this->multisite = true;

        $this->assertFalse(self::request($class, [])->authorize());
    }

    #[DataProvider('routeRequests')]
    public function testAdminsMayUseEveryRoute(string $class): void
    {
        $this->assertTrue(self::request($class, [])->authorize());
    }

    public function testStartValidatesTheOptionsAndIds(): void
    {
        $rules = self::request(RestoreStartRequest::class, [])->rules();

        $this->assertContains(RestoreOptionsRule::class, $rules['options']);
        $this->assertContains('BitApps\FM\Http\Rules\BackupIdRule', $rules['backupId']);
        $this->assertContains('BitApps\FM\Http\Rules\BackupIdRule', $rules['typedId']);
        $this->assertContains('BitApps\FM\Http\Rules\BackupIdRule', self::request(RestoreBackupRequest::class, [])->rules()['backupId']);
    }

    public function testOptionsRuleAcceptsOnlyKnownYesNoChoices(): void
    {
        $rule = new RestoreOptionsRule();

        $this->assertTrue($rule->validate(['database' => true, 'files' => 'false', 'safetyBackup' => '1', 'trustUnsigned' => false]));
        $this->assertTrue($rule->validate([]));
        $this->assertFalse($rule->validate(['core' => true]));
        $this->assertFalse($rule->validate(['database' => 'maybe']));
        $this->assertFalse($rule->validate(['database' => ['x']]));
        $this->assertFalse($rule->validate('database'));
    }

    public function testPreviewShowsTheChecksAndReadsOnlyTheManifest(): void
    {
        $this->storage->calls = [];

        $this->controller()->preview($this->backupRequest());

        $this->assertSame(200, Response::getHttpStatusCode());
        $data = Response::getData();
        $this->assertSame(['backup', 'signed', 'sameSite', 'encrypted', 'passphraseFits', 'contents', 'defaults', 'needsBytes', 'freeBytes', 'refusal'], array_keys($data));
        $this->assertSame([$this->backupId, true, true, null], [$data['backup']['id'], $data['signed'], $data['sameSite'], $data['refusal']]);
        $this->assertTrue($data['defaults']['safetyBackup']);
        $this->assertFalse($data['defaults']['trustUnsigned']);
        $this->assertGreaterThan(0, $data['needsBytes']);
        $this->assertSame(1, $this->storage->callCount('download') + $this->storage->callCount('downloadRange'));
    }

    public function testPreviewOfAnUnsignedBackupLeavesTheChoiceToTheAdmin(): void
    {
        $this->breakSignature();

        $this->controller()->preview($this->backupRequest());

        $this->assertSame([false, null], [Response::getData()['signed'], Response::getData()['refusal']]);
    }

    public function testPreviewShowsTheRefusal(): void
    {
        $this->diskFree = 0.0;

        $this->controller()->preview($this->backupRequest());

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertStringStartsWith('Not enough free disk space.', Response::getData()['refusal']);
    }

    public function testPreviewNeverReturnsPaths(): void
    {
        $this->controller()->preview($this->backupRequest());

        $json = (string) json_encode(Response::getData(), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString($this->dir, $json);
        $this->assertStringNotContainsString('"/', $json);
    }

    public function testStartKicksTheBackgroundRun(): void
    {
        $this->controller()->start($this->startRequest());

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame([RestoreJobRecord::RUNNING, $this->backupId], [Response::getData()['status'], Response::getData()['backupId']]);
        $this->assertSame([BackgroundJob::RESTORE, Response::getData()['id']], [$this->posts[0]['kind'], $this->posts[0]['id']]);
    }

    public function testStartRefusalHasTheSafeMessage(): void
    {
        $this->diskFree = 0.0;

        $this->controller()->start($this->startRequest());

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertStringStartsWith('Not enough free disk space. The restore needs about ', Response::getMessage());
        $this->assertSame([], $this->posts);
    }

    public function testStartPassesThePassphraseUnchanged(): void
    {
        $passphrase = '  x y z 123456 ';
        $id         = $this->encryptedBackup($passphrase);
        $this->sitePassphrase()->remove();

        $this->controller()->start(self::request(RestoreStartRequest::class, ['driveId' => $this->driveId, 'backupId' => $id, 'options' => ['safetyBackup' => false], 'passphrase' => $passphrase]));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame(RestoreJobRecord::RUNNING, Response::getData()['status']);
    }

    public function testNoAnswerContainsThePassphrase(): void
    {
        $passphrase = 'a secret phrase 4242';
        $id         = $this->encryptedBackup($passphrase);
        $answers    = [];

        $this->controller()->start(self::request(RestoreStartRequest::class, ['driveId' => $this->driveId, 'backupId' => $id, 'options' => ['safetyBackup' => false], 'passphrase' => $passphrase]));
        $answers[] = Response::getData();
        $this->controller()->preview(self::request(RestoreBackupRequest::class, ['driveId' => $this->driveId, 'backupId' => $id]));
        $answers[] = Response::getData();
        $this->controller()->get(self::request(BackupRequest::class, []));
        $answers[] = Response::getData();
        $this->controller()->step(self::request(BackupRequest::class, []));
        $answers[] = Response::getData();

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertStringNotContainsString($passphrase, (string) json_encode($answers));
    }

    public function testStartWithAnUnknownOptionIs422(): void
    {
        $this->controller()->start($this->startRequest(['core' => true]));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertNull($this->restoreJobs()->status());
    }

    public function testGetShowsTheRestoreAndTheRequest(): void
    {
        $this->controller()->get(self::request(BackupRequest::class, []));
        $this->assertSame(['job' => null, 'request' => null, 'warnings' => []], Response::getData());

        $this->requests()->create($this->driveId, $this->backupId, 7);
        $this->controller()->start($this->startRequest());
        $this->controller()->get(self::request(BackupRequest::class, []));

        $this->assertSame(RestoreJobRecord::RUNNING, Response::getData()['job']['status']);
        $this->assertSame($this->backupId, Response::getData()['request']['backupId']);
    }

    public function testGetListsTheWarningsWhileTheRestoreWaits(): void
    {
        $this->writeFiles(['site/wp-content/plugins/file-manager/file-manager.php' => 'live plugin']);
        $this->backupId = $this->jobs()->start($this->backupOptions())->id();
        $this->runToEnd();
        $this->startRestore();
        $this->runRestore();

        $this->controller()->get(self::request(BackupRequest::class, []));

        $this->assertSame(RestoreJobRecord::WAITING, Response::getData()['job']['status']);
        $this->assertContains('Not restored (protected): wp-content/plugins/file-manager', Response::getData()['warnings']);
    }

    public function testStepAndCancelAnswerTheRestore(): void
    {
        $this->controller()->start($this->startRequest());

        $this->controller()->step(self::request(BackupRequest::class, []));
        $this->assertSame(RestoreJobRecord::RUNNING, Response::getData()['status']);

        $this->controller()->cancel(self::request(BackupRequest::class, []));
        $this->assertSame(RestoreJobRecord::CANCELLED, Response::getData()['status']);
    }

    public function testStepGivesThePauseKeyOnlyWhileTheRestorePausesTheSite(): void
    {
        $this->controller()->start($this->startRequest());
        $this->controller()->step(self::request(BackupRequest::class, []));
        $this->assertNull(Response::getData()['pauseKey']);

        $this->runRestore(0.0, fn (): bool => is_file($this->dir . '/site/.maintenance'));
        $lock = BackupLock::take($this->restoreStore()->folder(), false, BackupLock::RESTORE);
        $this->controller()->step(self::request(BackupRequest::class, []));
        BackupLock::release($lock);

        $key = (new SitePause($this->dir . '/site', fn (): int => $this->now))->key();
        $this->assertNotNull($key);
        $this->assertSame($key, Response::getData()['pauseKey']);
    }

    public function testKeepAnswersTheKeptRestore(): void
    {
        $this->startRestore();
        $this->runRestore();

        $this->controller()->keep(self::request(BackupRequest::class, []));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame(RestoreJobRecord::COMPLETE, Response::getData()['status']);
    }

    public function testUndoAnswersTheUndoneRestore(): void
    {
        $this->startRestore();
        $this->runRestore();

        $this->controller()->undo(self::request(BackupRequest::class, []));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame(RestoreJobRecord::UNDONE, Response::getData()['status']);
    }

    public function testKeepWhileRunningIs422(): void
    {
        $this->startRestore();

        $this->controller()->keep(self::request(BackupRequest::class, []));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame('Keep or undo is possible only while the restore waits for your choice.', Response::getMessage());
    }

    public function testApproveStartsTheRequestedRestore(): void
    {
        $this->requests()->create($this->driveId, $this->backupId, 7);

        $this->controller()->approve($this->backupRequest());

        $this->assertSame(RestoreJobRecord::RUNNING, Response::getData()['status']);
        $this->assertSame(BackgroundJob::RESTORE, $this->posts[0]['kind']);
        $this->assertNull($this->requests()->pending());
    }

    public function testApproveWithoutARequestIs422(): void
    {
        $this->controller()->approve($this->backupRequest());

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame(RestoreRequests::NONE_PENDING, Response::getMessage());
    }

    public function testRejectRemovesTheRequest(): void
    {
        $this->requests()->create($this->driveId, $this->backupId, 7);

        $this->controller()->reject(self::request(BackupRequest::class, []));

        $this->assertSame(['request' => null], Response::getData());
        $this->assertNull($this->requests()->pending());
        $this->assertNull($this->restoreJobs()->status());
    }

    /**
     * Backup IDs a request may send to reach other folders.
     */
    public static function traversalIds(): array
    {
        $ids = [];
        foreach (['../x', '..\\x', '/etc/passwd', '%2e%2e%2f', "a\0b", '20261220-153000-a1b2c3/../x', ''] as $id) {
            $ids['preview ' . json_encode($id)] = ['preview', $id];
            $ids['start ' . json_encode($id)]   = ['start', $id];
        }

        return $ids;
    }

    #[DataProvider('traversalIds')]
    public function testTraversalIdsAre422BeforeTheDrive(string $route, string $backupId): void
    {
        $this->storage->calls = [];
        $fields               = ['driveId' => $this->driveId, 'backupId' => $backupId, 'options' => [], 'typedId' => ''];

        $route === 'preview'
            ? $this->controller()->preview(self::request(RestoreBackupRequest::class, $fields))
            : $this->controller()->start(self::request(RestoreStartRequest::class, $fields));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame([], $this->storage->calls);
    }

    /**
     * Returns the controller over the test restore jobs, requests and background runner.
     */
    private function controller(): RestoreController
    {
        return new RestoreController($this->restoreJobs(), $this->requests(), new BackupBackgroundRunner(fn () => $this->jobs(), fn () => $this->restoreJobs()));
    }

    /**
     * Returns the restore requests over the test restore jobs and clock.
     */
    private function requests(): RestoreRequests
    {
        return new RestoreRequests($this->restoreJobs(), fn (): int => $this->now);
    }

    /**
     * Returns a preview request for the fixture backup.
     */
    private function backupRequest(): RestoreBackupRequest
    {
        return self::request(RestoreBackupRequest::class, ['driveId' => $this->driveId, 'backupId' => $this->backupId]);
    }

    /**
     * Returns a start request for the fixture backup with these options.
     */
    private function startRequest(array $options = []): RestoreStartRequest
    {
        return self::request(RestoreStartRequest::class, ['driveId' => $this->driveId, 'backupId' => $this->backupId, 'options' => $options, 'typedId' => '']);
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
