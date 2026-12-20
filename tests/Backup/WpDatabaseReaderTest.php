<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Database\WpDatabaseReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The $wpdb side of the database export: quoting, object types, keys, views without DEFINER, gone tables and errors.
 *
 * @internal
 *
 * @coversNothing
 */
final class WpDatabaseReaderTest extends TestCase
{
    private FakeWpdb $wpdb;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        if (!\defined('ARRAY_A')) {
            \define('ARRAY_A', 'ARRAY_A');
            \define('ARRAY_N', 'ARRAY_N');
        }

        $this->wpdb = new FakeWpdb();
    }

    public function testQuoteRemovesThePlaceholderEscape(): void
    {
        $this->assertSame("'it\\'s 100%'", $this->reader()->quote("it's 100%"));
    }

    public function testObjectsAreTablesThenViewsWithThePrefix(): void
    {
        $this->wpdb->answers['SHOW FULL TABLES LIKE'] = [['wp_v', 'VIEW'], ['wp_posts', 'BASE TABLE'], ['wp_a', 'BASE TABLE']];

        $this->assertSame(
            [['name' => 'wp_a', 'type' => 'table'], ['name' => 'wp_posts', 'type' => 'table'], ['name' => 'wp_v', 'type' => 'view']],
            $this->reader()->objects()
        );
        $this->assertStringContainsString("LIKE 'wp\\\\_%'", $this->wpdb->queries[0]);
    }

    public function testViewDefinerIsRemoved(): void
    {
        $this->wpdb->answers['SHOW CREATE VIEW'] = [['wp_v', 'CREATE ALGORITHM=UNDEFINED DEFINER=`app`@`localhost` SQL SECURITY DEFINER VIEW `wp_v` AS select 1 AS `x`']];

        $this->assertSame('CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `wp_v` AS select 1 AS `x`', $this->reader()->createStatement('wp_v', 'view'));
    }

    public function testGoneTableIsNull(): void
    {
        $this->wpdb->error = "Table 'site.wp_gone' doesn't exist";

        $this->assertNull($this->reader()->createStatement('wp_gone', 'table'));
        $this->assertNull($this->reader()->rowsAfterKey('wp_gone', ['id'], 'id', null, 10));
    }

    public function testOtherDatabaseErrorsThrow(): void
    {
        $this->wpdb->error = 'MySQL server has gone away';

        $this->expectException(RuntimeException::class);
        $this->reader()->rowsAtOffset('wp_t', ['id'], [], 0, 10);
    }

    public function testColumnsMarkBinaryAndGenerated(): void
    {
        $this->wpdb->answers['SHOW COLUMNS FROM'] = [
            ['Field' => 'id', 'Type' => 'bigint(20) unsigned', 'Extra' => 'auto_increment'],
            ['Field' => 'data', 'Type' => 'longblob', 'Extra' => ''],
            ['Field' => 'hash', 'Type' => 'varbinary(32)', 'Extra' => ''],
            ['Field' => 'total', 'Type' => 'int(11)', 'Extra' => 'STORED GENERATED'],
            ['Field' => 'twice', 'Type' => 'int(11)', 'Extra' => 'VIRTUAL GENERATED'],
            ['Field' => 'maria', 'Type' => 'int(11)', 'Extra' => 'PERSISTENT GENERATED'],
            ['Field' => 'created', 'Type' => 'datetime', 'Extra' => 'DEFAULT_GENERATED'],
            ['Field' => 'updated', 'Type' => 'timestamp', 'Extra' => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP'],
        ];

        $this->assertSame([
            ['name' => 'id', 'binary' => false, 'generated' => false],
            ['name' => 'data', 'binary' => true, 'generated' => false],
            ['name' => 'hash', 'binary' => true, 'generated' => false],
            ['name' => 'total', 'binary' => false, 'generated' => true],
            ['name' => 'twice', 'binary' => false, 'generated' => true],
            ['name' => 'maria', 'binary' => false, 'generated' => true],
            ['name' => 'created', 'binary' => false, 'generated' => false],
            ['name' => 'updated', 'binary' => false, 'generated' => false],
        ], $this->reader()->columns('wp_t'));
    }

    public function testIntegerKeyOnlyForOneIntegerColumn(): void
    {
        $this->wpdb->answers['SHOW KEYS FROM']    = [['Column_name' => 'ID', 'Seq_in_index' => '1']];
        $this->wpdb->answers['SHOW COLUMNS FROM'] = [['Field' => 'ID', 'Type' => 'bigint(20) unsigned', 'Extra' => '']];
        $this->assertSame('ID', $this->reader()->integerKey('wp_posts'));

        $this->wpdb->answers['SHOW KEYS FROM'] = [['Column_name' => 'a', 'Seq_in_index' => '1'], ['Column_name' => 'b', 'Seq_in_index' => '2']];
        $this->assertNull($this->reader()->integerKey('wp_pair'));
        $this->assertSame(['a', 'b'], $this->reader()->orderColumns('wp_pair'));
    }

    public function testKeysetQueryUsesTheLastKey(): void
    {
        $this->wpdb->answers['SELECT'] = [['id' => '7']];

        $this->reader()->rowsAfterKey('wp_t', ['id', 'v`x'], 'id', '6', 500);

        $this->assertContains('SELECT `id`, `v``x` FROM `wp_t` WHERE `id` > 6 ORDER BY `id` LIMIT 500', $this->wpdb->queries);
    }

    public function testKeysetQueryKeepsBigKeysExact(): void
    {
        $this->reader()->rowsAfterKey('wp_t', ['id'], 'id', '18446744073709551615', 500);

        $this->assertContains('SELECT `id` FROM `wp_t` WHERE `id` > 18446744073709551615 ORDER BY `id` LIMIT 500', $this->wpdb->queries);
    }

    public function testKeysetQueryRefusesAKeyThatIsNotAnInteger(): void
    {
        $this->expectException(RuntimeException::class);

        $this->reader()->rowsAfterKey('wp_t', ['id'], 'id', '6 OR 1=1', 500);
    }

    public function testRowSizesSumTheColumnLengthsOfTheSamePage(): void
    {
        $this->wpdb->answers['SELECT COALESCE'] = [['size' => '10'], ['size' => '3']];

        $this->assertSame([10, 3], $this->reader()->rowSizesAfterKey('wp_t', ['id', 'v`x'], 'id', '6', 500));
        $this->assertSame([10, 3], $this->reader()->rowSizesAtOffset('wp_log', ['id'], ['a'], 20, 500));
        $this->assertSame([
            'SELECT COALESCE(LENGTH(`id`), 0) + COALESCE(LENGTH(`v``x`), 0) FROM `wp_t` WHERE `id` > 6 ORDER BY `id` LIMIT 500',
            'SELECT COALESCE(LENGTH(`id`), 0) FROM `wp_log` ORDER BY `a` LIMIT 500 OFFSET 20',
        ], $this->wpdb->queries);
    }

    public function testRowSizesOfGoneTableAreNull(): void
    {
        $this->wpdb->error = "Table 'site.wp_gone' doesn't exist";

        $this->assertNull($this->reader()->rowSizesAfterKey('wp_gone', ['id'], 'id', null, 10));
    }

    public function testExportZoneSetsUtcOnceAndPutsTheZoneBack(): void
    {
        $this->wpdb->answers['SELECT @@session.time_zone'] = [['+06:00']];
        $this->wpdb->answers['SELECT']                     = [['id' => '7']];
        $reader                                            = $this->reader();

        $rows = $reader->inExportZone(fn (): array => [$reader->rowsAtOffset('wp_t', ['id'], [], 0, 10), $reader->rowsAtOffset('wp_t', ['id'], [], 10, 10)]);

        $this->assertSame([[['id' => '7']], [['id' => '7']]], $rows);
        $this->assertSame([
            'SELECT @@session.time_zone',
            "SET time_zone = '+00:00'",
            'SELECT `id` FROM `wp_t` LIMIT 10 OFFSET 0',
            'SELECT `id` FROM `wp_t` LIMIT 10 OFFSET 10',
            "SET time_zone = '+06:00'",
        ], $this->wpdb->queries);
    }

    public function testZoneIsPutBackWhenTheReadFails(): void
    {
        $this->wpdb->answers['SELECT @@session.time_zone'] = [['SYSTEM']];
        $this->wpdb->failOn                                = 'SELECT `id`';

        try {
            $reader = $this->reader();
            $reader->inExportZone(fn () => $reader->rowsAfterKey('wp_t', ['id'], 'id', null, 10));
            $this->fail('A database error must throw.');
        } catch (RuntimeException $e) {
            $this->assertSame("SET time_zone = 'SYSTEM'", end($this->wpdb->queries));
        }
    }

    private function reader(): WpDatabaseReader
    {
        return new WpDatabaseReader($this->wpdb, 'wp_');
    }
}

