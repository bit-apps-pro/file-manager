<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud\OneDrive;

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\OneDrive\OneDriveStorage;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Tests\Drive\Cloud\FakeTokenSource;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../FakeHttpTransport.php';
require_once __DIR__ . '/../FakeTokenSource.php';

/**
 * OneDrive storage calls against answers in the shape Microsoft Graph documents.
 *
 * @internal
 *
 * @coversNothing
 */
final class OneDriveStorageTest extends TestCase
{
    private const DRIVE = 'https://graph.microsoft.com/v1.0/me/drive';

    private const UPLOAD_URL = 'https://sn3302.up.1drv.com/up/fe6987415ace7X4e1eF866337';

    private const MONITOR = 'https://api.onedrive.com/monitor/4A3407B5';

    private const CHUNK = 10485760;

    private FakeHttpTransport $http;

    private string $tmp;

    private int $sleeps = 0;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
        $this->tmp  = (string) tempnam(sys_get_temp_dir(), 'bfm-onedrive-');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
    }

    public function testAccountWithoutOneDriveGetsAClearMessage(): void
    {
        $this->json(['error' => ['code' => 'itemNotFound', 'message' => 'Item does not exist']], 404);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('This Microsoft account has no OneDrive yet. Open onedrive.com once with this account, then try again.');

        $this->storage()->list('');
    }

    public function testOrganizationWithoutOneDriveGetsAClearMessage(): void
    {
        $this->json(['error' => ['code' => 'BadRequest', 'message' => 'Tenant does not have a SPO license.']], 400);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('This work or school account has no OneDrive. The organization needs a Microsoft 365 plan that includes OneDrive.');

        $this->storage()->list('');
    }

    public function testOtherBadRequestsKeepTheirMessage(): void
    {
        $this->json(['error' => ['code' => 'BadRequest', 'message' => 'Something else']], 400);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('HTTP 400');

        $this->storage()->list('');
    }

    public function testListPagesWithNextLinkAndLocksOneNote(): void
    {
        $next = self::DRIVE . '/root/children?$skiptoken=X';
        $this->json(['value' => [self::folder('F-docs', 'docs'), self::file('F-a', 'a.txt', 5)], '@odata.nextLink' => $next]);
        $this->json(['value' => [['id' => 'F-nb', 'name' => 'Notes', 'package' => ['type' => 'oneNote'], 'folder' => ['childCount' => 1]]]]);

        $items = $this->storage()->list('');

        $byPath = array_combine(array_map(static fn (StorageItem $i): string => $i->path(), $items), $items);
        $this->assertSame(['docs', 'a.txt', 'Notes'], array_keys($byPath));
        $this->assertTrue($byPath['docs']->isFolder());
        $this->assertSame('text/plain', $byPath['a.txt']->mime());
        $this->assertTrue($byPath['Notes']->locked());
        $this->assertStringStartsWith(self::DRIVE . '/root/children?', $this->http->sent()[0]->url());
        $this->assertSame($next, $this->http->sent()[1]->url());
        $this->assertSame('Bearer AT-1', self::header($this->http->sent()[0], 'Authorization'));
    }

    public function testNextLinkToAnotherHostIsRefused(): void
    {
        $this->json(['value' => [], '@odata.nextLink' => 'https://evil.example.com/children']);

        $this->expectException(StorageException::class);

        $this->storage()->test();
    }

    public function testStartFolderIsListedById(): void
    {
        $this->json(['value' => []]);

        $this->storage('F-start')->test();

        $this->assertStringStartsWith(self::DRIVE . '/items/F-start/children?', $this->http->sent()[0]->url());
    }

    public function testDownloadFollowsRedirectWithoutAuthorization(): void
    {
        $this->json(['value' => [self::file('F-a', 'a.txt', 5)]]);
        $this->http->queue(new HttpResponse(302, ['Location' => 'https://public.dm.files.1drv.com/y4m?sig=1'], ''));
        $this->http->queue(new HttpResponse(206, ['Content-Range' => 'bytes 2-4/5'], 'llo'));

        $this->storage()->downloadRange('a.txt', 2, 3, $this->tmp);

        $sent = $this->http->sent();
        $this->assertSame('llo', file_get_contents($this->tmp));
        $this->assertSame(self::DRIVE . '/items/F-a/content', $sent[1]->url());
        $this->assertSame('Bearer AT-1', self::header($sent[1], 'Authorization'));
        $this->assertNull(self::header($sent[2], 'Authorization'));
        $this->assertSame('bytes=2-4', self::header($sent[2], 'Range'));
    }

    public function testMakeFolder(): void
    {
        $this->json(['value' => []]);
        $this->json(self::folder('F-new', 'new'));

        $this->assertTrue($this->storage()->makeFolder('new')->isFolder());

        $request = $this->http->sent()[1];
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::DRIVE . '/root/children', $request->url());
        $this->assertSame(['name' => 'new', 'folder' => [], '@microsoft.graph.conflictBehavior' => 'fail'], json_decode($request->body(), true));
    }

    public function testTrashDeletesToTheRecycleBin(): void
    {
        $this->json(['value' => [self::file('F-a', 'a.txt', 5)]]);
        $this->http->queue(new HttpResponse(204, [], ''));

        $this->storage()->trash('a.txt');

        $this->assertSame('DELETE', $this->http->sent()[1]->method());
        $this->assertSame(self::DRIVE . '/items/F-a', $this->http->sent()[1]->url());
    }

    public function testDeleteForGoodUsesPermanentDelete(): void
    {
        $this->json(['value' => [self::file('F-a', 'a.txt', 5)]]);
        $this->http->queue(new HttpResponse(204, [], ''));

        $this->storage()->delete('a.txt');

        $this->assertSame('POST', $this->http->sent()[1]->method());
        $this->assertSame(self::DRIVE . '/items/F-a/permanentDelete', $this->http->sent()[1]->url());
        $this->assertCount(2, $this->http->sent());
    }

    public function testPermanentDeleteFallsBackToTheRecycleBin(): void
    {
        $this->json(['value' => [self::file('F-a', 'a.txt', 5)]]);
        $this->http->queue(new HttpResponse(405, [], ''));
        $this->http->queue(new HttpResponse(204, [], ''));

        $this->storage()->delete('a.txt');

        $this->assertSame('DELETE', $this->http->sent()[2]->method());
        $this->assertSame(self::DRIVE . '/items/F-a', $this->http->sent()[2]->url());
    }

    public function testMoveAndRename(): void
    {
        $this->json(['value' => [self::file('F-a', 'a.txt', 5), self::folder('F-docs', 'docs')]]);
        $this->json(['value' => []]);
        $this->json(self::file('F-a', 'c.txt', 5));

        $this->assertSame('docs/c.txt', $this->storage()->move('a.txt', 'docs/c.txt')->path());

        $request = $this->http->sent()[2];
        $this->assertSame('PATCH', $request->method());
        $this->assertSame(self::DRIVE . '/items/F-a', $request->url());
        $this->assertSame(['name' => 'c.txt', 'parentReference' => ['id' => 'F-docs']], json_decode($request->body(), true));
    }

    public function testCopyPollsTheMonitor(): void
    {
        $this->json(['value' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(['id' => 'DRIVE-1']);
        $this->json(['id' => 'ROOT-ID']);
        $this->http->queue(new HttpResponse(202, ['Location' => self::MONITOR], ''));
        $this->json(['status' => 'inProgress', 'percentageComplete' => 27.8], 202);
        $this->json(['status' => 'completed', 'resourceId' => 'F-copy', 'percentageComplete' => 100.0], 202);

        $item = $this->storage()->copy('a.txt', 'b.txt');

        $sent = $this->http->sent();
        $this->assertSame('b.txt', $item->path());
        $this->assertSame(self::DRIVE . '/items/F-a/copy', $sent[3]->url());
        $this->assertSame(['parentReference' => ['driveId' => 'DRIVE-1', 'id' => 'ROOT-ID'], 'name' => 'b.txt'], json_decode($sent[3]->body(), true));
        $this->assertSame(self::MONITOR, $sent[4]->url());
        $this->assertNull(self::header($sent[4], 'Authorization'));
        $this->assertSame(1, $this->sleeps);
    }

    public function testCopyTimeoutMessage(): void
    {
        $this->json(['value' => [self::file('F-a', 'a.txt', 5), self::folder('F-docs', 'docs')]]);
        $this->json(['value' => []]);
        $this->json(['id' => 'DRIVE-1']);
        $this->http->queue(new HttpResponse(202, ['Location' => self::MONITOR], ''));
        for ($i = 0; $i < 20; ++$i) {
            $this->json(['status' => 'inProgress'], 202);
        }

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('OneDrive is still copying. Refresh the folder in a minute.');

        $this->storage()->copy('a.txt', 'docs/a.txt');
    }

    public function testSmallUploadPutsTheContent(): void
    {
        file_put_contents($this->tmp, 'tiny');
        $this->json(['value' => []]);
        $this->json(self::file('F-n', 'n.txt', 4), 201);

        $this->storage()->write('n.txt', $this->tmp);

        $request = $this->http->sent()[1];
        $this->assertSame('PUT', $request->method());
        $this->assertSame(self::DRIVE . '/root:/n.txt:/content?%40microsoft.graph.conflictBehavior=replace', $request->url());
        $this->assertSame('tiny', $request->body());
    }

    public function testSmallUploadOverAnOldFileReplacesItsContent(): void
    {
        file_put_contents($this->tmp, 'tiny');
        $this->json(['value' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(self::file('F-a', 'a.txt', 4));

        $this->storage()->write('a.txt', $this->tmp);

        $this->assertSame(self::DRIVE . '/items/F-a/content', $this->http->sent()[1]->url());
    }

    public function testResumableUploadIsSealedAndSendsNoToken(): void
    {
        $total = self::CHUNK + 5;
        $this->json(['value' => [self::folder('F-docs', 'docs')]]);
        $this->json(['value' => []]);
        $this->json(['uploadUrl' => self::UPLOAD_URL, 'expirationDateTime' => '2026-12-30T00:00:00Z']);
        $this->json(['nextExpectedRanges' => [self::CHUNK . '-']], 202);
        $this->json(self::file('F-big', 'big.zip', $total), 201);
        $this->json(['value' => [self::file('F-big', 'big.zip', $total)]]);

        $storage = $this->storage();
        $session = $storage->startUpload('docs/big.zip', $total);
        $session = $storage->uploadPart($session, str_repeat('a', self::CHUNK));
        $session = $storage->uploadPart($session, 'bbbbb');
        $item    = $storage->finishUpload($session);

        $sent = $this->http->sent();
        $this->assertSame($total, $item->size());
        $this->assertStringNotContainsString('1drv', $session->uploadId());
        $this->assertSame(self::DRIVE . '/items/F-docs:/big.zip:/createUploadSession', $sent[2]->url());
        $this->assertSame(['item' => ['@microsoft.graph.conflictBehavior' => 'replace']], json_decode($sent[2]->body(), true));
        $this->assertSame(self::UPLOAD_URL, $sent[3]->url());
        $this->assertNull(self::header($sent[3], 'Authorization'));
        $this->assertSame('bytes 0-' . (self::CHUNK - 1) . '/' . $total, self::header($sent[3], 'Content-Range'));
        $this->assertSame('bytes ' . self::CHUNK . '-' . ($total - 1) . '/' . $total, self::header($sent[4], 'Content-Range'));
    }

    public function testLostAnswerIsRecoveredFromTheSessionStatus(): void
    {
        $this->json(['value' => []]);
        $this->json(['uploadUrl' => self::UPLOAD_URL]);
        $this->http->queue(new HttpResponse(416, [], '{"error":{"code":"invalidRange"}}'));
        $this->json(['nextExpectedRanges' => ['4-']]);

        $storage = $this->storage();
        $session = $storage->uploadPart($storage->startUpload('p.zip', 8), 'abcd');

        $this->assertSame(4, $session->sent());
        $this->assertSame('GET', $this->http->sent()[3]->method());
        $this->assertSame(self::UPLOAD_URL, $this->http->sent()[3]->url());
    }

    public function testAbortDeletesTheSession(): void
    {
        $this->json(['value' => []]);
        $this->json(['uploadUrl' => self::UPLOAD_URL]);
        $this->http->queue(new HttpResponse(204, [], ''));

        $storage = $this->storage();
        $storage->abortUpload($storage->startUpload('p.zip', 8));

        $this->assertSame('DELETE', $this->http->sent()[2]->method());
        $this->assertSame(self::UPLOAD_URL, $this->http->sent()[2]->url());
    }

    public function testRootChoicesIsTheDriveRoot(): void
    {
        $this->assertSame([['id' => 'root', 'name' => 'OneDrive']], $this->storage()->roots(null));
    }

    private function storage(string $rootId = 'root'): OneDriveStorage
    {
        $api = new CloudApi($this->http, new FakeTokenSource(), 'Bearer', static function (int $seconds): void {
        });

        return new OneDriveStorage($api, $rootId, new SecretBox('salt'), function (int $seconds): void {
            ++$this->sleeps;
        });
    }

    private function json(array $body, int $status = 200): void
    {
        $this->http->queue(new HttpResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }

    private static function header(HttpRequest $request, string $name): ?string
    {
        return array_change_key_case($request->headers())[strtolower($name)] ?? null;
    }

    private static function folder(string $id, string $name): array
    {
        return ['id' => $id, 'name' => $name, 'folder' => ['childCount' => 0], 'lastModifiedDateTime' => '2026-12-01T10:00:00Z', 'createdDateTime' => '2026-11-01T10:00:00Z'];
    }

    private static function file(string $id, string $name, int $size): array
    {
        return ['id' => $id, 'name' => $name, 'size' => $size, 'file' => ['mimeType' => 'text/plain'], 'lastModifiedDateTime' => '2026-12-01T10:00:00Z', 'createdDateTime' => '2026-11-01T10:00:00Z'];
    }
}
