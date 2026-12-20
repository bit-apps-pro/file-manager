<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\TempTables;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Temporary table names stay short and come from the restore ID.
 *
 * @internal
 *
 * @coversNothing
 */
final class TempTablesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testNamesUseFourHexDigitsOfTheRestoreId(): void
    {
        $this->assertSame('bfmnc0ff_', TempTables::newPrefix('20261220-160000-c0ffee'));
        $this->assertSame('bfmoc0ff_', TempTables::oldPrefix('20261220-160000-c0ffee'));
        $this->assertSame('bfmnc0ff_000012', TempTables::name('bfmnc0ff_', 12));
    }

    public function testRestoreIdIsChecked(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TempTables::newPrefix('x`; DROP');
    }
}
