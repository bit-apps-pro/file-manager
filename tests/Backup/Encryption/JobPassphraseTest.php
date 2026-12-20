<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\JobPassphrase;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';

/**
 * A job's own passphrase copy is sealed in its work folder and read back exactly.
 *
 * @internal
 *
 * @coversNothing
 */
final class JobPassphraseTest extends TestCase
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

    public function testSealsAndOpensTheJobCopy(): void
    {
        JobPassphrase::seal($this->dir, ' job pässphrase 1 ', new SecretBox('salt'));

        $this->assertSame(' job pässphrase 1 ', JobPassphrase::open($this->dir, new SecretBox('salt')));
        $this->assertStringNotContainsString('job', (string) file_get_contents($this->dir . '/' . JobPassphrase::FILE));
        $this->assertSame('0600', substr(\sprintf('%o', fileperms($this->dir . '/' . JobPassphrase::FILE)), -4));
    }

    public function testMissingCopyIsUnreadable(): void
    {
        $this->expectException(SecretUnreadable::class);

        JobPassphrase::open($this->dir, new SecretBox('salt'));
    }
}
