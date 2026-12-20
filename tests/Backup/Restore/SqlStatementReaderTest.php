<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Database\SqlExporter;
use BitApps\FM\Backup\Restore\DamagedSql;
use BitApps\FM\Backup\Restore\SqlStatement;
use BitApps\FM\Backup\Restore\SqlStatementReader;
use BitApps\FM\Tests\Backup\BackupTempDir;
use BitApps\FM\Tests\Backup\FakeDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';
require_once __DIR__ . '/../FakeDatabase.php';

/**
 * Backup SQL is untrusted: only the statements the exporter writes are read, split by a quote-aware scanner.
 *
 * @internal
 *
 * @coversNothing
 */
final class SqlStatementReaderTest extends TestCase
{
    use BackupTempDir;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testReadsWhatTheExporterWrites(): void
    {
        $db = new FakeDatabase();
        $db->addTable('wp_posts', ['id' => [false, false], 'title' => [false, false], 'data' => [true, false]], [
            ['id' => '1', 'title' => "it's a \\ test;\nwith 'quotes' and \0 and 🎉", 'data' => "\x00\xFF;\n'"],
            ['id' => '2', 'title' => '', 'data' => ''],
            ['id' => '3', 'title' => null, 'data' => null],
        ]);
        $db->addView('wp_view');
        $exporter = SqlExporter::start($db);
        while ($exporter->exportBatch($this->dir, PHP_INT_MAX, PHP_INT_MAX) !== SqlExporter::FINISHED);

        $kinds  = [];
        $reader = new SqlStatementReader($this->dir . '/database/000001.sql', 0);
        while (($statement = $reader->next()) !== null) {
            $kinds[] = $statement->kind() . ':' . ($statement->table() ?? '-');
        }

        $this->assertSame(['set:-', 'set:-', 'set:-', 'set:-', 'drop:wp_posts', 'create_table:wp_posts', 'insert:wp_posts', 'drop:wp_view', 'create_view:wp_view'], $kinds);
        $this->assertSame(filesize($this->dir . '/database/000001.sql'), $reader->offset());
    }

    public function testSemicolonNewlineInsideTextDoesNotSplit(): void
    {
        $statements = $this->readAll("INSERT INTO `wp_a` (`v`) VALUES ('a;\nb'),('c');\n");

        $this->assertCount(1, $statements);
        $this->assertSame('insert', $statements[0]->kind());
    }

    public function testEscapedQuoteAtTheEndOfAValue(): void
    {
        $statements = $this->readAll("INSERT INTO `wp_a` (`v`, `w`) VALUES ('ends with \\\\', 'quote \\' and doubled '' inside');\n");

        $this->assertSame('insert', $statements[0]->kind());
    }

    public function testOffsetResumesAtTheNextStatement(): void
    {
        $file   = $this->write("DROP TABLE IF EXISTS `wp_a`;\nDROP TABLE IF EXISTS `wp_b`;\n");
        $reader = new SqlStatementReader($file, 0);
        $reader->next();

        $resumed = new SqlStatementReader($file, $reader->offset());

        $this->assertSame('wp_b', $resumed->next()->table());
        $this->assertNull($resumed->next());
    }

    public function testStatementLongerThanOneReadChunkIsRead(): void
    {
        $value      = str_repeat("x';\n", 600000);
        $statements = $this->readAll("INSERT INTO `wp_a` (`v`) VALUES ('" . addslashes($value) . "');\n");

        $this->assertSame('insert', $statements[0]->kind());
    }

    public static function refused(): array
    {
        return [
            'grant'                => ["GRANT ALL ON *.* TO 'x'@'%';\n"],
            'drop database'        => ["DROP DATABASE wp;\n"],
            'subquery value'       => ["INSERT INTO `wp_a` (`v`) VALUES ((SELECT 1));\n"],
            'function value'       => ["INSERT INTO `wp_a` (`v`) VALUES (LOAD_FILE('/etc/passwd'));\n"],
            'number value'         => ["INSERT INTO `wp_a` (`v`) VALUES (1);\n"],
            'variable value'       => ["INSERT INTO `wp_a` (`v`) VALUES (@x);\n"],
            'stacked statement'    => ["INSERT INTO `wp_a` (`v`) VALUES ('a'); DROP TABLE wp_users;\n"],
            'wrong value count'    => ["INSERT INTO `wp_a` (`v`, `w`) VALUES ('a');\n"],
            'block comment'        => ["/* x */ INSERT INTO `wp_a` (`v`) VALUES ('a');\n"],
            'line comment'         => ["DROP TABLE IF EXISTS `wp_a` -- x\n;\n"],
            'hash comment'         => ["DROP TABLE IF EXISTS `wp_a` # x\n;\n"],
            'federated'            => ["CREATE TABLE `wp_a` (`v` int) ENGINE=FEDERATED CONNECTION='mysql://u@h/db/t';\n"],
            'create as select'     => ["CREATE TABLE `wp_a` (`v` int) SELECT * FROM wp_users;\n"],
            'data directory'       => ["CREATE TABLE `wp_a` (`v` int) ENGINE=InnoDB DATA DIRECTORY='/tmp';\n"],
            'definer view'         => ["CREATE DEFINER=`root`@`localhost` VIEW `wp_v` AS select 1;\n"],
            'name with a space'    => ["DROP TABLE IF EXISTS `wp a`;\n"],
            'set global'           => ["SET GLOBAL general_log = 1;\n"],
            'set other variable'   => ["SET autocommit = 0;\n"],
            'update'               => ["UPDATE `wp_options` SET `option_value` = 'x';\n"],
        ];
    }