/**
 * A $wpdb stand-in that answers queries by their first words and records them.
 */
final class FakeWpdb
{
    public string $last_error = '';

    public string $error = '';

    public string $failOn = '';

    public string $charset = 'utf8mb4';

    /**
     * @var array<string, array>
     */
    public array $answers = [];

    /**
     * @var string[]
     */
    public array $queries = [];

    public function suppress_errors($suppress = true)
    {
        return false;
    }

    public function _real_escape($text)
    {
        return str_replace('%', '{abc123}', addslashes($text));
    }

    public function remove_placeholder_escape($text)
    {
        return str_replace('{abc123}', '%', $text);
    }

    public function esc_like($text)
    {
        return addcslashes($text, '_%\\');
    }

    public function prepare($query, ...$args)
    {
        $args = \is_array($args[0] ?? null) ? $args[0] : $args;

        return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $query), array_map(fn ($a) => \is_int($a) ? $a : $this->remove_placeholder_escape($this->_real_escape((string) $a)), $args));
    }

    public function get_results($query, $output = null)
    {
        return $this->answer($query);
    }

    public function get_col($query)
    {
        return array_map(static fn (array $row) => reset($row), $this->answer($query));
    }

    public function get_row($query, $output = null)
    {
        return $this->answer($query)[0] ?? null;
    }

    public function get_var($query)
    {
        $row = $this->answer($query)[0] ?? null;

        return $row === null ? null : reset($row);
    }

    public function query($query)
    {
        $this->answer($query);

        return true;
    }

    private function answer(string $query): array
    {
        $this->queries[]  = $query;
        $this->last_error = $this->failOn !== '' && strpos($query, $this->failOn) === 0 ? 'MySQL server has gone away' : $this->error;
        if ($this->last_error !== '') {
            return [];
        }
        foreach ($this->answers as $start => $rows) {
            if (strpos($query, $start) === 0) {
                return $rows;
            }
        }

        return [];
    }
}
