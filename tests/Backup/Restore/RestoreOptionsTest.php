<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\RestoreOptions;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestoreFixtures.php';

/**
 * What a restore brings back: the database, the files, or both, as far as the backup holds them.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testEverythingIsOnByDefault(): void
    {
        $options = RestoreOptions::fromInput([], RestoreFixtures::signed());

        $this->assertTrue($options->database());
        $this->assertTrue($options->files());
        $this->assertSame(['wp-content', 'uploads'], $options->sources());
        $this->assertTrue($options->safetyBackup());
        $this->assertFalse($options->trustUnsigned());
    }

    public function testChoicesAreRead(): void
    {
        $options = RestoreOptions::fromInput(['database' => 'false', 'files' => true, 'safetyBackup' => false, 'trustUnsigned' => '1'], RestoreFixtures::signed());

        $this->assertFalse($options->database());
        $this->assertTrue($options->files());
        $this->assertFalse($options->safetyBackup());
        $this->assertTrue($options->trustUnsigned());
    }

    public function testMissingContentIsDropped(): void
    {
        $databaseOnly = RestoreFixtures::signed(['parts' => [RestoreFixtures::fields()['parts'][0]], 'contents' => ['database' => true, 'files' => false]]);

        $options = RestoreOptions::fromInput([], $databaseOnly);

        $this->assertTrue($options->database());
        $this->assertFalse($options->files());
        $this->assertSame([], $options->sources());
    }

    public function testNothingToRestoreIsRefused(): void
    {
        $filesOnly = RestoreFixtures::signed(['parts' => [RestoreFixtures::fields()['parts'][1]], 'contents' => ['database' => false, 'files' => true]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Choose the database, the files, or both.');
        RestoreOptions::fromInput(['files' => false], $filesOnly);
    }

    public function testUnknownOptionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown restore option: core');
        RestoreOptions::fromInput(['core' => true], RestoreFixtures::signed());
    }

    public function testArrayRoundTrip(): void
    {
        $options = RestoreOptions::fromInput(['safetyBackup' => false], RestoreFixtures::signed());

        $this->assertEquals($options, RestoreOptions::fromArray($options->toArray()));
    }
}
