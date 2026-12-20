<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\DatabaseSwap;
use BitApps\FM\Tests\Backup\FakeDatabase;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../FakeDatabase.php';

/**
 * The imported tables replace the live ones in one rename; the old ones stay until the admin keeps or undoes the restore.
 *
 * @internal
 *
 * @coversNothing
 */
final class DatabaseSwapTest extends TestCase
{
    private const RESTORE_ID = '20261220-160000-c0ffee';

    private const MAP = ['wp_options' => 'bfmnc0ff_000001', 'wp_posts' => 'bfmnc0ff_000002', 'wp_new' => 'bfmnc0ff_000003'];

    private FakeDatabase $db;

    private int $flushes = 0;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->db = new FakeDatabase();
        foreach (['wp_options', 'wp_posts', 'wp_extra', 'wp_bitapps_fm_drives', 'bfmnc0ff_000001', 'bfmnc0ff_000002', 'bfmnc0ff_000003', 'other_posts'] as $name) {
            $this->db->addTable($name, [], []);
        }
    }

    public function testSwapIsOneRenameStatement(): void
    {
        $this->swap()->swap();

        $this->assertSame(
            ['RENAME TABLE wp_options TO bfmoc0ff_000001, wp_posts TO bfmoc0ff_000002, bfmnc0ff_000001 TO wp_options, bfmnc0ff_000002 TO wp_posts, bfmnc0ff_000003 TO wp_new'],
            array_values(preg_grep('/^RENAME/', $this->db->statements))
        );
        $this->assertSame('CREATE TABLE `bfmnc0ff_000002` (x)', $this->db->objects['wp_posts']['create']);
        $this->assertSame('CREATE TABLE `wp_posts` (x)', $this->db->objects['bfmoc0ff_000002']['create']);
    }

    public function testSwapCopiesLivePluginRowsFirst(): void
    {
        $this->swap()->swap();

        $this->assertSame('COPY OPTIONS wp_options TO bfmnc0ff_000001', $this->db->statements[0]);
        $this->assertSame([['wp_options', 'bfmnc0ff_000001', 'bitapps_fm_']], $this->db->copiedOptions);
    }

    public function testTablesNotInTheBackupStay(): void
    {
        $this->swap()->swap();

        $this->assertSame('CREATE TABLE `wp_extra` (x)', $this->db->objects['wp_extra']['create']);
        $this->assertSame('CREATE TABLE `wp_bitapps_fm_drives` (x)', $this->db->objects['wp_bitapps_fm_drives']['create']);
        $this->assertSame('CREATE TABLE `other_posts` (x)', $this->db->objects['other_posts']['create']);
    }

    public function testIsSwappedIsReadFromTheDatabase(): void
    {
        $this->assertFalse($this->swap()->isSwapped());

        $this->swap()->swap();

        $this->assertTrue($this->swap()->isSwapped());
    }

    public function testSwapRunsOnceWhenRepeatedAfterACrash(): void
    {
        $this->swap()->swap();
        $this->swap()->swap();

        $this->assertCount(1, preg_grep('/^RENAME/', $this->db->statements));
    }

    public function testUndoPutsTheOldTablesBackAndKeepsPluginRows(): void
    {
        $this->swap()->swap();
        $this->db->statements = [];

        $this->swap()->undo();

        $this->assertSame('COPY OPTIONS wp_options TO bfmoc0ff_000001', $this->db->statements[0]);
        $this->assertSame('CREATE TABLE `wp_options` (x)', $this->db->objects['wp_options']['create']);
        $this->assertSame('CREATE TABLE `wp_posts` (x)', $this->db->objects['wp_posts']['create']);
        $this->assertSame([], $this->db->tableNames('bfm'));
        $this->assertFalse($this->swap()->isSwapped());
    }

    public function testTableOnlyInTheBackupIsDroppedOnUndo(): void
    {
        $this->swap()->swap();

        $this->swap()->undo();

        $this->assertArrayNotHasKey('wp_new', $this->db->objects);
    }

    public function testUndoAfterACrashBetweenTheRenameAndTheDropOnlyDrops(): void
    {
        $this->swap()->swap();
        $this->swap()->undo();
        $this->db->addTable('bfmnc0ff_000002', [], []);
        $this->db->statements = [];

        $this->swap()->undo();

        $this->assertSame(['DROP bfmnc0ff_000002'], $this->db->statements);
    }

    public function testKeepDropsOnlyOldTables(): void
    {
        $this->swap()->swap();

        $this->swap()->keep();

        $this->assertSame([], $this->db->tableNames('bfm'));
        $this->assertSame('CREATE TABLE `bfmnc0ff_000002` (x)', $this->db->objects['wp_posts']['create']);
        $this->assertArrayHasKey('wp_extra', $this->db->objects);
    }

    public function testDropNewAfterAFailedPrepare(): void
    {
        $this->swap()->dropNew();

        $this->assertSame([], $this->db->tableNames('bfmn'));
        $this->assertSame('CREATE TABLE `wp_posts` (x)', $this->db->objects['wp_posts']['create']);
    }

    public function testCachesAreFlushedAfterSwapAndUndo(): void
    {
        $this->swap()->swap();
        $this->swap()->undo();

        $this->assertSame(2, $this->flushes);
    }

    /**
     * Returns a swap over the fake database, counting cache flushes.
     */
    private function swap(): DatabaseSwap
    {
        return new DatabaseSwap($this->db, self::MAP, self::RESTORE_ID, 'wp_', function (): void {
            ++$this->flushes;
        });
    }
}
