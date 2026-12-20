<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\PartEncryptor;
use BitApps\FM\Backup\Encryption\PartFormat;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';
require_once __DIR__ . '/PartCipherFixture.php';

/**
 * Backup parts are encrypted in resumable steps into a file that decrypts to the same bytes.
 *
 * @internal
 *
 * @coversNothing
 */
final class PartEncryptorTest extends TestCase
{
    use BackupTempDir;
    use PartCipherFixture;

    private const MIB = 1048576;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->makeCipherKeys();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public static function sizes(): array
    {
        return [
            'one byte'          => [1],
            'just under 1 MiB'  => [self::MIB - 1],
            'exactly 1 MiB'     => [self::MIB],
            'exactly 3 MiB'     => [3 * self::MIB],
            'a bit over 3 MiB'  => [3 * self::MIB + 5],
            'just over 8 MiB'   => [8 * self::MIB + 1],
        ];
    }

    #[DataProvider('sizes')]
    public function testRoundTripBytesAreIdentical(int $size): void
    {
        $plain = $this->plainFile($this->dir . '/part.zip', $size);

        $out = $this->decryptFile($this->encryptFile($plain, $this->dir . '/part.zip.enc'), $this->dir . '/out.zip');

        $this->assertSame(sha1_file($plain), sha1_file($out));
    }

    #[DataProvider('sizes')]
    public function testOutputSizeMatchesEncryptedSize(int $size): void
    {
        $plain = $this->plainFile($this->dir . '/part.zip', $size);

        $this->assertSame(PartFormat::encryptedSize($size), filesize($this->encryptFile($plain, $this->dir . '/part.zip.enc')));
    }

    public function testFileStartsWithTheMagic(): void
    {
        $encrypted = $this->encryptFile($this->plainFile($this->dir . '/part.zip', 10), $this->dir . '/part.zip.enc');

        $this->assertSame(PartFormat::MAGIC, (string) file_get_contents($encrypted, false, null, 0, 8));
    }

    public function testStepsResumeFromState(): void
    {
        $plain = $this->plainFile($this->dir . '/part.zip', 3 * self::MIB + 5);
        $state = PartEncryptor::start($plain, $this->dir . '/steps.enc', $this->key, $this->box)->state();
        $steps = 0;
        do {
            $encryptor = PartEncryptor::fromState($state, $this->key, $this->box);
            $done      = $encryptor->step(0);
            $state     = $encryptor->state();
            ++$steps;
        } while (!$done);

        $this->assertGreaterThan(2, $steps);
        $this->assertSame(sha1_file($plain), sha1_file($this->decryptFile($this->dir . '/steps.enc', $this->dir . '/out.zip')));
    }

    public function testCrashBeforeStateSaveRepeatsTheStep(): void
    {
        $plain     = $this->plainFile($this->dir . '/part.zip', 3 * self::MIB + 5);
        $encryptor = PartEncryptor::start($plain, $this->dir . '/crash.enc', $this->key, $this->box);
        $encryptor->step(0);
        $saved = $encryptor->state();
        PartEncryptor::fromState($saved, $this->key, $this->box)->step(0);

        $resumed = PartEncryptor::fromState($saved, $this->key, $this->box);
        do {
            $done = $resumed->step(0);
        } while (!$done);

        $this->assertSame(PartFormat::encryptedSize(3 * self::MIB + 5), filesize($this->dir . '/crash.enc'));
        $this->assertSame(sha1_file($plain), sha1_file($this->decryptFile($this->dir . '/crash.enc', $this->dir . '/out.zip')));
    }

    public function testStateHoldsNoKeyOrPlainStream(): void
    {
        $encryptor = PartEncryptor::start($this->plainFile($this->dir . '/part.zip', 2 * self::MIB), $this->dir . '/part.zip.enc', $this->key, $this->box);
        $encryptor->step(0);
        $json = (string) json_encode($encryptor->state());

        $this->assertNotFalse(json_encode($encryptor->state()));
        $this->assertStringNotContainsString(bin2hex($this->key), bin2hex($json));
        $this->assertStringNotContainsString(base64_encode($this->key), $json);
        $this->assertStringStartsWith('v1:', $encryptor->state()['stream']);
    }
}
