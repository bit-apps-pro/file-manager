<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Database\SqlExporter;
use BitApps\FM\Backup\Database\TableStats;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/FakeDatabase.php';

/**
 * Database export to SQL files: key pages, safe values, file and batch limits, resume, views and warnings.
 *
 * @internal
 *
 * @coversNothing
 */
final class SqlExporterTest extends TestCase
{
    private const HEADER = "SET NAMES utf8mb4;\nSET foreign_key_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n";

    private string $dir;

    private FakeDatabase $db;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->dir = sys_get_temp_dir() . '/bfm-sql-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->db = new FakeDatabase();
    }

    protected function tearDown(): void
    {
        $this->clearBatch();
        @rmdir($this->dir . '/database');
        rmdir($this->dir);
    }

    public function testTableWithIntegerKeyUsesKeysetPages(): void
    {
        $this->db->addTable('wp_posts', ['id' => [false, false]], self::numberedRows(1200));

        $exporter = $this->exportAll();

        $this->assertSame(['wp_posts:-', 'wp_posts:500', 'wp_posts:1000'], $this->db->queries);
        $this->assertEquals([new TableStats('wp_posts', 'table', 1200)], $exporter->tables());
        $this->assertSame(1200, substr_count($this->sql(), '),(') + substr_count($this->sql(), 'VALUES ('));
    }

    public function testTableWithoutKeyUsesOffsets(): void
    {
        $this->db->addTable('wp_log', ['id' => [false, false]], self::numberedRows(600), null, []);

        $this->exportAll();

        $this->assertSame(['wp_log@0', 'wp_log@500'], $this->db->queries);
    }

    public function testPagesAreLimitedByRowBytes(): void
    {
        $this->db->addTable('wp_blobs', ['id' => [false, false], 'v' => [true, false]], self::numberedRows(7, str_repeat('x', intdiv(SqlExporter::READ_MAX_BYTES, 3) - 1)));

        $exporter = $this->exportAll();

        $this->assertSame(['wp_blobs:-', 'wp_blobs:3', 'wp_blobs:6'], $this->db->queries);
        $this->assertEquals([new TableStats('wp_blobs', 'table', 7)], $exporter->tables());
    }

    public function testRowLargerThanTheReadBudgetIsReadAlone(): void
    {
        $rows    = self::numberedRows(3, 'small');
        $rows[0] = ['id' => '1', 'v' => str_repeat('x', SqlExporter::READ_MAX_BYTES + 1)];
        $this->db->addTable('wp_options', ['id' => [false, false], 'v' => [false, false]], $rows);

        $exporter = $this->exportAll();

        $this->assertSame(['wp_options:-', 'wp_options:1'], $this->db->queries);
        $this->assertEquals([new TableStats('wp_options', 'table', 3)], $exporter->tables());
    }

    public function testOffsetPagesAreLimitedByRowBytes(): void
    {
        $this->db->addTable('wp_log', ['id' => [false, false], 'v' => [false, false]], self::numberedRows(5, str_repeat('x', intdiv(SqlExporter::READ_MAX_BYTES, 2) - 1)), null, []);

        $this->exportAll();

        $this->assertSame(['wp_log@0', 'wp_log@2', 'wp_log@4'], $this->db->queries);
    }

    public function testRowsAreReadInsideOneExportZonePerBatch(): void
    {
        $this->db->addTable('wp_posts', ['id' => [false, false]], self::numberedRows(1200));

        $exporter = SqlExporter::start($this->db);
        $exporter->exportBatch($this->dir, PHP_INT_MAX, PHP_INT_MAX);

        $this->assertSame(1, $this->db->zoneEntries);
        $this->assertSame(['wp_posts:-', 'wp_posts:500', 'wp_posts:1000'], $this->db->queries);
        $this->assertFalse($this->db->readOutsideZone);
    }

    public function testValuesAreWrittenSafely(): void
    {
        $this->db->addTable('wp_t', ['id' => [false, false], 'a' => [false, false], 'b' => [true, false]], [
            ['id' => '1', 'a' => null, 'b' => ''],
            ['id' => '2', 'a' => "it's 100%", 'b' => "\x00\xff"],
            ['id' => '3', 'a' => "back\\slash\nline", 'b' => null],
        ]);

        $this->exportAll();

        $this->assertSame(
            self::HEADER
            . "DROP TABLE IF EXISTS `wp_t`;\nCREATE TABLE `wp_t` (x);\n"
            . "INSERT INTO `wp_t` (`id`, `a`, `b`) VALUES ('1', NULL, ''),('2', 'it\\'s 100%', 0x00ff),('3', 'back\\\\slash\\nline', NULL);\n",
            $this->sql()
        );
    }

    public function testNamesAreQuotedWithDoubledBackticks(): void
    {
        $this->db->addTable('wp_odd`name', ['co`l' => [false, false]], [['co`l' => 'x']], null);

        $this->exportAll();

        $this->assertStringContainsString('INSERT INTO `wp_odd``name` (`co``l`) VALUES', $this->sql());
        $this->assertStringContainsString('DROP TABLE IF EXISTS `wp_odd``name`;', $this->sql());
    }

    public function testGeneratedColumnsLeftOut(): void
    {
        $this->db->addTable('wp_g', ['id' => [false, false], 'total' => [false, true]], [['id' => '1', 'total' => '5']]);

        $this->exportAll();

        $this->assertStringContainsString("INSERT INTO `wp_g` (`id`) VALUES ('1');", $this->sql());
    }

    public function testFilesRotateAtLimitAndBatchesStopAtMaxBytes(): void
    {
        $this->db->addTable('wp_big', ['id' => [false, false], 'v' => [false, false]], self::numberedRows(1200, str_repeat('x', 30)));
        $exporter = SqlExporter::start($this->db, 100);

        $this->assertSame(SqlExporter::BATCH_READY, $exporter->exportBatch($this->dir, 4096, PHP_INT_MAX));
        $first = $this->batchFiles();
        $this->assertGreaterThan(1, \count($first));
        $this->assertSame('000001.sql', $first[0]);
        foreach ($first as $file) {
            $this->assertStringEndsWith(";\n", (string) file_get_contents($this->dir . '/database/' . $file));
            $this->assertStringStartsWith(self::HEADER, (string) file_get_contents($this->dir . '/database/' . $file));
        }

        $this->clearBatch();
        do {
            $result = $exporter->exportBatch($this->dir, 4096, PHP_INT_MAX);
            $this->assertNotSame($first[0], $this->batchFiles()[0] ?? '');
            $this->clearBatch();
        } while ($result !== SqlExporter::FINISHED);
    }

    public function testResumesFromStateWithoutDuplicateRows(): void
    {
        $this->db->addTable('wp_posts', ['id' => [false, false]], self::numberedRows(1200));
        $exporter = SqlExporter::start($this->db);
        $exporter->exportBatch($this->dir, PHP_INT_MAX, 0);
        $exporter->exportBatch($this->dir, PHP_INT_MAX, 0);
        $saved = $exporter->state();
        $exporter->exportBatch($this->dir, PHP_INT_MAX, 0);

        $resumed = SqlExporter::fromState($this->db, $saved);
        while ($resumed->exportBatch($this->dir, PHP_INT_MAX, 0) !== SqlExporter::FINISHED);

        preg_match_all("/\\('(\\d+)'\\)/", $this->sql(), $ids);
        $this->assertSame(array_map('strval', range(1, 1200)), $ids[1]);
    }

    public function testResumeDropsFilesALostStepLeftBehind(): void
    {
        $this->db->addTable('wp_posts', ['id' => [false, false]], self::numberedRows(1200));
        $exporter = SqlExporter::start($this->db);
        $exporter->exportBatch($this->dir, PHP_INT_MAX, 0);
        $state = $exporter->state();
        file_put_contents(\sprintf('%s/database/%06d.sql', $this->dir, $state['fileNo'] + 1), "INSERT INTO `stray` VALUES (1);\n");

        $resumed = SqlExporter::fromState($this->db, $state);
        while ($resumed->exportBatch($this->dir, PHP_INT_MAX, 0) !== SqlExporter::FINISHED);

        $this->assertSame(['000001.sql'], $this->batchFiles());
        $this->assertSame(1200, substr_count($this->sql(), '),(') + substr_count($this->sql(), 'VALUES ('));
    }

    public function testViewsComeAfterTables(): void
    {
        $this->db->addView('wp_v');
        $this->db->addTable('wp_t', ['id' => [false, false]], []);

        $this->exportAll();

        $sql = $this->sql();
        $this->assertLessThan(strpos($sql, 'DROP VIEW IF EXISTS `wp_v`;'), strpos($sql, 'CREATE TABLE `wp_t`'));
        $this->assertStringContainsString("DROP VIEW IF EXISTS `wp_v`;\nCREATE VIEW `wp_v` AS select 1;\n", $sql);
    }

    public function testRemovedTableIsAWarning(): void
    {
        $this->db->addTable('wp_a', ['id' => [false, false]], self::numberedRows(3));
        $this->db->addTable('wp_gone', ['id' => [false, false]], self::numberedRows(3));
        $exporter = SqlExporter::start($this->db);
        unset($this->db->objects['wp_gone']);

        while ($exporter->exportBatch($this->dir, PHP_INT_MAX, PHP_INT_MAX) !== SqlExporter::FINISHED);

        $this->assertSame(['Table removed during the backup: wp_gone'], $exporter->warnings());
        $this->assertEquals([new TableStats('wp_a', 'table', 3)], $exporter->tables());
    }

    public function testUnsupportedObjectsAreWarnings(): void
    {
        $this->db->unsupported = [['trigger', 'wp_audit'], ['procedure', 'wp_cleanup']];

        $exporter = $this->exportAll();

        $this->assertSame(['Not backed up (trigger): wp_audit', 'Not backed up (procedure): wp_cleanup'], $exporter->warnings());
    }

    public function testFailedCheckForUnsupportedObjectsIsAWarning(): void
    {
        $this->db->addTable('wp_posts', ['id' => [false, false]], self::numberedRows(3));
        $this->db->unsupportedError = new RuntimeException('The database could not be read for the backup.');

        $exporter = $this->exportAll();

        $this->assertSame([SqlExporter::UNCHECKED_OBJECTS], $exporter->warnings());
        $this->assertEquals([new TableStats('wp_posts', 'table', 3)], $exporter->tables());
    }

    private function exportAll(): SqlExporter
    {
        $exporter = SqlExporter::start($this->db);
        while ($exporter->exportBatch($this->dir, PHP_INT_MAX, PHP_INT_MAX) !== SqlExporter::FINISHED);

        return $exporter;
    }

    private function sql(): string
    {
        $sql = '';
        foreach ($this->batchFiles() as $file) {
            $sql .= substr((string) file_get_contents($this->dir . '/database/' . $file), \strlen(self::HEADER));
        }

        return self::HEADER . $sql;
    }

    private function batchFiles(): array
    {
        $files = is_dir($this->dir . '/database') ? array_values(array_diff(scandir($this->dir . '/database'), ['.', '..'])) : [];
        sort($files);

        return $files;
    }

    private function clearBatch(): void
    {
        foreach (is_dir($this->dir . '/database') ? new FilesystemIterator($this->dir . '/database') : [] as $file) {
            unlink($file->getPathname());
        }
    }

    private static function numberedRows(int $count, ?string $value = null): array
    {
        return array_map(static fn (int $id): array => $value === null ? ['id' => (string) $id] : ['id' => (string) $id, 'v' => $value], range(1, $count));
    }
}
