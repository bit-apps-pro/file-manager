<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud\Google;

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\Google\GoogleStorage;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Tests\Drive\Cloud\FakeTokenSource;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../FakeHttpTransport.php';
require_once __DIR__ . '/../FakeTokenSource.php';

/**
 * Google Drive storage calls against answers in the shape the Drive API v3 documents.
 *
 * @internal
 *
 * @coversNothing
 */
final class GoogleStorageTest extends TestCase
{
    private const API = 'https://www.googleapis.com/drive/v3/files';

    private const SESSION = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=U1';

    private const CHUNK = 10485760;

    private FakeHttpTransport $http;

    private string $tmp;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
        $this->tmp  = (string) tempnam(sys_get_temp_dir(), 'bfm-google-');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
    }

    public function testListPagesAndLocksNativeFiles(): void
    {
        $this->json(['nextPageToken' => 'P2', 'files' => [self::folder('F-docs', 'docs'), self::file('F-a', 'a.txt', 5), self::native('F-doc', 'Plan')]]);
        $this->json(['files' => [self::file('F-b', 'b.bin', 7)]]);

        $items = $this->storage()->list('');

        $byPath = array_combine(array_map(static fn (StorageItem $i): string => $i->path(), $items), $items);
        $this->assertSame(['docs', 'a.txt', 'Plan', 'b.bin'], array_keys($byPath));
        $this->assertTrue($byPath['docs']->isFolder());
        $this->assertSame(5, $byPath['a.txt']->size());
        $this->assertTrue($byPath['Plan']->locked());
        $this->assertFalse($byPath['a.txt']->locked());

        $first = $this->query(0);
        $this->assertSame("'root' in parents and trashed=false", $first['q']);
        $this->assertSame('1000', $first['pageSize']);
        $this->assertSame('true', $first['supportsAllDrives']);
        $this->assertSame('true', $first['includeItemsFromAllDrives']);
        $this->assertStringContainsString('nextPageToken', $first['fields']);
        $this->assertArrayNotHasKey('corpora', $first);
        $this->assertSame('P2', $this->query(1)['pageToken']);
        $this->assertSame('Bearer AT-1', self::header($this->http->sent()[0], 'Authorization'));
    }

    public function testSharedDriveStartFolderListsWithCorpora(): void
    {
        $this->json(['files' => []]);

        $this->storage('F-start', 'D-1')->test();

        $query = $this->query(0);
        $this->assertSame("'F-start' in parents and trashed=false", $query['q']);
        $this->assertSame('drive', $query['corpora']);
        $this->assertSame('D-1', $query['driveId']);
    }

    public function testRangeDownloadSendsRangeToMedia(): void
    {
        $this->json(['files' => [self::file('F-a', 'a.txt', 5)]]);
        $this->http->queue(new HttpResponse(206, ['Content-Range' => 'bytes 2-4/5'], 'llo'));

        $this->storage()->downloadRange('a.txt', 2, 3, $this->tmp);

        $request = $this->http->sent()[1];
        $this->assertSame('llo', file_get_contents($this->tmp));
        $this->assertSame(self::API . '/F-a?alt=media&supportsAllDrives=true', $request->url());
        $this->assertSame('bytes=2-4', self::header($request, 'Range'));
        $this->assertSame($this->tmp, $request->saveTo());
    }

    public function testMakeFolder(): void
    {
        $this->json(['files' => []]);
        $this->json(self::folder('F-new', 'new'));

        $item = $this->storage()->makeFolder('new');

        $request = $this->http->sent()[1];
        $this->assertTrue($item->isFolder());
        $this->assertSame('POST', $request->method());
        $this->assertStringStartsWith(self::API . '?', $request->url());
        $this->assertSame(['name' => 'new', 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => ['root']], json_decode($request->body(), true));
    }

    public function testTrashUpdatesTrashed(): void
    {
        $this->json(['files' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(self::file('F-a', 'a.txt', 5));

        $this->storage()->trash('a.txt');

        $request = $this->http->sent()[1];
        $this->assertSame('PATCH', $request->method());
        $this->assertSame(self::API . '/F-a?supportsAllDrives=true', $request->url());
        $this->assertSame(['trashed' => true], json_decode($request->body(), true));
    }

    public function testDeleteIsForGood(): void
    {
        $this->json(['files' => [self::folder('F-d', 'old')]]);
        $this->http->queue(new HttpResponse(204, [], ''));

        $this->storage()->deleteFolder('old');

        $this->assertSame('DELETE', $this->http->sent()[1]->method());
        $this->assertSame(self::API . '/F-d?supportsAllDrives=true', $this->http->sent()[1]->url());
    }

    public function testMoveAndRename(): void
    {
        $this->json(['files' => [self::file('F-a', 'a.txt', 5), self::folder('F-docs', 'docs')]]);
        $this->json(['files' => []]);
        $this->json(['parents' => ['root']]);
        $this->json(self::file('F-a', 'c.txt', 5));

        $item = $this->storage()->move('a.txt', 'docs/c.txt');

        $request = $this->http->sent()[3];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $this->assertSame('docs/c.txt', $item->path());
        $this->assertSame('PATCH', $request->method());
        $this->assertSame('F-docs', $query['addParents']);
        $this->assertSame('root', $query['removeParents']);
        $this->assertSame(['name' => 'c.txt'], json_decode($request->body(), true));
    }

    public function testCopyFile(): void
    {
        $this->json(['files' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(self::file('F-copy', 'b.txt', 5));

        $this->storage()->copy('a.txt', 'b.txt');

        $sent    = $this->http->sent();
        $request = end($sent);
        $this->assertSame('POST', $request->method());
        $this->assertStringStartsWith(self::API . '/F-a/copy?', $request->url());
        $this->assertSame(['name' => 'b.txt', 'parents' => ['root']], json_decode($request->body(), true));
    }

    public function testCopyFolderCopiesItsFiles(): void
    {
        $this->json(['files' => [self::folder('F-d', 'd')]]);
        $this->json(self::folder('F-d2', 'd2'));
        $this->json(['files' => [self::file('F-x', 'x.txt', 1)]]);
        $this->json(self::file('F-x2', 'x.txt', 1));

        $item = $this->storage()->copy('d', 'd2');

        $sent = $this->http->sent();
        $this->assertTrue($item->isFolder());
        $this->assertSame(['name' => 'd2', 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => ['root']], json_decode($sent[1]->body(), true));
        $this->assertStringStartsWith(self::API . '/F-x/copy?', $sent[3]->url());
        $this->assertSame(['name' => 'x.txt', 'parents' => ['F-d2']], json_decode($sent[3]->body(), true));
    }

    public function testSmallNewFileUsesMultipartUpload(): void
    {
        file_put_contents($this->tmp, 'tiny');
        $this->json(['files' => []]);
        $this->json(self::file('F-n', 'n.txt', 4));

        $this->storage()->write('n.txt', $this->tmp);

        $request = $this->http->sent()[1];
        $this->assertSame('POST', $request->method());
        $this->assertStringStartsWith('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart', $request->url());
        $this->assertStringStartsWith('multipart/related; boundary=', (string) self::header($request, 'Content-Type'));
        $this->assertStringContainsString('{"name":"n.txt","parents":["root"]}', $request->body());
        $this->assertStringContainsString("\r\n\r\ntiny\r\n", $request->body());
    }

    public function testSmallFileOverAnOldOneReplacesItsContent(): void
    {
        file_put_contents($this->tmp, 'tiny');
        $this->json(['files' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(self::file('F-a', 'a.txt', 4));

        $this->storage()->write('a.txt', $this->tmp);

        $request = $this->http->sent()[1];
        $this->assertSame('PATCH', $request->method());
        $this->assertStringStartsWith('https://www.googleapis.com/upload/drive/v3/files/F-a?uploadType=media', $request->url());
        $this->assertSame('tiny', $request->body());
    }

    public function testResumableUploadAcrossTwoParts(): void
    {
        $total = self::CHUNK + 5;
        $this->json(['files' => []]);
        $this->http->queue(new HttpResponse(200, ['Location' => self::SESSION], ''));
        $this->http->queue(new HttpResponse(308, ['Range' => 'bytes=0-' . (self::CHUNK - 1)], ''));
        $this->http->queue(new HttpResponse(200, [], (string) json_encode(self::file('F-big', 'big.zip', $total))));
        $this->json(['files' => [self::file('F-big', 'big.zip', $total)]]);

        $storage = $this->storage();
        $session = $storage->startUpload('big.zip', $total);
        $session = $storage->uploadPart($session, str_repeat('a', self::CHUNK));
        $session = $storage->uploadPart($session, 'bbbbb');
        $item    = $storage->finishUpload($session);

        $sent = $this->http->sent();
        $this->assertSame($total, $item->size());
        $this->assertSame(self::CHUNK, $session->partSize());
        $this->assertStringStartsWith('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable', $sent[1]->url());
        $this->assertSame((string) $total, self::header($sent[1], 'X-Upload-Content-Length'));
        $this->assertSame(['name' => 'big.zip', 'parents' => ['root']], json_decode($sent[1]->body(), true));
        $this->assertSame(self::SESSION, $sent[2]->url());
        $this->assertSame('bytes 0-' . (self::CHUNK - 1) . '/' . $total, self::header($sent[2], 'Content-Range'));
        $this->assertNull(self::header($sent[2], 'Authorization'));
        $this->assertSame('bytes ' . self::CHUNK . '-' . ($total - 1) . '/' . $total, self::header($sent[3], 'Content-Range'));
    }

    public function testLostAnswerIsRecoveredByAskingTheOffset(): void
    {
        $this->json(['files' => []]);
        $this->http->queue(new HttpResponse(200, ['Location' => self::SESSION], ''));
        $this->http->queue(new HttpResponse(400, [], '{"error":{"code":400,"message":"offset mismatch"}}'));
        $this->http->queue(new HttpResponse(308, ['Range' => 'bytes=0-3'], ''));

        $storage = $this->storage();
        $session = $storage->uploadPart($storage->startUpload('p.zip', 8), 'abcd');

        $query = $this->http->sent()[3];
        $this->assertSame(4, $session->sent());
        $this->assertSame('PUT', $query->method());
        $this->assertSame('bytes */8', self::header($query, 'Content-Range'));
        $this->assertSame('', $query->body());
    }

    public function testLostChunkThatWasNotReceivedFails(): void
    {
        $this->json(['files' => []]);
        $this->http->queue(new HttpResponse(200, ['Location' => self::SESSION], ''));
        $this->http->queue(new HttpResponse(400, [], '{}'));
        $this->http->queue(new HttpResponse(308, [], ''));

        $storage = $this->storage();
        $session = $storage->startUpload('p.zip', 8);

        $this->expectException(StorageException::class);

        $storage->uploadPart($session, 'abcd');
    }

    public function testAbortCancelsTheSession(): void
    {
        $this->json(['files' => []]);
        $this->http->queue(new HttpResponse(200, ['Location' => self::SESSION], ''));
        $this->http->queue(new HttpResponse(499, [], ''));

        $storage = $this->storage();
        $storage->abortUpload($storage->startUpload('p.zip', 8));

        $this->assertSame('DELETE', $this->http->sent()[2]->method());
        $this->assertSame(self::SESSION, $this->http->sent()[2]->url());
    }

    public function testRootChoicesListSharedDrives(): void
    {
        $this->json(['nextPageToken' => 'N', 'drives' => [['id' => 'D-1', 'name' => 'Team']]]);
        $this->json(['drives' => [['id' => 'D-2', 'name' => 'Sales']]]);

        $roots = $this->storage()->roots(null);

        $this->assertSame([
            ['id' => 'root', 'name' => 'My Drive'],
            ['id' => 'D-1', 'name' => 'Team', 'driveId' => 'D-1'],
            ['id' => 'D-2', 'name' => 'Sales', 'driveId' => 'D-2'],
        ], $roots);
        $this->assertStringStartsWith('https://www.googleapis.com/drive/v3/drives?', $this->http->sent()[0]->url());
        $this->assertSame('N', $this->query(1)['pageToken']);
    }

    public function testFullDriveHasAPlainMessage(): void
    {
        file_put_contents($this->tmp, 'tiny');
        $this->json(['files' => []]);
        $this->http->queue(new HttpResponse(403, [], '{"error":{"code":403,"errors":[{"reason":"storageQuotaExceeded","message":"quota AT-1"}]}}'));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The Google Drive is full.');

        $this->storage()->write('n.txt', $this->tmp);
    }

    public function testRateLimitIsBusy(): void
    {
        $this->http->queue(new HttpResponse(403, [], '{"error":{"code":403,"errors":[{"reason":"userRateLimitExceeded"}]}}'));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Google Drive is busy. Try again in a moment.');

        $this->storage()->test();
    }

    private function storage(string $rootId = 'root', ?string $driveId = null): GoogleStorage
    {
        return new GoogleStorage(new CloudApi($this->http, new FakeTokenSource(), 'Bearer', static function (int $seconds): void {
        }), $rootId, $driveId);
    }

    private function json(array $body): void
    {
        $this->http->queue(new HttpResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }

    private function query(int $request): array
    {
        parse_str((string) parse_url($this->http->sent()[$request]->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    private static function header(HttpRequest $request, string $name): ?string
    {
        return array_change_key_case($request->headers())[strtolower($name)] ?? null;
    }

    private static function folder(string $id, string $name): array
    {
        return ['id' => $id, 'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'modifiedTime' => '2026-12-01T10:00:00.000Z', 'createdTime' => '2026-11-01T10:00:00.000Z'];
    }

    private static function file(string $id, string $name, int $size): array
    {
        return ['id' => $id, 'name' => $name, 'mimeType' => 'application/octet-stream', 'size' => (string) $size, 'modifiedTime' => '2026-12-01T10:00:00.000Z', 'createdTime' => '2026-11-01T10:00:00.000Z'];
    }

    private static function native(string $id, string $name): array
    {
        return ['id' => $id, 'name' => $name, 'mimeType' => 'application/vnd.google-apps.document', 'modifiedTime' => '2026-12-01T10:00:00.000Z'];
    }
}
