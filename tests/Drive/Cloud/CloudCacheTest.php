<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud;

use BitApps\FM\Drive\Cloud\CloudItem;
use BitApps\FM\Drive\Cloud\CloudCache;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\OAuth\OAuthTokens;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\Service\ZohoService;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Drive\OAuth\OAuthTestCase;

require_once __DIR__ . '/FakeCloudStorage.php';
require_once \dirname(__DIR__) . '/OAuth/OAuthTestCase.php';

/**
 * Folder listings kept between requests, so a drive does not ask its service again on every click.
 *
 * @internal
 *
 * @coversNothing
 */
final class CloudCacheTest extends OAuthTestCase
{
    private FakeCloudStorage $cloud;

    private string $docs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cloud = new FakeCloudStorage();
        $this->docs    = $this->cloud->add('root', 'docs', null);
        $this->cloud->add($this->docs, 'b.txt', '0123456789');
    }

    public function testItemsComeBackUnchanged(): void
    {
        $item = new CloudItem('id1', 'Ä file.txt', false, 5, 100, 'text/plain', true, 90);

        (new CloudCache('5'))->keepListing('root', [$item]);

        $this->assertEquals([$item], (new CloudCache('5'))->listing('root'));
        $this->assertNull((new CloudCache('6'))->listing('root'));
        $this->assertNull((new CloudCache('5'))->listing('other'));
    }

    public function testBigFoldersAreNotKept(): void
    {
        $items = array_map(static fn (int $n): CloudItem => new CloudItem('id' . $n, 'f' . $n, false), range(1, 1001));

        (new CloudCache('5'))->keepListing('root', $items);

        $this->assertNull((new CloudCache('5'))->listing('root'));
    }

    public function testTheNextRequestReadsNoFolderAgain(): void
    {
        $this->request()->list('docs');
        $this->cloud->calls = [];

        $items = $this->request()->list('docs');

        $this->assertSame('docs/b.txt', $items[0]->path());
        $this->assertSame([], $this->cloud->calls);
    }

    public function testAChangeIsSeenByTheNextRequest(): void
    {
        $this->request()->list('docs');

        $this->request()->makeFolder('docs/new');

        $this->assertNotNull($this->request()->stat('docs/new'));
    }

    public function testAnUploadReplacesAFileAddedElsewhereMeanwhile(): void
    {
        $this->request()->list('docs');
        $this->cloud->add($this->docs, 'late.txt', 'old');
        $file = (string) tempnam(sys_get_temp_dir(), 'bfm-cloud-');
        file_put_contents($file, 'new');

        $this->request()->write('docs/late.txt', $file);
        unlink($file);

        $this->assertSame(1, $this->cloud->countOf($this->docs, 'late.txt'));
        $this->assertSame('new', $this->cloud->contentOf($this->docs, 'late.txt'));
    }

    public function testAFolderAddedElsewhereIsNotMadeTwice(): void
    {
        $this->request()->list('docs');
        $this->cloud->add($this->docs, 'late', null);

        $this->request()->makeFolder('docs/late');

        $this->assertSame(1, $this->cloud->countOf($this->docs, 'late'));
    }

    public function testAMoveSeesANameTakenElsewhereMeanwhile(): void
    {
        $this->request()->list('docs');
        $this->cloud->add($this->docs, 'taken.txt', 'x');

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('An item with this name already exists.');

        $this->request()->move('docs/b.txt', 'docs/taken.txt');
    }

    public function testTrashNeverHitsAFileRenamedElsewhere(): void
    {
        $this->request()->list('docs');
        $this->cloud->renameElsewhere($this->docs, 'b.txt', 'keep.txt');

        try {
            $this->request()->trash('docs/b.txt');
            $this->fail('A file that is gone cannot be trashed.');
        } catch (StorageException $e) {
            $this->assertSame(404, $e->status());
        }

        $this->assertSame(1, $this->cloud->countOf($this->docs, 'keep.txt'));
    }

    public function testAnIdIsFoundOnceUntilARefresh(): void
    {
        $found = 0;
        $find  = static function () use (&$found): string {
            return 'folder' . ++$found;
        };

        $this->assertSame('folder1', (new CloudCache('5'))->id('my-folders', $find));
        $this->assertSame('folder1', (new CloudCache('5'))->id('my-folders', $find));

        (new CloudCache('5'))->clear();

        $this->assertSame('folder2', (new CloudCache('5'))->id('my-folders', $find));
    }

    public function testReloadReadsTheServiceAgain(): void
    {
        $this->request()->list('docs');
        $this->cloud->add($this->docs, 'late.txt', 'x');
        $request = $this->request();

        $request->refresh();

        $this->assertNotNull($request->stat('docs/late.txt'));
    }

    public function testTheConnectionTestAlwaysAsksTheService(): void
    {
        $this->request()->list('');
        $this->cloud->calls = [];

        $this->request()->test();

        $this->assertSame(['list:root'], $this->cloud->calls);
    }

    public function testTheConnectionTestForgetsWhatAnotherAccountShowed(): void
    {
        $this->request()->list('docs');
        $find = static fn (): string => 'new-account';
        (new CloudCache('5'))->id('my-folders', static fn (): string => 'old-account');

        $this->request()->test();

        $this->assertNull((new CloudCache('5'))->listing($this->docs));
        $this->assertSame('new-account', (new CloudCache('5'))->id('my-folders', $find));
    }

    public function testASavedDriveKeepsItsListingsForTheNextRequest(): void
    {
        $http    = $this->http;
        $factory = new StorageFactory($this->box, static fn (bool $insecure) => $http, new ServiceRegistry([new ZohoService()]), $this->store, $this->clock());
        $drive   = $this->records->save(new DriveRecord(
            null,
            'Zoho',
            ZohoService::KEY,
            DriveStatus::CONNECTED,
            ['clientId' => 'CID', 'dataCenter' => 'US', 'apiHost' => 'www.zohoapis.com', 'accountsHost' => 'accounts.zoho.com', 'startFolder' => ['id' => 'top', 'name' => 'Top']],
            $this->box->seal(['clientSecret' => 'CS']),
            self::ACCESS,
            9
        ));
        $this->store->saveTokens((int) $drive->id(), new OAuthTokens('AT', self::NOW + 3600, 'RT'));
        $this->answer(200, ['data' => [['id' => 'f1', 'attributes' => ['name' => 'a.txt', 'is_folder' => false]]]]);

        $factory->forDrive($this->records->find((int) $drive->id()))->list('');
        $items = $factory->forDrive($this->records->find((int) $drive->id()))->list('');

        $this->assertSame('a.txt', $items[0]->path());
        $this->assertCount(1, $this->http->sent());
    }

    public function testAnUploadFinishedInALaterRequestListsOnlyItsFolder(): void
    {
        $session = $this->request()->startUpload('docs/big.bin', 6);
        $session = $this->request()->uploadPart($session, 'abcd');
        $session = $this->request()->uploadPart($session, 'ef');
        $this->cloud->calls = [];

        $item = $this->request()->finishUpload($session);

        $this->assertSame(6, $item->size());
        $this->assertSame(['list:' . $this->docs], $this->cloud->calls);
    }

    /**
     * Returns the drive's storage as a new request sees it: the same service, no listing in memory.
     */
    private function request(): FakeCloudStorage
    {
        $this->cloud->useCache(new CloudCache('5'));

        return $this->cloud;
    }
}
