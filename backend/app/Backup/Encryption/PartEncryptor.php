<?php

namespace BitApps\FM\Backup\Encryption;

use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Providers\FileManager\Zip\FileOps;

\defined('ABSPATH') || exit();

/**
 * Encrypts one finished part file into the PartFormat layout in steps that resume from state(); the stream state is kept sealed.
 */
final class PartEncryptor
{
    private array $state;

    private string $key;

    private SecretBox $box;

    /**
     * Keeps the state, the key and the box that seals the stream state.
     */
    private function __construct(array $state, string $key, SecretBox $box)
    {
        $this->state = $state;
        $this->key   = $key;
        $this->box   = $box;
    }

    /**
     * Starts encrypting a plain file into an encrypted file.
     */
    public static function start(string $plainFile, string $encryptedFile, string $key, SecretBox $box): self
    {
        clearstatcache(true, $plainFile);

        return new self(['plain' => $plainFile, 'encrypted' => $encryptedFile, 'size' => (int) filesize($plainFile), 'read' => 0, 'written' => 0, 'index' => 0, 'stream' => null, 'done' => false], $key, $box);
    }

    /**
     * Continues from state().
     */
    public static function fromState(array $state, string $key, SecretBox $box): self
    {
        return new self($state, $key, $box);
    }

    /**
     * Encrypts chunks until the deadline (at least one); true once the final chunk is written.
     */
    public function step(int $deadlineNs): bool
    {
        $out = FileOps::open($this->state['encrypted'], 'cb');
        $in  = FileOps::open($this->state['plain'], 'rb');

        try {
            FileOps::truncate($out, $this->state['written']);
            FileOps::seek($out, $this->state['written']);
            FileOps::seek($in, $this->state['read']);
            $stream = $this->state['stream'] === null ? $this->writeHead($out) : $this->box->openString($this->state['stream']);
            do {
                $this->pushChunk($in, $out, $stream);
            } while (!$this->state['done'] && hrtime(true) < $deadlineNs);

            $this->state['stream'] = $this->box->sealString($stream);
            sodium_memzero($stream);
        } finally {
            FileOps::close($in);
            FileOps::close($out);
        }

        return $this->state['done'];
    }

    /**
     * Returns the state to keep between requests; it holds no key and no plain stream state.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Writes the magic and a new secretstream header, and returns the new stream state.
     *
     * @param resource $out
     */
    private function writeHead($out): string
    {
        [$stream, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key);
        FileOps::write($out, PartFormat::MAGIC . $header);
        $this->state['written'] = PartFormat::HEAD_BYTES;

        return $stream;
    }

    /**
     * Encrypts the next chunk, tagging it final when it reaches the end of the plain file.
     *
     * @param resource $in
     * @param resource $out
     */
    private function pushChunk($in, $out, string &$stream): void
    {
        $length = min(PartFormat::CHUNK, $this->state['size'] - $this->state['read']);
        $plain  = $length > 0 ? FileOps::readExactly($in, $length) : '';
        $final  = $this->state['read'] + $length >= $this->state['size'];
        $tag    = $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($stream, $plain, PartFormat::additionalData($this->state['index']), $tag);
        FileOps::write($out, $sealed);
        $this->state['read']    += $length;
        $this->state['written'] += \strlen($sealed);
        ++$this->state['index'];
        $this->state['done'] = $final;
    }
}
