<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud\Zoho;

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\Zoho\ZohoStorage;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Tests\Drive\Cloud\FakeTokenSource;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../FakeHttpTransport.php';
require_once __DIR__ . '/../FakeTokenSource.php';

/**
 * Zoho WorkDrive storage calls against answers in the shape the WorkDrive API v1 documents.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZohoStorageTest extends TestCase
{
    private const API = 'https://www.zohoapis.eu/workdrive/api/v1';

    private const MAX = 20971520;

    private const TOO_BIG = 'Zoho WorkDrive drives take files of at most 20 MB.';

    private FakeHttpTransport $http;

    private string $tmp;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
        $this->tmp  = (string) tempnam(sys_get_temp_dir(), 'bfm-zoho-');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
    }

    public function testListPagesBy50WithZohoHeaders(): void
    {
        $this->json(['data' => array_map(static fn (int $i): array => self::file('F-' . $i, 'f' . $i . '.txt', $i), range(0, 49))]);
        $this->json(['data' => [self::folder('F-docs', 'docs')]]);

        $items = $this->storage()->list('');

        $sent = $this->http->sent();
        $this->assertCount(51, $items);
        $this->assertSame(self::API . '/files/R-start/files?page%5Blimit%5D=50&page%5Boffset%5D=0', $sent[0]->url());
        $this->assertSame(self::API . '/files/R-start/files?page%5Blimit%5D=50&page%5Boffset%5D=50', $sent[1]->url());
        $this->assertSame('Zoho-oauthtoken AT-1', self::header($sent[0], 'Authorization'));
        $this->assertSame('application/vnd.api+json', self::header($sent[0], 'Accept'));
        $this->assertTrue($items[50]->isFolder());
        $this->assertSame(7, $items[7]->size());
        $this->assertSame(1764583200, $items[7]->modified());
    }

    public function testNativeZohoDocumentsAreLocked(): void
    {
        $this->json(['data' => [self::file('F-a', 'a.zip', 5), ['id' => 'F-w', 'type' => 'files', 'attributes' => ['name' => 'Plan', 'type' => 'writer', 'is_folder' => false]]]]);

        $byPath = $this->byPath($this->storage()->list(''));

        $this->assertFalse($byPath['a.zip']->locked());
        $this->assertTrue($byPath['Plan']->locked());
    }

    public function testRangeDownloadUsesTheDownloadHost(): void
    {
        $this->json(['data' => [self::file('F-a', 'a.txt', 10)]]);
        $this->http->queue(new HttpResponse(206, ['Content-Range' => 'bytes 2-5/10'], 'cdef'));

        $this->storage()->downloadRange('a.txt', 2, 4, $this->tmp);

        $request = $this->http->sent()[1];
        $this->assertSame('https://download.zoho.eu/v1/workdrive/download/F-a', $request->url());
        $this->assertSame('bytes=2-5', self::header($request, 'Range'));
        $this->assertSame('Zoho-oauthtoken AT-1', self::header($request, 'Authorization'));
        $this->assertSame('cdef', file_get_contents($this->tmp));
    }

    public function testMakeFolderPostsAJsonApiBody(): void
    {
        $this->json(['data' => []]);
        $this->json(['data' => self::folder('F-new', 'docs')]);

        $item = $this->storage()->makeFolder('docs');

        $request = $this->http->sent()[1];
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::API . '/files', $request->url());
        $this->assertSame(['data' => ['attributes' => ['name' => 'docs', 'parent_id' => 'R-start'], 'type' => 'files']], json_decode($request->body(), true));
        $this->assertTrue($item->isFolder());
    }

    public function testTrashSetsStatus51(): void
    {
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);

        $this->storage()->trash('a.txt');

        $request = $this->http->sent()[1];
        $this->assertSame('PATCH', $request->method());
        $this->assertSame(self::API . '/files/F-a', $request->url());
        $this->assertSame(['data' => ['attributes' => ['status' => '51'], 'type' => 'files']], json_decode($request->body(), true));
    }

    public function testDeleteForGoodTrashesFirst(): void
    {
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);

        $this->storage()->delete('a.txt');

        $sent = $this->http->sent();
        $this->assertSame('51', json_decode($sent[1]->body(), true)['data']['attributes']['status']);
        $this->assertSame('61', json_decode($sent[2]->body(), true)['data']['attributes']['status']);
    }

    public function testMoveAndRenameAreTwoUpdates(): void
    {
        $this->json(['data' => [self::file('F-a', 'a.txt', 5), self::folder('F-docs', 'docs')]]);
        $this->json(['data' => []]);
        $this->json(['data' => self::file('F-a', 'a.txt', 5, 'R-start')]);
        $this->json(['data' => [self::file('F-a', 'b.txt', 5)]]);
        $this->json(['data' => [self::file('F-a', 'b.txt', 5)]]);

        $item = $this->storage()->move('a.txt', 'docs/b.txt');

        $sent = $this->http->sent();
        $this->assertSame(self::API . '/files/F-a', $sent[2]->url());
        $this->assertSame(['name' => 'b.txt'], json_decode($sent[3]->body(), true)['data']['attributes']);
        $this->assertSame(['parent_id' => 'F-docs'], json_decode($sent[4]->body(), true)['data']['attributes']);
        $this->assertSame('docs/b.txt', $item->path());
    }

    public function testRenameInTheSameFolderIsOneUpdate(): void
    {
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(['data' => self::file('F-a', 'a.txt', 5, 'R-start')]);
        $this->json(['data' => [self::file('F-a', 'b.txt', 5)]]);

        $this->storage()->move('a.txt', 'b.txt');

        $this->assertCount(3, $this->http->sent());
        $this->assertSame(['name' => 'b.txt'], json_decode($this->http->sent()[2]->body(), true)['data']['attributes']);
    }

    public function testCopyThenRenamesTheCopy(): void
    {
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);
        $this->json(['data' => [self::file('F-c', 'a (1).txt', 5)], 'meta' => ['action_id' => 'X']]);
        $this->json(['data' => [self::file('F-c', 'b.txt', 5)]]);

        $item = $this->storage()->copy('a.txt', 'b.txt');

        $sent = $this->http->sent();
        $this->assertSame(self::API . '/files/R-start/copy', $sent[1]->url());
        $this->assertSame(['data' => ['attributes' => ['resource_id' => 'F-a'], 'type' => 'files']], json_decode($sent[1]->body(), true));
        $this->assertSame(self::API . '/files/F-c', $sent[2]->url());
        $this->assertSame(['name' => 'b.txt'], json_decode($sent[2]->body(), true)['data']['attributes']);
        $this->assertSame('b.txt', $item->path());
    }

    public function testSmallUploadIsOneMultipartRequestOverAnOldFile(): void
    {
        file_put_contents($this->tmp, 'tiny');
        $this->json(['data' => []]);
        $this->json(['data' => [['attributes' => ['resource_id' => 'F-n', 'parent_id' => 'R-start'], 'type' => 'files']]]);

        $item = $this->storage()->write('n e.txt', $this->tmp);

        $request = $this->http->sent()[1];
        $body    = $request->body();
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::API . '/upload', $request->url());
        $this->assertStringStartsWith('multipart/form-data; boundary=', (string) self::header($request, 'Content-Type'));
        $this->assertStringContainsString("name=\"parent_id\"\r\n\r\nR-start\r\n", $body);
        $this->assertStringContainsString("name=\"filename\"\r\n\r\nn%20e.txt\r\n", $body);
        $this->assertStringContainsString("name=\"override-name-exist\"\r\n\r\ntrue\r\n", $body);
        $this->assertStringContainsString("name=\"content\"; filename=\"n%20e.txt\"\r\nContent-Type: application/octet-stream\r\n\r\ntiny\r\n", $body);
        $this->assertSame(4, $item->size());
        $this->assertSame('n e.txt', $item->path());
    }

    public function testFileOver20MbIsRefused(): void
    {
        $handle = fopen($this->tmp, 'wb');
        ftruncate($handle, self::MAX + 1);
        fclose($handle);
        $this->json(['data' => []]);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage(self::TOO_BIG);

        $this->storage()->write('big.zip', $this->tmp);
    }

    public function testUploadSessionOver20MbIsRefused(): void
    {
        $this->json(['data' => []]);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage(self::TOO_BIG);

        $this->storage()->startUpload('big.zip', self::MAX + 1);
    }

    public function testBackupPartIsOneUploadThroughASealedSession(): void
    {
        $this->json(['data' => []]);
        $this->json(['data' => [['attributes' => ['resource_id' => 'F-p'], 'type' => 'files']]]);
        $this->json(['data' => [self::file('F-p', 'p.zip', 4)]]);

        $storage = $this->storage(new SecretBox('salt'));
        $session = $storage->startUpload('p.zip', 4);
        $session = $storage->uploadPart($session, 'abcd');
        $item    = $storage->finishUpload($session);

        $this->assertStringNotContainsString('R-start', $session->uploadId());
        $this->assertSame(self::API . '/upload', $this->http->sent()[1]->url());
        $this->assertStringContainsString("\r\n\r\nabcd\r\n", $this->http->sent()[1]->body());
        $this->assertSame(4, $item->size());
    }

    public function testRootChoicesAreMyFoldersAndTeamFolders(): void
    {
        $this->queueMyFolders();
        $this->json(['data' => [['id' => 'TF-1', 'type' => 'teamfolders', 'attributes' => ['name' => 'Sales']]]]);

        $roots = $this->storage()->roots(null);

        $urls = array_map(static fn (HttpRequest $request): string => $request->url(), $this->http->sent());
        $this->assertSame([['id' => 'P-1', 'name' => 'My Folders'], ['id' => 'TF-1', 'name' => 'Sales']], $roots);
        $this->assertSame([self::API . '/users/me', self::API . '/teams/T1/currentuser', self::API . '/users/T1-M9/privatespace', self::API . '/teams/T1/teamfolders'], $urls);
    }

    public function testWithoutAStartFolderListsMyFolders(): void
    {
        $this->queueMyFolders();
        $this->json(['data' => [self::file('F-a', 'a.txt', 5)]]);

        $this->storage(null, null)->list('');

        $this->assertSame(self::API . '/files/P-1/files?page%5Blimit%5D=50&page%5Boffset%5D=0', $this->http->sent()[3]->url());
    }

    public function testUnknownApiHostIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ZohoStorage(new CloudApi($this->http, new FakeTokenSource()), 'evil.example');
    }

    private function storage(?SecretBox $box = null, ?string $rootId = 'R-start'): ZohoStorage
    {
        return new ZohoStorage(new CloudApi($this->http, new FakeTokenSource(), 'Zoho-oauthtoken'), 'www.zohoapis.eu', $rootId, $box);
    }

    private function queueMyFolders(): void
    {
        $this->json(['data' => ['id' => '747', 'type' => 'users', 'attributes' => ['preferred_team_id' => 'T1']]]);
        $this->json(['data' => [['id' => 'T1-M9', 'type' => 'users']]]);
        $this->json(['data' => [['id' => 'P-1', 'type' => 'privatespace']]]);
    }

    private function json(array $body): void
    {
        $this->http->queue(new HttpResponse(200, ['Content-Type' => 'application/vnd.api+json'], (string) json_encode($body)));
    }

    /**
     * @param StorageItem[] $items
     */
    private function byPath(array $items): array
    {
        return array_combine(array_map(static fn (StorageItem $item): string => $item->path(), $items), $items);
    }

    private static function header(HttpRequest $request, string $name): ?string
    {
        return array_change_key_case($request->headers())[strtolower($name)] ?? null;
    }

    private static function folder(string $id, string $name): array
    {
        return ['id' => $id, 'type' => 'files', 'attributes' => ['name' => $name, 'type' => 'folder', 'is_folder' => true, 'storage_info' => ['size_in_bytes' => 0], 'modified_time_in_millisecond' => 1764583200000, 'created_time_in_millisecond' => 1761991200000]];
    }

    private static function file(string $id, string $name, int $size, string $parentId = 'R-start'): array
    {
        return ['id' => $id, 'type' => 'files', 'attributes' => ['name' => $name, 'type' => 'zip', 'is_folder' => false, 'parent_id' => $parentId, 'storage_info' => ['size_in_bytes' => $size], 'modified_time_in_millisecond' => 1764583200000, 'created_time_in_millisecond' => 1761991200000]];
    }
}
