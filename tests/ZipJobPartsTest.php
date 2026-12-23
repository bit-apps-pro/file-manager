<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\WpZipJobRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipJobId;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecord;
use BitApps\FM\Providers\FileManager\Zip\ZipProgress;
use BitApps\FM\Providers\FileManager\Zip\ZipSizeEstimate;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Job IDs, stored records, the disk estimate and the user-meta record storage.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipJobPartsTest extends TestCase
{
    private const PREFIX = 'wp_3_';

    private const META_KEY = 'wp_3_bitapps_fm_zip_job';

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testGeneratedIdsAreValidAndUnique(): void
    {
        $first  = ZipJobId::generate();
        $second = ZipJobId::generate();

        $this->assertTrue(ZipJobId::isValid($first));
        $this->assertNotSame($first, $second);
    }

    public function testRecordSurvivesAStorageRoundTrip(): void
    {
        $record = ZipJobRecord::create(ZipJobId::generate(), 5, 'a.zip', 1000, '/r', ['l1_Lw'])
            ->withProgress(new ZipProgress(10, 20, 1, 2, false), 1010);

        $this->assertSame($record->toArray(), ZipJobRecord::fromArray($record->toArray())->toArray());
        $this->assertSame(1000, $record->createdAt());
        $this->assertSame(1010, $record->updatedAt());
    }

    public function testFinishedProgressFinishesTheJob(): void
    {
        $record = ZipJobRecord::create(ZipJobId::generate(), 5, 'a.zip', 1000, '/r', ['l1_Lw'])
            ->withProgress(new ZipProgress(20, 20, 2, 2, true), 1010);

        $this->assertSame(ZipJobRecord::FINISHED, $record->status());
        $this->assertFalse($record->isRunning());
    }

    /**
     * Stored values that must not become a record.
     */
    public static function damagedRecords(): array
    {
        $valid     = ZipJobRecord::create(str_repeat('a', 32), 5, 'a.zip', 1000, '/r', ['l1_Lw'])->toArray();
        $noCreated = $valid;
        $noTotal   = $valid;
        unset($noCreated['createdAt'], $noTotal['progress']['bytesTotal']);

        return [
            'bad id'          => [['id' => '../x'] + $valid],
            'owner as string' => [['ownerId' => '5'] + $valid],
            'guest owner'     => [['ownerId' => 0] + $valid],
            'unknown status'  => [['status' => 'paused'] + $valid],
            'no created time' => [$noCreated],
            'name not string' => [['zipName' => null] + $valid],
            'no progress'     => [['progress' => 'x'] + $valid],
            'progress gap'    => [$noTotal],
            'finished as int' => [['progress' => ['finished' => 0] + $valid['progress']] + $valid],
            'no root path'    => [['rootPath' => null] + $valid],
            'targets as map'  => [['targets' => ['a' => 'l1_Lw']] + $valid],
            'target not text' => [['targets' => [1]] + $valid],
        ];
    }

    #[DataProvider('damagedRecords')]
    public function testDamagedStoredRecordIsIgnored(array $data): void
    {
        $this->assertNull(ZipJobRecord::fromArray($data));
    }

    public function testBelongsToOnlyTheOwner(): void
    {
        $record = ZipJobRecord::create(ZipJobId::generate(), 5, 'a.zip', 1000, '/r', ['l1_Lw']);

        $this->assertTrue($record->belongsTo(5));
        $this->assertFalse($record->belongsTo(6));
        $this->assertFalse($record->belongsTo(0));
    }

    public function testEstimateCountsBytesHeaderRoomAndNamesTwicePlusMargin(): void
    {
        $estimate = new ZipSizeEstimate([
            new ZipSourceEntry('dir/', '/r/dir', 0, 0, true),
            new ZipSourceEntry('dir/file.txt', '/r/dir/file.txt', 9800, 0, false),
        ]);

        $passed = iterator_to_array($estimate, false);

        $this->assertCount(2, $passed);
        $raw = (0 + 100 + 2 * 4) + (9800 + 100 + 2 * 12);
        $this->assertSame($raw + intdiv($raw, 100), $estimate->bytes());
    }

    public function testRecordsUseASiteScopedUserMetaKey(): void
    {
        $record = ZipJobRecord::create(ZipJobId::generate(), 5, 'a.zip', 1000, '/r', ['l1_Lw']);
        WP_Mock::userFunction('update_user_meta', ['times' => 1, 'args' => [5, self::META_KEY, $record->toArray()]]);
        WP_Mock::userFunction('get_user_meta', ['times' => 1, 'args' => [5, self::META_KEY, true], 'return' => $record->toArray()]);
        WP_Mock::userFunction('wp_cache_delete', ['times' => 1, 'args' => [5, 'user_meta']]);
        WP_Mock::userFunction('delete_user_meta', ['times' => 1, 'args' => [5, self::META_KEY]]);
        $records = new WpZipJobRecords(self::PREFIX);

        $records->save($record);
        $loaded = $records->forUser(5);
        $records->delete(5);

        $this->assertSame($record->toArray(), $loaded->toArray());
    }

    public function testMissingOrDamagedMetaIsNoRecord(): void
    {
        WP_Mock::userFunction('get_user_meta', ['args' => [5, self::META_KEY, true], 'return' => '']);
        WP_Mock::userFunction('get_user_meta', ['args' => [6, self::META_KEY, true], 'return' => ['id' => 'x']]);
        WP_Mock::userFunction('wp_cache_delete');
        $records = new WpZipJobRecords(self::PREFIX);

        $this->assertNull($records->forUser(5));
        $this->assertNull($records->forUser(6));
    }

    public function testAllListsEveryUserWithAJobOnTheSite(): void
    {
        $record = ZipJobRecord::create(ZipJobId::generate(), 5, 'a.zip', 1000, '/r', ['l1_Lw']);
        WP_Mock::userFunction('get_users', [
            'times'  => 1,
            'args'   => [['blog_id' => 0, 'meta_key' => self::META_KEY, 'fields' => 'ID', 'number' => -1, 'count_total' => false]],
            'return' => ['5', '6'],
        ]);
        WP_Mock::userFunction('get_user_meta', ['args' => [5, self::META_KEY, true], 'return' => $record->toArray()]);
        WP_Mock::userFunction('get_user_meta', ['args' => [6, self::META_KEY, true], 'return' => 'damaged']);
        WP_Mock::userFunction('wp_cache_delete');

        $all = (new WpZipJobRecords(self::PREFIX))->all();

        $this->assertCount(1, $all);
        $this->assertSame($record->id(), $all[0]->id());
    }

    public function testDeleteAllRemovesTheKeyOfEveryUser(): void
    {
        WP_Mock::userFunction('delete_metadata', ['times' => 1, 'args' => ['user', 0, self::META_KEY, '', true]]);

        (new WpZipJobRecords(self::PREFIX))->deleteAll();

        $this->addToAssertionCount(1);
    }
}
