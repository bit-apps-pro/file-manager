<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveService;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Tests\Drive\InMemoryDriveRecords;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Drive/InMemoryDriveRecords.php';

/**
 * Drive records: public view, copies, service labels and the in-memory store used by other tests.
 *
 * @internal
 *
 * @coversNothing
 */
class DriveRecordTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testPublicArrayNeverHoldsSecrets(): void
    {
        $saved = self::drive('ENC')->toPublicArray();
        $empty = self::drive('')->toPublicArray();

        $this->assertArrayNotHasKey('secrets', $saved);
        $this->assertTrue($saved['secretsSaved']);
        $this->assertFalse($empty['secretsSaved']);
        $this->assertSame('Photos', $saved['name']);
        $this->assertSame(['bucket' => 'b1'], $saved['settings']);
    }

    public function testWithCopiesLeaveTheOriginalUnchanged(): void
    {
        $original = self::drive('ENC');
        $copy     = $original->withStatus(DriveStatus::DISABLED);

        $this->assertSame('connected', $original->status());
        $this->assertSame('disabled', $copy->status());
    }

    public function testUnknownStatusIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::drive('ENC')->withStatus('sleeping');
    }

    public function testUnknownServiceLabelIsTheServiceName(): void
    {
        $this->assertSame('x', DriveService::label('x'));
        $this->assertSame('S3-compatible', DriveService::label('s3'));
    }

    public function testInMemoryRecordsGiveIdsAndDelete(): void
    {
        $records = new InMemoryDriveRecords();
        $first   = $records->save(self::drive('A'));
        $second  = $records->save(self::drive('B'));

        $records->delete(1);

        $this->assertSame(1, $first->id());
        $this->assertSame(2, $second->id());
        $this->assertNull($records->find(1));
        $this->assertCount(1, $records->all());
    }

    private static function drive(string $secrets): DriveRecord
    {
        return new DriveRecord(null, 'Photos', DriveService::S3, DriveStatus::CONNECTED, ['bucket' => 'b1'], $secrets, [], 1);
    }
}
