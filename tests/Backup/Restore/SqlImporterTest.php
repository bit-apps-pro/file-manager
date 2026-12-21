<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Database\SqlExporter;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Restore\DamagedSql;
use BitApps\FM\Backup\Restore\SqlImporter;
use BitApps\FM\Tests\Backup\BackupTempDir;
use BitApps\FM\Tests\Backup\FakeDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../BackupTempDir.php';
require_once __DIR__ . '/../FakeDatabase.php';
require_once __DIR__ . '/RestoreFixtures.php';

/**
 * The backup SQL goes into temporary tables only; the drives table, live plugin options and the active plugin survive.
 *
 * @internal
 *
 * @coversNothing
 */
final class SqlImporterTest extends TestCase
{
    use BackupTempDir;

    private const RESTORE_ID = '20261220-160000-c0ffee';

    private const PLUGIN = 'file-manager/file-manager.php';

    private const HEADER = "SET NAMES utf8mb4;\nSET foreign_key_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n";

    private const POSTS = "DROP TABLE IF EXISTS `wp_posts`;\nCREATE TABLE `wp_posts` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB;\nINSERT INTO `wp_posts` (`id`) VALUES ('1'),('2');\nINSERT INTO `wp_posts` (`id`) VALUES ('3');\n";

    private const OPTIONS = "DROP TABLE IF EXISTS `wp_options`;\nCREATE TABLE `wp_options` (`option_name` varchar(191) NOT NULL) ENGINE=InnoDB;\nINSERT INTO `wp_options` (`option_name`) VALUES ('cron');\n";

    private const FIRST_ROWS = "INSERT INTO `bfmnc0ff_000001` (`id`) VALUES ('1'),('2')";

    private const LAST_ROW = "INSERT INTO `bfmnc0ff_000001` (`id`) VALUES ('3')";

    private FakeDatabase $db;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->db = new FakeDatabase();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testTablesAreCreatedUnderTemporaryNames(): void
    {
        $importer = $this->importer(['000001.sql' => self::HEADER . self::POSTS . "DROP VIEW IF EXISTS `wp_view`;\nCREATE VIEW `wp_view` AS select 1;\n"]);

        $this->runAll($importer);

        $this->assertSame(['wp_posts' => 'bfmnc0ff_000001', 'wp_view' => 'bfmnc0ff_000002'], $importer->tableMap());
        $this->assertContains('DROP TABLE IF EXISTS `bfmnc0ff_000001`', $this->db->statements);
        $this->assertContains('CREATE TABLE `bfmnc0ff_000001` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB', $this->db->statements);
        $this->assertContains(self::FIRST_ROWS, $this->db->statements);
        $this->assertContains('CREATE VIEW `bfmnc0ff_000002` AS select 1', $this->db->statements);
        $this->assertSame([], preg_grep('/`wp_/', $this->db->statements));
    }

    public function testForeignKeysPointAtTemporaryTablesUnderFreeNames(): void
    {
        $child = "CREATE TABLE `wp_child` (\n  `id` int NOT NULL,\n  `pid` int DEFAULT NULL,\n"
            . "  CONSTRAINT `wp_child_ibfk_1` FOREIGN KEY (`pid`) REFERENCES `wp_parent` (`id`),\n"
            . "  CONSTRAINT `wp_child_self_fk` FOREIGN KEY (`pid`) REFERENCES `wp_child` (`id`) ON DELETE CASCADE,\n"
            . "  CONSTRAINT `wp_child_chk_1` CHECK ((`id` > 0)),\n"
            . "  CONSTRAINT `id_positive` CHECK ((`id` > 0))\n) ENGINE=InnoDB;\n";
        $importer = $this->importer(['000001.sql' => self::HEADER . $child . "CREATE TABLE `wp_parent` (`id` int NOT NULL) ENGINE=InnoDB;\n"]);

        $this->runAll($importer);

        $this->assertSame(['wp_child' => 'bfmnc0ff_000001', 'wp_parent' => 'bfmnc0ff_000002'], $importer->tableMap());
        $this->assertContains(
            "CREATE TABLE `bfmnc0ff_000001` (\n  `id` int NOT NULL,\n  `pid` int DEFAULT NULL,\n"
            . "  CONSTRAINT `bfmnc0ff_000001_ibfk_1` FOREIGN KEY (`pid`) REFERENCES `bfmnc0ff_000002` (`id`),\n"
            . "  CONSTRAINT `bfmnc0ff_000001_c1` FOREIGN KEY (`pid`) REFERENCES `bfmnc0ff_000001` (`id`) ON DELETE CASCADE,\n"
            . "  CONSTRAINT `bfmnc0ff_000001_chk_1` CHECK ((`id` > 0)),\n"
            . "  CONSTRAINT `bfmnc0ff_000001_c2` CHECK ((`id` > 0))\n) ENGINE=InnoDB",
            $this->db->statements
        );
        $this->assertSame(['wp_child' => ['bfmnc0ff_000001_c1' => 'wp_child_self_fk', 'bfmnc0ff_000001_c2' => 'id_positive']], $importer->constraintNames());
    }

