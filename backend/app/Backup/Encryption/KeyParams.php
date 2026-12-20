<?php

namespace BitApps\FM\Backup\Encryption;

use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * The key settings of one encrypted backup (salt, Argon2id limits, key check), as kept in its manifest.
 */
final class KeyParams
{
    public const SCHEME = 'secretstream-xchacha20poly1305';

    public const KDF = 'argon2id13';

    public const CHUNK = 1048576;

    public const OPS = 3;

    public const MEM = 33554432;

    public const MIN_OPS = 1;

    public const MAX_OPS = 10;

    public const MIN_MEM = 8388608;

    public const MAX_MEM = 67108864;

    public const SALT_BYTES = 16;

    public const KEY_CHECK_BYTES = 32;

    private const DAMAGED = 'The backup manifest is damaged.';

    private string $salt;

    private int $ops;

    private int $mem;

    private string $keyCheck;

    /**
     * Keeps checked values.
     */
    private function __construct(string $salt, int $ops, int $mem, string $keyCheck)
    {
        $this->salt     = $salt;
        $this->ops      = $ops;
        $this->mem      = $mem;
        $this->keyCheck = $keyCheck;
    }

    /**
     * Returns new settings with a random salt and the current limits, without a key check yet.
     */
    public static function create(): self
    {
        return new self(random_bytes(self::SALT_BYTES), self::OPS, self::MEM, '');
    }

    /**
     * Reads the manifest's encryption block, or throws InvalidArgumentException when any value is not allowed.
     */
    public static function fromArray(array $block): self
    {
        $salt     = self::decoded($block['salt'] ?? null, self::SALT_BYTES);
        $keyCheck = self::decoded($block['keyCheck'] ?? null, self::KEY_CHECK_BYTES);
        $valid    = ($block['scheme'] ?? null) === self::SCHEME
            && ($block['kdf'] ?? null)         === self::KDF
            && ($block['chunk'] ?? null)       === self::CHUNK
            && self::inRange($block['ops'] ?? null, self::MIN_OPS, self::MAX_OPS)
            && self::inRange($block['mem'] ?? null, self::MIN_MEM, self::MAX_MEM);
        if (!$valid) {
            throw new InvalidArgumentException(self::DAMAGED);
        }

        return new self($salt, $block['ops'], $block['mem'], $keyCheck);
    }

    /**
     * Returns a copy that carries the key check of the key made with these settings.
     */
    public function withKeyCheck(string $keyCheck): self
    {
        return new self($this->salt, $this->ops, $this->mem, $keyCheck);
    }

    /**
     * Returns the raw salt.
     */
    public function salt(): string
    {
        return $this->salt;
    }

    /**
     * Returns the Argon2id ops limit.
     */
    public function ops(): int
    {
        return $this->ops;
    }

    /**
     * Returns the Argon2id memory limit in bytes.
     */
    public function mem(): int
    {
        return $this->mem;
    }

    /**
     * Returns the raw key check.
     */
    public function keyCheck(): string
    {
        return $this->keyCheck;
    }

    /**
     * Returns the manifest's encryption block.
     */
    public function toArray(): array
    {
        return [
            'scheme'   => self::SCHEME,
            'chunk'    => self::CHUNK,
            'kdf'      => self::KDF,
            'salt'     => base64_encode($this->salt),
            'ops'      => $this->ops,
            'mem'      => $this->mem,
            'keyCheck' => base64_encode($this->keyCheck),
        ];
    }

    /**
     * Returns base64-decoded bytes of exactly the given length, or throws InvalidArgumentException.
     *
     * @param mixed $value
     */
    private static function decoded($value, int $bytes): string
    {
        $raw = \is_string($value) ? base64_decode($value, true) : false;
        if (!\is_string($raw) || \strlen($raw) !== $bytes) {
            throw new InvalidArgumentException(self::DAMAGED);
        }

        return $raw;
    }

    /**
     * Tells whether a value is an integer within the limits.
     *
     * @param mixed $value
     */
    private static function inRange($value, int $min, int $max): bool
    {
        return \is_int($value) && $value >= $min && $value <= $max;
    }
}
