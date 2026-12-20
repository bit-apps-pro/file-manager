<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\BackupKey;
use BitApps\FM\Backup\Encryption\KeyParams;
use BitApps\FM\Backup\Encryption\PartFormat;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';
require_once __DIR__ . '/PartCipherFixture.php';

/**
 * The standalone decrypt script opens an encrypted part without the plugin, exactly as a restore would.
 *
 * @internal
 *
 * @coversNothing
 */
final class DecryptScriptTest extends TestCase
{
    use BackupTempDir;
    use PartCipherFixture;

    private const SCRIPT = __DIR__ . '/../../../backend/tools/bfm-decrypt.php';

    private const PASSPHRASE = 'the test passphrase 1';

    private string $manifest;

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

    /**
     * Plain part sizes: not a chunk multiple, an exact chunk multiple, and empty.
     */
    public static function sizes(): array
    {
        return ['partial last chunk' => [3 * PartFormat::CHUNK + 5], 'exact chunk multiple' => [2 * PartFormat::CHUNK], 'empty' => [0]];
    }

    #[DataProvider('sizes')]
    public function testDecryptsAPartToTheSameZip(int $size): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, $size);

        [$code] = $this->runScript([$this->manifest, $part], self::PASSPHRASE . "\n");

        $this->assertSame(0, $code);
        $this->assertSame(sha1_file($this->dir . '/plain.zip'), sha1_file($this->dir . '/part.zip'));
    }

    public function testWrongPassphraseExits3AndWritesNothing(): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, PartFormat::CHUNK);

        [$code, , $error] = $this->runScript([$this->manifest, $part], "not the passphrase\n");

        $this->assertSame(3, $code);
        $this->assertStringContainsString('The passphrase is wrong.', $error);
        $this->assertFileDoesNotExist($this->dir . '/part.zip');
    }

    /**
     * Damage to an encrypted part: a flipped byte in its last chunk, and a cut on a chunk border.
     */
    public static function damage(): array
    {
        $flip = static function (string $bytes): string {
            $at = \strlen($bytes) - 20;

            return substr_replace($bytes, \chr(\ord($bytes[$at]) ^ 1), $at, 1);
        };
        $cut = static fn (string $bytes): string => substr($bytes, 0, PartFormat::HEAD_BYTES + 2 * PartFormat::SEALED_CHUNK);

        return ['flipped byte' => [$flip], 'cut on a chunk border' => [$cut]];
    }

    #[DataProvider('damage')]
    public function testDamagedPartExits4AndDeletesPartialOutput(callable $damage): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, 3 * PartFormat::CHUNK + 5);
        file_put_contents($part, $damage((string) file_get_contents($part)));

        [$code, , $error] = $this->runScript([$this->manifest, $part], self::PASSPHRASE . "\n");

        $this->assertSame(4, $code);
        $this->assertStringContainsString('is damaged', $error);
        $this->assertFileDoesNotExist($this->dir . '/part.zip');
    }

    public function testFailedWriteExits1AndDeletesPartialOutput(): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, 3 * PartFormat::CHUNK + 5);

        [$code, , $error] = $this->runScript([$this->manifest, $part], self::PASSPHRASE . "\n", '256M', 1024);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not be written', $error);
        $this->assertStringNotContainsString('Done', $error);
        $this->assertFileDoesNotExist($this->dir . '/part.zip');
    }

    public function testPassphraseIsUsedExactlyAsTyped(): void
    {
        $passphrase = '  pässwörd ✓ ok ';
        $part       = $this->encryptedPart($passphrase, 5);

        $this->assertSame(3, $this->runScript([$this->manifest, $part], trim($passphrase) . "\n")[0]);
        $this->assertSame(0, $this->runScript([$this->manifest, $part], $passphrase . "\n")[0]);
    }

    public function testOutputNameCanBeGiven(): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, 5);

        [$code] = $this->runScript([$this->manifest, $part, $this->dir . '/named.zip'], self::PASSPHRASE . "\n");

        $this->assertSame(0, $code);
        $this->assertSame(sha1_file($this->dir . '/plain.zip'), sha1_file($this->dir . '/named.zip'));
    }

    public function testExistingOutputIsNotOverwritten(): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, 5);
        file_put_contents($this->dir . '/part.zip', 'keep me');

        [$code] = $this->runScript([$this->manifest, $part], self::PASSPHRASE . "\n");

        $this->assertSame(1, $code);
        $this->assertSame('keep me', file_get_contents($this->dir . '/part.zip'));
    }

    public function testMissingArgumentsExit1(): void
    {
        [$code, , $error] = $this->runScript([], '');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: php bfm-decrypt.php manifest.json part.zip.enc [out.zip]', $error);
    }

    public function testPlainManifestExits4(): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, 5);
        file_put_contents($this->manifest, json_encode(['format' => 1, 'encrypted' => false]));

        [$code, , $error] = $this->runScript([$this->manifest, $part], self::PASSPHRASE . "\n");

        $this->assertSame(4, $code);
        $this->assertStringContainsString('not the manifest of an encrypted backup', $error);
    }

    public function testLowMemoryLimitExits5(): void
    {
        $part = $this->encryptedPart(self::PASSPHRASE, 5);

        [$code, , $error] = $this->runScript([$this->manifest, $part], self::PASSPHRASE . "\n", '16M');

        $this->assertSame(5, $code);
        $this->assertStringContainsString('php -d memory_limit=64M', $error);
        $this->assertFileDoesNotExist($this->dir . '/part.zip');
    }

    public function testRefusesToRunOutsideTheCommandLine(): void
    {
        $docRoot = $this->dir . '/web';
        mkdir($docRoot);
        copy(self::SCRIPT, $docRoot . '/bfm-decrypt.php');
        [$server, $port] = $this->startWebServer($docRoot);

        try {
            $body   = (string) file_get_contents('http://127.0.0.1:' . $port . '/bfm-decrypt.php?x=1', false, stream_context_create(['http' => ['ignore_errors' => true]]));
            $status = $http_response_header[0] ?? '';
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $this->assertStringContainsString(' 200 ', $status . ' ');
        $this->assertSame('', $body);
    }

    public function testScriptIsPhp72Compatible(): void
    {
        exec(escapeshellarg(__DIR__ . '/../../../vendor/bin/phpcs') . ' -q --standard=PHPCompatibilityWP --runtime-set testVersion 7.2- ' . escapeshellarg(self::SCRIPT), $output, $code);

        $this->assertSame(0, $code, implode("\n", $output));
    }

    /**
     * Encrypts a plain part of the given size with a key from the passphrase, writes its manifest and returns the encrypted path.
     */
    private function encryptedPart(string $passphrase, int $size): string
    {
        $params         = KeyParams::create();
        $this->key      = BackupKey::derive($passphrase, $params);
        $this->box      = new SecretBox('test-salt');
        $params         = $params->withKeyCheck(BackupKey::check($this->key));
        $this->manifest = $this->dir . '/manifest.json';
        file_put_contents($this->manifest, json_encode(['format' => 2, 'encrypted' => true, 'encryption' => $params->toArray()]));

        return $this->encryptFile($this->plainFile($this->dir . '/plain.zip', $size), $this->dir . '/part.zip.enc');
    }

    /**
     * Runs the script with the arguments and STDIN text, optionally with a file size limit in 512-byte blocks that fails writes like a full disk; returns its exit code, output and error output.
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private function runScript(array $arguments, string $input, string $memoryLimit = '256M', ?int $fileBlocks = null): array
    {
        $command = array_merge([PHP_BINARY, '-d', 'memory_limit=' . $memoryLimit, self::SCRIPT], $arguments);
        if ($fileBlocks !== null) {
            $command = array_merge(['sh', '-c', 'trap "" XFSZ; ulimit -f ' . $fileBlocks . '; exec "$@"', 'sh'], $command);
        }

        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $error  = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $error];
    }

    /**
     * Starts PHP's built-in web server on a free port in the folder and returns the process and the port.
     *
     * @return array{0: resource, 1: int}
     */
    private function startWebServer(string $docRoot): array
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docRoot], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($try = 0; $try < 50 && !@fsockopen('127.0.0.1', $port); ++$try) {
            usleep(100000);
        }

        return [$server, $port];
    }
}
