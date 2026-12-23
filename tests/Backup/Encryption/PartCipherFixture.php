<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\PartDecryptor;
use BitApps\FM\Backup\Encryption\PartEncryptor;
use BitApps\FM\Backup\Encryption\PartFormat;
use BitApps\FM\Drive\Secret\SecretBox;

/**
 * Encrypts and decrypts whole test files with the part cipher, the way a backup and a restore would.
 */
trait PartCipherFixture
{
    private string $key;

    private SecretBox $box;

    /**
     * Makes a random key and a sealing box for the test.
     */
    private function makeCipherKeys(): void
    {
        $this->key = random_bytes(32);
        $this->box = new SecretBox('test-salt');
    }

    /**
     * Returns the encrypted file size of a plain file: the head, the plain bytes, and one tag per chunk (an empty file has one empty final chunk).
     */
    private static function encryptedSize(int $plainSize): int
    {
        $chunks = max(1, intdiv($plainSize + PartFormat::CHUNK - 1, PartFormat::CHUNK));

        return PartFormat::HEAD_BYTES + $plainSize + $chunks * SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
    }

    /**
     * Writes a file of the given size with varied bytes and returns its path.
     */
    private function plainFile(string $path, int $size): string
    {
        $handle = fopen($path, 'wb');
        for ($written = 0; $written < $size; $written += 65536) {
            fwrite($handle, substr(str_repeat(hash('sha256', (string) $written, true), 2048), 0, min(65536, $size - $written)));
        }

        fclose($handle);

        return $path;
    }

    /**
     * Encrypts a file in one long step and returns the encrypted path.
     */
    private function encryptFile(string $plain, string $encrypted): string
    {
        $encryptor = PartEncryptor::start($plain, $encrypted, $this->key, $this->box);
        do {
            $done = $encryptor->step(hrtime(true) + 60 * 1000000000);
        } while (!$done);

        return $encrypted;
    }

    /**
     * Decrypts a whole encrypted file range by range into $out and returns the path; throws PartDecryptError when damaged.
     */
    private function decryptFile(string $encrypted, string $out, ?string $key = null): string
    {
        $decryptor = PartDecryptor::start($key ?? $this->key, $this->box);
        $size      = filesize($encrypted);
        $input     = fopen($encrypted, 'rb');
        $output    = fopen($out, 'wb');
        $rangeFile = $out . '.range';

        try {
            for ($offset = 0; $offset < $size; $offset += $length) {
                $length = $decryptor->nextRangeLength($offset, $size);
                file_put_contents($rangeFile, stream_get_contents($input, $length, $offset));
                $decryptor->decryptRange($rangeFile, $output);
            }

            $decryptor->assertFinished();
        } finally {
            fclose($input);
            fclose($output);
            @unlink($rangeFile);
        }

        return $out;
    }
}
