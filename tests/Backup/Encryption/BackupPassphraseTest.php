<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\BackupEncryption;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Drive\Secret\SecretBox;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * The saved backup passphrase is sealed, kept exactly as typed, and reports when it cannot be read.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupPassphraseTest extends TestCase
{
    private const SALT = 'site-salt-A';

    private array $stored = [];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        $this->stored = [];
        WP_Mock::userFunction('get_option')->andReturnUsing(fn (string $name, $default = false) => $this->stored[$name] ?? $default);
        WP_Mock::userFunction('update_option')->andReturnUsing(function (string $name, $value, $autoload = null): bool {
            $this->assertFalse($autoload);
            $this->stored[$name] = $value;

            return true;
        });
        WP_Mock::userFunction('delete_option')->andReturnUsing(function (string $name): bool {
            unset($this->stored[$name]);

            return true;
        });
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testSetKeepsThePassphraseExactlyAsTyped(): void
    {
        $this->passphrase()->set('  Pass phrase 12 ');

        $this->assertSame('  Pass phrase 12 ', $this->passphrase()->read());
        $this->assertSame(BackupPassphrase::STATUS_SET, $this->passphrase()->status());
    }

    public function testRefusesShortPassphrase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(BackupEncryption::TOO_SHORT);

        $this->passphrase()->set('elevenchars');
    }

    public function testCountsCharactersNotBytes(): void
    {
        $this->passphrase()->set('ääääääääääää');

        $this->assertSame('ääääääääääää', $this->passphrase()->read());
    }

    public function testRefusesOverlongPassphrase(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->passphrase()->set(str_repeat('a', 1025));
    }

    public function testStoresOnlySealedText(): void
    {
        $this->passphrase()->set('a secret passphrase');

        $this->assertStringNotContainsString('secret', (string) $this->stored[BackupPassphrase::OPTION]);
    }

    public function testStatusIsNoneWhenNothingIsSaved(): void
    {
        $this->assertNull($this->passphrase()->read());
        $this->assertSame(BackupPassphrase::STATUS_NONE, $this->passphrase()->status());
    }

    public function testStatusIsUnreadableAfterTheSaltChanges(): void
    {
        $this->passphrase()->set('a secret passphrase');

        $this->assertSame(BackupPassphrase::STATUS_UNREADABLE, (new BackupPassphrase(new SecretBox('site-salt-B')))->status());
    }

    public function testRemoveDeletesTheOption(): void
    {
        $this->passphrase()->set('a secret passphrase');

        $this->passphrase()->remove();

        $this->assertArrayNotHasKey(BackupPassphrase::OPTION, $this->stored);
    }

    /**
     * Returns the passphrase store over the test salt.
     */
    private function passphrase(): BackupPassphrase
    {
        return new BackupPassphrase(new SecretBox(self::SALT));
    }
}
