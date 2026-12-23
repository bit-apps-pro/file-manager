<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupOptions;
use PHPUnit\Framework\TestCase;

/**
 * Backup options: the part size cap a drive sets, and how it survives the job state.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupOptionsTest extends TestCase
{
    private const MB20 = 20971520;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testPartCapLeavesRoomForZipAndEncryption(): void
    {
        $options = self::options(524288000)->withPartCap(self::MB20);

        $this->assertSame(18874368, $options->partSize());
        $this->assertSame(self::MB20, $options->partCap());
    }

    public function testSmallerSettingStays(): void
    {
        $this->assertSame(1000, self::options(1000)->withPartCap(self::MB20)->partSize());
    }

    public function testNoCapByDefault(): void
    {
        $this->assertNull(self::options(1000)->partCap());
        $this->assertNull(BackupOptions::fromArray(self::options(1000)->toArray())->partCap());
    }

    public function testPartCapSurvivesTheJobState(): void
    {
        $options = BackupOptions::fromArray(self::options(524288000)->withPartCap(self::MB20)->toArray());

        $this->assertSame(self::MB20, $options->partCap());
        $this->assertSame(18874368, $options->partSize());
    }

    private static function options(int $partSize): BackupOptions
    {
        return new BackupOptions(3, true, true, false, [], $partSize);
    }
}