    #[DataProvider('refused')]
    public function testRefuses(string $sql): void
    {
        $this->expectException(DamagedSql::class);
        $this->readAll($sql);
    }

    public function testOnlySafeSetStatementsAreRunnable(): void
    {
        $runnable = array_map(
            static fn (SqlStatement $s): bool => $s->runnable(),
            $this->readAll("SET NAMES utf8mb4;\nSET foreign_key_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\nSET sql_mode = 'ANSI';\nSET sql_mode = '';\n")
        );

        $this->assertSame([true, true, true, true, false, true], $runnable);
    }

    public function testStatementOverTheLimitIsDamaged(): void
    {
        $file = $this->write("INSERT INTO `wp_a` (`v`) VALUES ('" . str_repeat('a', SqlStatementReader::MAX_STATEMENT_BYTES) . "');\n");

        $this->expectException(DamagedSql::class);
        $this->expectExceptionMessage('a statement is too large');
        (new SqlStatementReader($file, 0))->next();
    }

    public function testMissingFinalTerminatorIsDamaged(): void
    {
        $this->expectException(DamagedSql::class);
        $this->readAll("DROP TABLE IF EXISTS `wp_a`;\nDROP TABLE IF EXISTS `wp_b`;");
    }

    public function testWithTableReplacesOnlyTheObjectName(): void
    {
        [$drop, $create, $insert, $view] = $this->readAll(
            "DROP TABLE IF EXISTS `wp_posts`;\nCREATE TABLE `wp_posts` (\n  `id` int COMMENT 'wp_posts'\n) ENGINE=InnoDB;\n"
            . "INSERT INTO `wp_posts` (`id`) VALUES ('wp_posts');\nCREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `wp_v` AS select `wp_posts`.`id` from `wp_posts`;\n"
        );

        $this->assertSame('DROP TABLE IF EXISTS `bfmn_000001`', $drop->withTable('bfmn_000001'));
        $this->assertSame("CREATE TABLE `bfmn_000001` (\n  `id` int COMMENT 'wp_posts'\n) ENGINE=InnoDB", $create->withTable('bfmn_000001'));
        $this->assertSame("INSERT INTO `bfmn_000001` (`id`) VALUES ('wp_posts')", $insert->withTable('bfmn_000001'));
        $this->assertSame('CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `bfmn_000002` AS select `wp_posts`.`id` from `wp_posts`', $view->withTable('bfmn_000002'));
    }

    public function testRealCreateTableIsAccepted(): void
    {
        $create = "CREATE TABLE `wp_options` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n"
            . "  `option_value` longtext NOT NULL,\n  `autoload` varchar(20) NOT NULL DEFAULT 'yes',\n  `select_count` int DEFAULT NULL,\n  `updated` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),\n"
            . "  PRIMARY KEY (`option_id`),\n  UNIQUE KEY `option_name` (`option_name`),\n  KEY `autoload` (`autoload`)\n) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci COMMENT='union select data directory'";

        $statements = $this->readAll($create . ";\n");

        $this->assertSame(['create_table', 'wp_options'], [$statements[0]->kind(), $statements[0]->table()]);
    }

    /**
     * @return SqlStatement[]
     */
    private function readAll(string $sql): array
    {
        $reader     = new SqlStatementReader($this->write($sql), 0);
        $statements = [];
        while (($statement = $reader->next()) !== null) {
            $statements[] = $statement;
        }

        return $statements;
    }

    private function write(string $sql): string
    {
        $file = $this->dir . '/test.sql';
        file_put_contents($file, $sql);

        return $file;
    }
}
