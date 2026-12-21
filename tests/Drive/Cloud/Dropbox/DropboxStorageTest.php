<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud\Dropbox;

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\Dropbox\DropboxApi;
use BitApps\FM\Drive\Cloud\Dropbox\DropboxStorage;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Drive\Storage\UploadSession;
use BitApps\FM\Tests\Drive\Cloud\FakeTokenSource;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../FakeHttpTransport.php';
require_once __DIR__ . '/../FakeTokenSource.php';

/**
 * Dropbox storage calls against answers in the shape Dropbox documents.
 *
 * @internal
 *
 * @coversNothing
 */
final class DropboxStorageTest extends TestCase
{
    private const API = 'https://api.dropboxapi.com/2/';

    private const CONTENT = 'https://content.dropboxapi.com/2/';

    private const CHUNK = 8388608;

    private const CLASH = 'An item with this name already exists. Dropbox does not tell upper and lower case apart.';

    private FakeHttpTransport $http;

    private string $tmp;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
        $this->tmp  = (string) tempnam(sys_get_temp_dir(), 'bfm-dropbox-');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
    }

    public function testListReadsEveryPageAndLocksUndownloadableFiles(): void
    {
        $this->listing([self::folder('id:docs', 'docs'), self::file('id:a', 'a.txt', 5)], 'C1');
        $this->listing([['is_downloadable' => false] + self::file('id:g', 'Plan.gdoc', 0)]);

        $items = $this->storage()->list('');

        $byPath = array_combine(array_map(static fn (StorageItem $i): string => $i->path(), $items), $items);
        $this->assertSame(['docs', 'a.txt', 'Plan.gdoc'], array_keys($byPath));
        $this->assertTrue($byPath['docs']->isFolder());
        $this->assertSame(5, $byPath['a.txt']->size());
        $this->assertSame(strtotime('2026-12-01T10:00:00Z'), $byPath['a.txt']->modified());
        $this->assertFalse($byPath['a.txt']->locked());
        $this->assertTrue($byPath['Plan.gdoc']->locked());
        $this->assertRpc(0, 'files/list_folder', ['path' => '', 'limit' => 1000]);
        $this->assertRpc(1, 'files/list_folder/continue', ['cursor' => 'C1']);
    }

    public function testStartFolderIsListedById(): void
    {
        $this->listing([]);

        $this->storage('id:start')->test();

        $this->assertRpc(0, 'files/list_folder', ['path' => 'id:start', 'limit' => 1000]);
    }

    public function testDownloadRangeUsesGetAndTheIdInTheHeader(): void
    {
        $this->listing([self::file('id:a', 'a.txt', 5)]);
        $this->http->queue(new HttpResponse(206, ['Content-Range' => 'bytes 2-4/5'], 'llo'));

        $this->storage()->downloadRange('a.txt', 2, 3, $this->tmp);

        $sent = $this->http->sent()[1];
        $this->assertSame('GET', $sent->method());
        $this->assertSame(self::CONTENT . 'files/download', $sent->url());
        $this->assertSame(['path' => 'id:a'], self::arg($sent));
        $this->assertSame('bytes=2-4', $sent->headers()['range']);
        $this->assertSame('llo', file_get_contents($this->tmp));
    }

    public function testFailedDownloadIsNotFound(): void
    {
        $this->listing([self::file('id:a', 'a.txt', 5)]);
        $this->http->queue(new HttpResponse(409, [], ''));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The file or folder was not found.');

        $this->storage()->download('a.txt', $this->tmp);
    }

    public function testHeaderArgumentIsAscii(): void
    {
        $name = "日本 é😀\x7f.txt";
        $this->listing([]);
        $this->json(self::file('id:n', $name, 4));
        file_put_contents($this->tmp, 'tiny');

        $this->storage()->write($name, $this->tmp);

        $header = $this->http->sent()[1]->headers()['dropbox-api-arg'];
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $header);
        $this->assertSame('/' . $name, json_decode($header, true)['path']);
    }

    public function testSmallFileIsAdded(): void
    {
        $this->listing([self::folder('id:docs', 'docs')]);
        $this->listing([]);
        $this->json(self::file('id:a', 'a.txt', 4));
        file_put_contents($this->tmp, 'tiny');

        $item = $this->storage()->write('docs/a.txt', $this->tmp);

        $sent = $this->http->sent()[2];
        $this->assertSame('docs/a.txt', $item->path());
        $this->assertSame(self::CONTENT . 'files/upload', $sent->url());
        $this->assertSame(['path' => 'id:docs/a.txt', 'mode' => 'add', 'autorename' => false, 'mute' => true], self::arg($sent));
        $this->assertSame('application/octet-stream', $sent->headers()['content-type']);
        $this->assertSame('tiny', $sent->body());
    }

    public function testExistingFileIsOverwritten(): void
    {
        $this->listing([self::file('id:a', 'a.txt', 9)]);
        $this->json(self::file('id:a', 'a.txt', 4));
        file_put_contents($this->tmp, 'tiny');

        $this->storage()->write('a.txt', $this->tmp);

        $this->assertSame(['path' => '/a.txt', 'mode' => 'overwrite', 'autorename' => false, 'mute' => true], self::arg($this->http->sent()[1]));
    }

    public function testMakeFolder(): void
    {
        $this->listing([]);
        $this->listing([]);
        $this->json(['metadata' => self::folder('id:new', 'new', false)]);

        $this->assertTrue($this->storage()->makeFolder('new')->isFolder());

        $created = array_key_last($this->http->sent());
        $this->assertRpc($created, 'files/create_folder_v2', ['path' => '/new', 'autorename' => false]);
    }

    public function testMoveAndCopyUseTheIdAndTheTargetFolder(): void
    {
        $root = [self::folder('id:docs', 'docs'), self::file('id:a', 'a.txt', 5)];
        $this->listing($root);
        $this->listing([]);
        $this->json(['metadata' => self::file('id:a', 'b.txt', 5)]);
        $this->storage()->move('a.txt', 'docs/b.txt');
        $this->listing($root);
        $this->listing([]);
        $this->json(['metadata' => self::file('id:c', 'c.txt', 5)]);
        $this->storage()->copy('a.txt', 'docs/c.txt');

        $this->assertRpc(2, 'files/move_v2', ['from_path' => 'id:a', 'to_path' => 'id:docs/b.txt', 'autorename' => false]);
        $this->assertRpc(5, 'files/copy_v2', ['from_path' => 'id:a', 'to_path' => 'id:docs/c.txt', 'autorename' => false]);
        $this->assertSame(60, $this->http->sent()[2]->timeout());
    }

    #[DataProvider('deletes')]
    public function testEveryDeleteGoesToDeletedFiles(string $method, array $item): void
    {
        $this->listing([$item]);
        $this->json(['metadata' => $item]);

        $this->storage()->{$method}($item['name']);

        $this->assertRpc(1, 'files/delete_v2', ['path' => $item['id']]);
    }

    public static function deletes(): array
    {
        return [
            'trash'             => ['trash', self::file('id:a', 'a.txt', 1)],
            'file for good'     => ['delete', self::file('id:a', 'a.txt', 1)],
            'folder with files' => ['deleteFolder', self::folder('id:docs', 'docs')],
        ];
    }

    public function testBigUploadGoesInChunksAndFinishesEmpty(): void
    {
        $total = self::CHUNK + 5;
        $this->listing([]);
        $this->json(['session_id' => 'SID-1']);
        $this->http->queue(new HttpResponse(200, [], 'null'));
        $this->http->queue(new HttpResponse(200, [], 'null'));
        $this->json(self::file('id:big', 'big.zip', $total));
        $this->listing([self::file('id:big', 'big.zip', $total)]);

        $storage = $this->storage();
        $session = $storage->startUpload('big.zip', $total);
        $session = $storage->uploadPart($session, str_repeat('a', self::CHUNK));
        $session = $storage->uploadPart($session, 'bbbbb');

        $this->assertSame($total, $storage->finishUpload($session)->size());
        $this->assertStringNotContainsString('SID-1', $session->uploadId());

        [, $start, $first, $last, $finish] = $this->http->sent();
        $this->assertSame(self::CONTENT . 'files/upload_session/start', $start->url());
        $this->assertSame(['close' => false], self::arg($start));
        $this->assertSame('', $start->body());
        $this->assertSame(self::CONTENT . 'files/upload_session/append_v2', $first->url());
        $this->assertSame(['cursor' => ['session_id' => 'SID-1', 'offset' => 0], 'close' => false], self::arg($first));
        $this->assertSame(['cursor' => ['session_id' => 'SID-1', 'offset' => self::CHUNK], 'close' => false], self::arg($last));
        $this->assertSame('bbbbb', $last->body());
        $this->assertSame(self::CONTENT . 'files/upload_session/finish', $finish->url());
        $this->assertSame(['cursor' => ['session_id' => 'SID-1', 'offset' => $total], 'commit' => ['path' => '/big.zip', 'mode' => 'add', 'autorename' => false, 'mute' => true]], self::arg($finish));
        $this->assertSame('', $finish->body());
    }

    public function testLostChunkAnswerIsRecovered(): void
    {
        $session = $this->startedUpload(8);
        $this->error('incorrect_offset/..', ['.tag' => 'incorrect_offset', 'correct_offset' => 4]);

        $this->assertSame(4, $this->storage()->uploadPart($session, 'abcd')->sent());
    }

    public function testWrongOffsetFails(): void
    {
        $session = $this->startedUpload(8);
        $this->error('incorrect_offset/..', ['.tag' => 'incorrect_offset', 'correct_offset' => 2]);

        $this->expectException(StorageException::class);

        $this->storage()->uploadPart($session, 'abcd');
    }

    public function testRepeatedLastChunkFindsTheSavedFile(): void
    {
        $session = $this->startedUpload(4);
        $this->error('closed/..', ['.tag' => 'closed']);
        $this->json(self::file('id:p', 'p.zip', 4));

        $this->assertSame(4, $this->storage()->uploadPart($session, 'abcd')->sent());
        $this->assertRpc(3, 'files/get_metadata', ['path' => '/p.zip']);
    }

    public function testRepeatedFinishFindsTheSavedFile(): void
    {
        $session = $this->startedUpload(4);
        $this->http->queue(new HttpResponse(200, [], 'null'));
        $this->error('lookup_failed/closed/..', ['.tag' => 'lookup_failed', 'lookup_failed' => ['.tag' => 'closed']]);
        $this->json(self::file('id:p', 'p.zip', 4));

        $this->assertSame(4, $this->storage()->uploadPart($session, 'abcd')->sent());
    }

    public function testClosedSessionWithAnotherFileSizeFails(): void
    {
        $session = $this->startedUpload(4);
        $this->error('closed/..', ['.tag' => 'closed']);
        $this->json(self::file('id:p', 'p.zip', 3));

        $this->expectException(StorageException::class);

        $this->storage()->uploadPart($session, 'abcd');
    }

    public function testExpiredSessionIsNotCountedAsSaved(): void
    {
        $session = $this->startedUpload(4);
        $this->error('not_found/..', ['.tag' => 'not_found']);

        try {
            $this->storage()->uploadPart($session, 'abcd');
            $this->fail('An expired session must fail.');
        } catch (StorageException $e) {
            $this->assertCount(3, $this->http->sent());
        }
    }

    public function testAbortSendsNothing(): void
    {
        $this->storage()->abortUpload($this->startedUpload(4));

        $this->assertCount(2, $this->http->sent());
    }

    public function testNameClashInAnotherCaseIsExplained(): void
    {
        $this->listing([self::file('id:p', 'photo.jpg', 5)]);
        $this->error('path/conflict/file/..', ['.tag' => 'path']);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage(self::CLASH);

        $this->storage()->write('Photo.jpg', $this->tmp);
    }

    public function testCaseOnlyRenameIsExplained(): void
    {
        $this->listing([self::file('id:a', 'a.txt', 5)]);
        $this->json(['metadata' => self::file('id:a', 'a.txt', 5)]);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage(self::CLASH);

        $this->storage()->move('a.txt', 'A.txt');
    }

    public function testMissingScopeIsExplained(): void
    {
        $this->error('missing_scope/..', ['.tag' => 'missing_scope'], 401);
        $this->error('missing_scope/..', ['.tag' => 'missing_scope'], 401);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The Dropbox app is missing a permission. Turn on the permissions from the setup steps, then sign in again.');

        $this->storage()->test();
    }

    public function testMissingScopeOfADownloadIsExplained(): void
    {
        $this->listing([self::file('id:a', 'a.txt', 5)]);
        $this->http->queue(new HttpResponse(401, [], ''));
        $this->http->queue(new HttpResponse(401, [], ''));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The Dropbox app is missing a permission. Turn on the permissions from the setup steps, then sign in again.');

        $this->storage()->download('a.txt', $this->tmp);
    }

    #[DataProvider('errors')]
    public function testKnownErrorsAreExplained(string $summary, string $message): void
    {
        $this->listing([self::file('id:a', 'a.txt', 5)]);
        $this->error($summary, ['.tag' => 'x']);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage($message);

        $this->storage()->move('a.txt', 'b.txt');
    }

    public static function errors(): array
    {
        return [
            'full'           => ['to/insufficient_space/...', 'The Dropbox account has no free space left.'],
            'quota'          => ['insufficient_quota/.', 'The Dropbox account has no free space left.'],
            'bad name'       => ['to/disallowed_name/..', 'Dropbox does not allow this name.'],
            'malformed path' => ['to/malformed_path/..', 'Dropbox does not allow this name.'],
            'many files'     => ['too_many_files/', 'Dropbox cannot move or copy this many files at once. Try smaller folders.'],
            'not found'      => ['from_lookup/not_found/', 'The file or folder was not found.'],
            'unknown'        => ['other/..', 'The cloud service answered with an error (HTTP 409).'],
        ];
    }

    public function testPersonalAccountHasOnlyItsDropbox(): void
    {
        $this->json(['root_info' => ['.tag' => 'user', 'root_namespace_id' => '3', 'home_namespace_id' => '3']]);

        $this->assertSame([['id' => 'root', 'name' => 'Dropbox']], $this->storage()->roots(null));
        $this->assertRpc(0, 'users/get_current_account', null);
    }

    public function testTeamSpaceIsOfferedWhenTheRootIsNotTheHome(): void
    {
        $this->json(['root_info' => ['.tag' => 'team', 'root_namespace_id' => '7', 'home_namespace_id' => '3']]);

        $this->assertSame(
            [['id' => 'root', 'name' => 'Dropbox'], ['id' => 'team', 'name' => 'Team space', 'driveId' => '7']],
            $this->storage()->roots(null)
        );
    }

    public function testTeamSpaceSendsThePathRoot(): void
    {
        $this->listing([]);
        $this->json(self::file('id:a', 'a.txt', 0));

        $this->storage('team', '7')->write('a.txt', $this->tmp);

        [$list, $upload] = $this->http->sent();
        $this->assertRpc(0, 'files/list_folder', ['path' => '', 'limit' => 1000]);
        $this->assertSame('{".tag":"root","root":"7"}', $list->headers()['dropbox-api-path-root']);
        $this->assertSame('{".tag":"root","root":"7"}', $upload->headers()['dropbox-api-path-root']);
        $this->assertSame('/a.txt', self::arg($upload)['path']);
    }

    public function testTeamSpaceDownloadSendsThePathRoot(): void
    {
        $this->listing([self::file('id:a', 'a.txt', 5)]);
        $this->http->queue(new HttpResponse(200, [], 'hello'));

        $this->storage('team', '7')->download('a.txt', $this->tmp);

        $this->assertSame('{".tag":"root","root":"7"}', $this->http->sent()[1]->headers()['dropbox-api-path-root']);
    }

    public function testOwnDropboxSendsNoPathRoot(): void
    {
        $this->listing([]);

        $this->storage()->test();

        $this->assertArrayNotHasKey('dropbox-api-path-root', $this->http->sent()[0]->headers());
    }

    public function testStartFolderCanBePickedAgainAfterTheTeamSpaceChanged(): void
    {
        $this->json(['root_info' => ['.tag' => 'team', 'root_namespace_id' => '8', 'home_namespace_id' => '3']]);

        $choices = $this->storage('team', '7')->roots(null);

        $this->assertSame('8', $choices[1]['driveId']);
        $this->assertArrayNotHasKey('dropbox-api-path-root', $this->http->sent()[0]->headers());
    }

    public function testChangedTeamSpaceIsExplained(): void
    {
        $this->error('invalid_root/..', ['.tag' => 'invalid_root'], 422);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The team space of this Dropbox account has changed. Pick the start folder again.');

        $this->storage('team', '7')->test();
    }

    private function storage(string $rootId = 'root', ?string $rootNamespace = null): DropboxStorage
    {
        $api = new CloudApi($this->http, new FakeTokenSource(), 'Bearer', static function (int $seconds): void {
        });

        return new DropboxStorage(new DropboxApi($api, $rootNamespace), $rootId, new SecretBox('salt'));
    }

    private function startedUpload(int $size): UploadSession
    {
        $this->listing([]);
        $this->json(['session_id' => 'SID-1']);

        return $this->storage()->startUpload('p.zip', $size);
    }

    private function listing(array $entries, ?string $nextCursor = null): void
    {
        $this->json(['entries' => $entries, 'cursor' => $nextCursor ?? 'END', 'has_more' => $nextCursor !== null]);
    }

    private function error(string $summary, array $error, int $status = 409): void
    {
        $this->json(['error_summary' => $summary, 'error' => $error], $status);
    }

    private function json(array $body, int $status = 200): void
    {
        $this->http->queue(new HttpResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }

    private function assertRpc(int $index, string $route, ?array $body): void
    {
        $sent = $this->http->sent()[$index];
        $this->assertSame('POST', $sent->method());
        $this->assertSame(self::API . $route, $sent->url());
        $this->assertSame('application/json', $sent->headers()['content-type']);
        $this->assertSame($body, json_decode($sent->body(), true));
    }

    private static function arg(HttpRequest $request): array
    {
        return json_decode($request->headers()['dropbox-api-arg'], true);
    }

    private static function folder(string $id, string $name, bool $tagged = true): array
    {
        return ($tagged ? ['.tag' => 'folder'] : []) + ['id' => $id, 'name' => $name, 'path_lower' => '/' . strtolower($name)];
    }

    private static function file(string $id, string $name, int $size): array
    {
        return ['.tag' => 'file', 'id' => $id, 'name' => $name, 'size' => $size, 'server_modified' => '2026-12-01T10:00:00Z', 'is_downloadable' => true];
    }
}
