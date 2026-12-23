<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\BackupKey;
use BitApps\FM\Backup\Encryption\KeyParams;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';

/**
 * A job's own key is sealed in its work folder and read back exactly, so later steps skip the slow key derivation.
 *
 * @internal
 *
 * @coversNothing
 */
final class PartKeyTest extends TestCase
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

    public function testSavedJobKeyOpensAsTheSameKey(): void
    {
        $key = new PartKey(str_repeat('k', BackupKey::BYTES), new SecretBox('salt'));

        $key->saveTo($this->dir);

        $this->assertSame($key->check(), PartKey::forJob($this->dir, new SecretBox('salt'))->check());
        $this->assertStringNotContainsString('kkkk', (string) file_get_contents($this->dir . '/' . PartKey::JOB_FILE));
        $this->assertSame('0600', substr(\sprintf('%o', fileperms($this->dir . '/' . PartKey::JOB_FILE)), -4));
    }

    public function testCheckIsTheKeyCheckOfThePassphrase(): void
    {
        $params = KeyParams::create();

        $key = PartKey::forPassphrase(' job pässphrase 1 ', $params, new SecretBox('salt'));

        $this->assertSame(BackupKey::check(BackupKey::derive(' job pässphrase 1 ', $params)), $key->check());
    }

    public function testMissingJobKeyIsUnreadable(): void
    {
        $this->expectException(SecretUnreadable::class);

        PartKey::forJob($this->dir, new SecretBox('salt'));
    }
}