    public function testReferencesOutsideTheRestoreKeepTheirNames(): void
    {
        $create = "CREATE TABLE `wp_child` (\n  `a` int,\n  `b` int,\n  `c` int COMMENT 'REFERENCES `wp_x`',\n"
            . "  CONSTRAINT `fk_other_schema` FOREIGN KEY (`a`) REFERENCES `wp_parent`.`wp_parent` (`id`),\n"
            . "  CONSTRAINT `fk_other_prefix` FOREIGN KEY (`b`) REFERENCES `other_parent` (`id`),\n"
            . "  CONSTRAINT `fk_drives` FOREIGN KEY (`c`) REFERENCES `wp_bitapps_fm_drives` (`id`)\n) ENGINE=InnoDB;\n";
        $importer = $this->importer(['000001.sql' => self::HEADER . $create]);

        $this->runAll($importer);

        $this->assertSame(['wp_child' => 'bfmnc0ff_000001'], $importer->tableMap());
        $this->assertContains(
            "CREATE TABLE `bfmnc0ff_000001` (\n  `a` int,\n  `b` int,\n  `c` int COMMENT 'REFERENCES `wp_x`',\n"
            . "  CONSTRAINT `bfmnc0ff_000001_c1` FOREIGN KEY (`a`) REFERENCES `wp_parent`.`wp_parent` (`id`),\n"
            . "  CONSTRAINT `bfmnc0ff_000001_c2` FOREIGN KEY (`b`) REFERENCES `other_parent` (`id`),\n"
            . "  CONSTRAINT `bfmnc0ff_000001_c3` FOREIGN KEY (`c`) REFERENCES `wp_bitapps_fm_drives` (`id`)\n) ENGINE=InnoDB",
            $this->db->statements
        );
    }

    public function testExporterOutputImports(): void
    {
        $source = new FakeDatabase();
        $source->addTable('wp_posts', ['id' => [false, false], 'title' => [false, false], 'data' => [true, false]], [
            ['id' => '1', 'title' => "it's;\nfine", 'data' => "\x00\xFF"],
            ['id' => '2', 'title' => null, 'data' => null],
        ]);
        $exporter = SqlExporter::start($source);
        while ($exporter->exportBatch($this->dir . '/sql', PHP_INT_MAX, PHP_INT_MAX) !== SqlExporter::FINISHED);

        $importer = SqlImporter::start(RestoreFixtures::signed(), $this->dir . '/sql', self::RESTORE_ID, 'wp_', self::PLUGIN);
        $this->runAll($importer);

        $this->assertSame(['wp_posts' => 'bfmnc0ff_000001'], $importer->tableMap());
        $this->assertCount(1, preg_grep('/^INSERT INTO `bfmnc0ff_000001` /', $this->db->statements));
    }

    public function testDrivesTableIsNeverImported(): void
    {
        $drives   = "DROP TABLE IF EXISTS `wp_bitapps_fm_drives`;\nCREATE TABLE `wp_bitapps_fm_drives` (`id` int NOT NULL) ENGINE=InnoDB;\nINSERT INTO `wp_bitapps_fm_drives` (`id`) VALUES ('7');\n";
        $importer = $this->importer(['000001.sql' => self::HEADER . $drives . self::POSTS]);

        $this->runAll($importer);

        $this->assertSame(['wp_posts' => 'bfmnc0ff_000001'], $importer->tableMap());
        $this->assertSame([], preg_grep("/drives|'7'/", $this->db->statements));
    }

    public function testInsertsRunInATransactionWithTheOffset(): void
    {
        $sql      = self::HEADER . self::POSTS;
        $importer = $this->importer(['000001.sql' => $sql]);

        $this->assertFalse($importer->step($this->db, PHP_INT_MAX));

        $this->assertSame(['START TRANSACTION', self::FIRST_ROWS, self::LAST_ROW, 'COMMIT'], \array_slice($this->db->statements, -4));
        $this->assertSame(\strlen($sql), $importer->state()['offset']);
    }

    public function testResumeStartsAtTheSavedOffset(): void
    {
        $importer = $this->importer(['000001.sql' => self::HEADER . self::POSTS]);
        $importer->step($this->db, 0);
        $this->db->statements = [];

        $this->runAll(SqlImporter::fromState($importer->state()));

        $this->assertNotContains(self::FIRST_ROWS, $this->db->statements);
        $this->assertContains(self::LAST_ROW, $this->db->statements);
        $this->assertNotContains('CREATE TABLE `bfmnc0ff_000001` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB', $this->db->statements);
    }

