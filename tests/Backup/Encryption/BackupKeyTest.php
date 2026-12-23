<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\BackupKey;
use BitApps\FM\Backup\Encryption\KeyParams;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Backup keys come from the passphrase exactly as typed, and the manifest's key settings are checked as untrusted input.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupKeyTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testSamePassphraseAndSaltGiveTheSameKey(): void
    {
        $params = KeyParams::create();
        $read   = KeyParams::fromArray($params->withKeyCheck(BackupKey::check(BackupKey::derive('secret phrase 1', $params)))->toArray());

        $this->assertSame(BackupKey::derive('secret phrase 1', $params), BackupKey::derive('secret phrase 1', $read));
        $this->assertSame(32, \strlen(BackupKey::derive('secret phrase 1', $params)));
    }

    public function testAnotherSaltGivesAnotherKey(): void
    {
        $this->assertNotSame(BackupKey::derive('secret phrase 1', KeyParams::create()), BackupKey::derive('secret phrase 1', KeyParams::create()));
    }

    public function testPassphraseIsNotTrimmed(): void
    {
        $params = KeyParams::create();

        $this->assertNotSame(BackupKey::derive(' secret phrase 1 ', $params), BackupKey::derive('secret phrase 1', $params));
    }

    public function testFitsTellsARightFromAWrongPassphrase(): void
    {
        $params = KeyParams::create();
        $params = $params->withKeyCheck(BackupKey::check(BackupKey::derive('  pässwörd ✓ ok ', $params)));

        $this->assertTrue(BackupKey::fits('  pässwörd ✓ ok ', $params));
        $this->assertFalse(BackupKey::fits('pässwörd ✓ ok', $params));
    }

    public function testToArrayHoldsTheManifestBlock(): void
    {
        $block = KeyParams::create()->withKeyCheck(str_repeat('k', 32))->toArray();

        $this->assertSame(['scheme', 'chunk', 'kdf', 'salt', 'ops', 'mem', 'keyCheck'], array_keys($block));
        $this->assertSame('secretstream-xchacha20poly1305', $block['scheme']);
        $this->assertSame(1048576, $block['chunk']);
        $this->assertSame('argon2id13', $block['kdf']);
        $this->assertSame(3, $block['ops']);
        $this->assertSame(33554432, $block['mem']);
        $this->assertSame(16, \strlen(base64_decode($block['salt'], true)));
    }

    public static function badBlocks(): array
    {
        return [
            'ops 0'          => [['ops' => 0]],
            'ops 11'         => [['ops' => 11]],
            'ops as text'    => [['ops' => '3']],
            'mem 1 MiB'      => [['mem' => 1048576]],
            'mem 128 MiB'    => [['mem' => 134217728]],
            'salt 15 bytes'  => [['salt' => base64_encode(str_repeat('s', 15))]],
            'salt not b64'   => [['salt' => '***']],
            'unknown scheme' => [['scheme' => 'aes']],
            'unknown kdf'    => [['kdf' => 'pbkdf2']],
            'chunk 2 MiB'    => [['chunk' => 2097152]],
            'check 31 bytes' => [['keyCheck' => base64_encode(str_repeat('k', 31))]],
            'no check'       => [['keyCheck' => null]],
        ];
    }

    #[DataProvider('badBlocks')]
    public function testFromArrayRefusesOutOfRangeValues(array $change): void
    {
        $block = array_merge(KeyParams::create()->withKeyCheck(str_repeat('k', 32))->toArray(), $change);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The backup manifest is damaged.');

        KeyParams::fromArray($block);
    }
}
