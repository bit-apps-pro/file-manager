<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Job\SitePause;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BackupTempDir.php';

/**
 * The maintenance file that pauses the site during the database export: only ours is written, refreshed or removed.
 *
 * @internal
 *
 * @coversNothing
 */
final class SitePauseTest extends TestCase
{
    use BackupTempDir;

    private int $now = 1797760800;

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

    public function testBeginWritesMarkedFile(): void
    {
        $this->assertSame(SitePause::PAUSED, $this->pause()->begin());

        $file = (string) file_get_contents($this->dir . '/.maintenance');
        $this->assertStringStartsWith('<?php $upgrading = 1797760800; ', $file);
        $this->assertStringEndsWith(SitePause::MARKER . "\n", $file);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) $this->pause()->key());
    }

    public function testOnlyARequestWithTheKeyPassesThePause(): void
    {
        $this->pause()->begin();
        $key = (string) $this->pause()->key();

        $this->assertSame(1797760800, $this->upgradingFor(null));
        $this->assertSame(1797760800, $this->upgradingFor(str_repeat('0', 32)));
        $this->assertSame(0, $this->upgradingFor($key));
    }

    public function testEachPauseHasItsOwnKey(): void
    {
        $this->pause()->begin();
        $first = $this->pause()->key();
        $this->pause()->end();
        $this->pause()->begin();

        $this->assertNotSame($first, $this->pause()->key());
    }

    public function testBeginUsesTheGivenKey(): void
    {
        $key = str_repeat('a1', 16);

        $this->pause()->begin($key);

        $this->assertSame($key, $this->pause()->key());
        $this->assertSame(0, $this->upgradingFor($key));
    }

    public function testBeginWithAKeyReplacesTheKeyOfOurOldPause(): void
    {
        $this->pause()->begin();
        $key = str_repeat('b2', 16);

        $this->pause()->begin($key);

        $this->assertSame($key, $this->pause()->key());
    }

    public static function badKeys(): array
    {
        return [
            'empty'      => [''],
            'short'      => [str_repeat('a', 31)],
            'upper case' => [str_repeat('A', 32)],
            'new line'   => [str_repeat('a', 32) . "\n"],
            'php code'   => ["', phpinfo(), '"],
        ];
    }

    #[DataProvider('badKeys')]
    public function testBeginRefusesABadKey(string $key): void
    {
        try {
            $this->pause()->begin($key);
            $this->fail('A bad key was taken.');
        } catch (InvalidArgumentException $e) {
            $this->assertFileDoesNotExist($this->dir . '/.maintenance');
        }
    }

    public function testKeyIsNullWithoutOurPause(): void
    {
        $this->assertNull($this->pause()->key());

        file_put_contents($this->dir . '/.maintenance', '<?php $upgrading = 1;');

        $this->assertNull($this->pause()->key());
    }

    public function testBeginLeavesForeignFileAlone(): void
    {
        file_put_contents($this->dir . '/.maintenance', '<?php $upgrading = 1;');

        $this->assertSame(SitePause::BUSY, $this->pause()->begin());
        $this->assertSame('<?php $upgrading = 1;', file_get_contents($this->dir . '/.maintenance'));
    }

    public function testBeginInAFolderItCannotWriteIsNotWritable(): void
    {
        chmod($this->dir, 0555);

        try {
            $this->assertSame(SitePause::NOT_WRITABLE, $this->pause()->begin());
            $this->assertFileDoesNotExist($this->dir . '/.maintenance');
        } finally {
            chmod($this->dir, 0700);
        }
    }

    public function testEndOnlyRemovesOurFile(): void
    {
        file_put_contents($this->dir . '/.maintenance', '<?php $upgrading = 1;');
        $this->pause()->end();
        $this->assertFileExists($this->dir . '/.maintenance');

        unlink($this->dir . '/.maintenance');
        $this->pause()->begin();
        $this->pause()->end();
        $this->assertFileDoesNotExist($this->dir . '/.maintenance');
    }

    public function testRefreshUpdatesTime(): void
    {
        $this->pause()->begin();
        $this->now += 300;

        $this->pause()->refresh();

        $this->assertStringContainsString('$upgrading = 1797761100;', (string) file_get_contents($this->dir . '/.maintenance'));
    }

    public function testRefreshKeepsTheKey(): void
    {
        $this->pause()->begin();
        $key = $this->pause()->key();
        $this->now += 300;

        $this->pause()->refresh();

        $this->assertSame($key, $this->pause()->key());
        $this->assertSame(0, $this->upgradingFor((string) $key));
    }

    public function testRefreshLeavesForeignFileAlone(): void
    {
        file_put_contents($this->dir . '/.maintenance', '<?php $upgrading = 1;');

        $this->pause()->refresh();

        $this->assertSame('<?php $upgrading = 1;', file_get_contents($this->dir . '/.maintenance'));
    }

    /**
     * Loads the .maintenance file the way WordPress does, with or without the key header, and returns its $upgrading.
     */
    private function upgradingFor(?string $key): int
    {
        $server = $_SERVER;
        if ($key !== null) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', SitePause::KEY_HEADER))] = $key;
        }

        try {
            $upgrading = null;
            require $this->dir . '/.maintenance';

            return $upgrading;
        } finally {
            $_SERVER = $server;
        }
    }

    /**
     * Returns a pause over the temp folder as ABSPATH.
     */
    private function pause(): SitePause
    {
        return new SitePause($this->dir . '/', fn (): int => $this->now);
    }
}