    public function testSessionSettingsRunAgainAfterAResume(): void
    {
        $importer = $this->importer(['000001.sql' => self::HEADER . self::POSTS]);
        $importer->step($this->db, 0);
        $this->db->statements = [];

        SqlImporter::fromState($importer->state())->step($this->db, PHP_INT_MAX);

        $this->assertSame(['SET NAMES utf8mb4', 'SET foreign_key_checks = 0', "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'", "SET time_zone = '+00:00'"], \array_slice($this->db->statements, 0, 4));
    }

    public function testRepeatedBatchAfterACrashIsSkippedOnDuplicateKey(): void
    {
        $importer = $this->importer(['000001.sql' => self::HEADER . self::POSTS]);
        $saved    = $importer->state();
        $importer->step($this->db, 0);
        $this->db->duplicates = [self::FIRST_ROWS];

        $this->runAll(SqlImporter::fromState($saved));

        $this->assertContains(self::LAST_ROW, $this->db->statements);
    }

    public function testDuplicateKeyOutsideAResumeFails(): void
    {
        $this->db->duplicates = [self::LAST_ROW];

        $this->expectException(RuntimeException::class);

        $this->runAll($this->importer(['000001.sql' => self::HEADER . self::POSTS]));
    }

    public function testLivePluginOptionsAreCopiedIn(): void
    {
        $this->runAll($this->importer(['000001.sql' => self::HEADER . self::OPTIONS]));

        $this->assertSame([['wp_options', 'bfmnc0ff_000001', 'bitapps_fm_']], $this->db->copiedOptions);
    }

    public function testPluginStaysActive(): void
    {
        $this->db->options['bfmnc0ff_000001'] = ['active_plugins' => serialize(['zeta/zeta.php', 'akismet/akismet.php'])];

        $this->runAll($this->importer(['000001.sql' => self::HEADER . self::OPTIONS]));

        $this->assertSame(serialize(['akismet/akismet.php', self::PLUGIN, 'zeta/zeta.php']), $this->db->options['bfmnc0ff_000001']['active_plugins']);
    }

    public function testPluginIsAddedWhenTheBackupHasNoActivePlugins(): void
    {
        $this->runAll($this->importer(['000001.sql' => self::HEADER . self::OPTIONS]));

        $this->assertSame(serialize([self::PLUGIN]), $this->db->options['bfmnc0ff_000001']['active_plugins']);
    }

    public function testCronRowIsDropped(): void
    {
        $this->db->options['bfmnc0ff_000001'] = ['cron' => 'a:0:{}'];

        $this->runAll($this->importer(['000001.sql' => self::HEADER . self::OPTIONS]));

        $this->assertArrayNotHasKey('cron', $this->db->options['bfmnc0ff_000001']);
    }

    public function testFilesAreImportedInNameOrder(): void
    {
        $importer = $this->importer([
            '000002.sql' => self::HEADER . "INSERT INTO `wp_posts` (`id`) VALUES ('9');\n",
            '000001.sql' => self::HEADER . self::POSTS,
        ]);

        $this->runAll($importer);

        $inserts = array_values(preg_grep('/^INSERT/', $this->db->statements));
        $this->assertSame("INSERT INTO `bfmnc0ff_000001` (`id`) VALUES ('9')", end($inserts));
    }

    public function testStatementOverMaxPacketIsRefused(): void
    {
        $this->db->maxPacket = 40;

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('A database row is larger than this server allows (max_allowed_packet).');

        $this->runAll($this->importer(['000001.sql' => self::HEADER . self::POSTS]));
    }

    public function testNameWithoutThePrefixIsDamaged(): void
    {
        $this->expectException(DamagedSql::class);

        $this->runAll($this->importer(['000001.sql' => self::HEADER . "DROP TABLE IF EXISTS `other_posts`;\n"]));
    }

    public function testUnknownFileInTheDatabaseFolderIsDamaged(): void
    {
        $this->expectException(DamagedSql::class);

        $this->importer(['000001.sql' => self::HEADER, 'evil.php' => '<?php']);
    }

    /**
     * Writes the SQL files under sql/database/ and starts an importer on them.
     */
    private function importer(array $files): SqlImporter
    {
        $paths = [];
        foreach ($files as $name => $sql) {
            $paths['sql/database/' . $name] = $sql;
        }

        $this->writeFiles($paths);

        return SqlImporter::start(RestoreFixtures::signed(), $this->dir . '/sql', self::RESTORE_ID, 'wp_', self::PLUGIN);
    }

    /**
     * Runs steps until the import is done.
     */
    private function runAll(SqlImporter $importer): void
    {
        $steps = 0;
        while (!$importer->step($this->db, PHP_INT_MAX)) {
            $this->assertLessThan(100, ++$steps);
        }
    }
}
