<?php

namespace BitApps\FM\Backup\Encryption;

use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Providers\FileManager\Zip\FileOps;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

/**
 * Decrypts an encrypted part range by range (ranges cut on chunk borders) into a plain stream; resumes from state().
 */
final class PartDecryptor
{
    public const NOT_A_PART = 'the file does not start like an encrypted backup part';

    public const BAD_PIECE = 'a piece does not decrypt';

    public const DATA_AFTER_END = 'there is data after the end';

    public const ENDS_EARLY = 'the file ends too early';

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
     * Starts decrypting a part from its first byte.
     */
    public static function start(string $key, SecretBox $box): self
    {
        return new self(['index' => 0, 'written' => 0, 'stream' => null, 'finished' => false], $key, $box);
    }

    /**
     * Continues from state().
     */
    public static function fromState(array $state, string $key, SecretBox $box): self
    {
        return new self($state, $key, $box);
    }

    /**
     * Returns the length of the range that starts at $offset: the head plus RANGE_CHUNKS chunks first, then RANGE_CHUNKS chunks, never past $size.
     */
    public function nextRangeLength(int $offset, int $size): int
    {
        $length = PartFormat::RANGE_CHUNKS * PartFormat::SEALED_CHUNK + ($offset === 0 ? PartFormat::HEAD_BYTES : 0);

        return max(0, min($length, $size - $offset));
    }

    /**
     * Decrypts one downloaded range and appends the plain text to $out, or throws PartDecryptError.
     *
     * @param resource $out
     */
    public function decryptRange(string $rangeFile, $out): void
    {
        $in = FileOps::open($rangeFile, 'rb');

        try {
            $stream = $this->state['stream'] === null ? $this->readHead($in) : $this->box->openString($this->state['stream']);
            while (($sealed = self::readUpTo($in, PartFormat::SEALED_CHUNK)) !== '') {
                $this->pullChunk($sealed, $out, $stream);
            }

            $this->state['stream'] = $this->box->sealString($stream);
            sodium_memzero($stream);
        } finally {
            FileOps::close($in);
        }
    }

    /**
     * Throws PartDecryptError unless the final chunk was read.
     */
    public function assertFinished(): void
    {
        if (!$this->state['finished']) {
            throw new PartDecryptError(self::ENDS_EARLY);
        }
    }

    /**
     * Returns the plain bytes written so far.
     */
    public function written(): int
    {
        return $this->state['written'];
    }

    /**
     * Returns the state to keep between requests; it holds no key and no plain stream state.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Reads the magic and the secretstream header, and returns the new stream state.
     *
     * @param resource $in
     */
    private function readHead($in): string
    {
        $head = self::readUpTo($in, PartFormat::HEAD_BYTES);
        if (\strlen($head) !== PartFormat::HEAD_BYTES || strpos($head, PartFormat::MAGIC) !== 0) {
            throw new PartDecryptError(self::NOT_A_PART);
        }

        return sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, \strlen(PartFormat::MAGIC)), $this->key);
    }

    /**
     * Decrypts one chunk bound to its index and writes it; data after the final chunk or a chunk that fails is a PartDecryptError.
     *
     * @param resource $out
     */
    private function pullChunk(string $sealed, $out, string &$stream): void
    {
        if ($this->state['finished']) {
            throw new PartDecryptError(self::DATA_AFTER_END);
        }

        $result = sodium_crypto_secretstream_xchacha20poly1305_pull($stream, $sealed, PartFormat::additionalData($this->state['index']));
        if ($result === false) {
            throw new PartDecryptError(self::BAD_PIECE);
        }

        [$plain, $tag] = $result;
        FileOps::write($out, $plain);
        $this->state['written'] += \strlen($plain);
        ++$this->state['index'];
        $this->state['finished'] = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
    }

    /**
     * Reads up to $length bytes, fewer only at the end of the file.
     *
     * @param resource $in
     */
    private static function readUpTo($in, int $length): string
    {
        $data = '';
        while (\strlen($data) < $length && !feof($in)) {
            $part = fread($in, $length - \strlen($data));
            if ($part === false || $part === '') {
                break;
            }

            $data .= $part;
        }

        return $data;
    }
}
