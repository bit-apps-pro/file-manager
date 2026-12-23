<?php

namespace BitApps\FM\Backup;

use BitApps\FM\Backup\Encryption\KeyParams;
use InvalidArgumentException;
use JsonException;

\defined('ABSPATH') || exit();

/**
 * The backup's manifest.json: what it holds and the checksum of every part; uploaded last, so a backup without it is incomplete.
 *
 * A manifest read from a drive is untrusted (anyone with access to the bucket can change it), so fromJson() checks it first.
 */
final class Manifest
{
    public const FORMAT = 1;

    public const FORMAT_ENCRYPTED = 2;

    public const NEWEST_FORMAT = self::FORMAT_ENCRYPTED;

    public const MAX_WARNINGS = 200;

    private const SHA256_PATTERN = '/^[a-f0-9]{64}\z/';

    private const JSON_DEPTH = 8;

    private array $data;

    /**
     * Keeps checked data.
     */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Builds a manifest of the current format from the backup's facts; warnings are capped, their count kept.
     */
    public static function build(array $fields): self
    {
        $warnings             = \array_slice(array_values($fields['warnings'] ?? []), 0, self::MAX_WARNINGS);
        $encrypted            = isset($fields['encryption']);
        $data                 = ['format' => $encrypted ? self::FORMAT_ENCRYPTED : self::FORMAT, 'encrypted' => $encrypted] + $fields;
        $data['warnings']     = $warnings;
        $data['warningCount'] = max((int) ($fields['warningCount'] ?? 0), \count($warnings));

        return new self(self::checked($data));
    }

    /**
     * Reads a manifest, or throws InvalidArgumentException when it is broken or names files outside its backup; a newer format still reads.
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The backup manifest is damaged.', 0, $e);
        }

        if (!\is_array($data) || self::isList($data)) {
            throw new InvalidArgumentException('The backup manifest is damaged.');
        }

        return new self(self::checked($data));
    }

    /**
     * Returns a copy that carries the signature of its own fields.
     */
    public function signedWith(ManifestSignature $signature): self
    {
        return new self(['signature' => $signature->sign($this->data)] + $this->data);
    }

    /**
     * Returns the manifest as JSON.
     */
    public function toJson(): string
    {
        return json_encode($this->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    /**
     * Returns the manifest data.
     */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * Tells whether the backup parts are encrypted.
     */
    public function isEncrypted(): bool
    {
        return $this->data['encrypted'] ?? false;
    }

    /**
     * Returns the key settings of an encrypted backup, or null for a plain one.
     */
    public function keyParams(): ?KeyParams
    {
        return $this->isEncrypted() ? KeyParams::fromArray($this->data['encryption']) : null;
    }

    /**
     * Returns the backup ID.
     */
    public function id(): string
    {
        return $this->data['id'];
    }

    /**
     * Returns the backup format version.
     */
    public function format(): int
    {
        return $this->data['format'];
    }

    /**
     * Returns the creation time (ISO 8601, UTC).
     */
    public function createdAt(): string
    {
        return (string) ($this->data['createdAt'] ?? '');
    }

    /**
     * Returns the parts: file, source, size and SHA-256 each.
     *
     * @return array<int, array{file: string, source: string, size: int, sha256: string}>
     */
    public function parts(): array
    {
        return $this->data['parts'];
    }

    /**
     * Returns the sum of the part sizes.
     */
    public function totalSize(): int
    {
        return (int) array_sum(array_column($this->data['parts'], 'size'));
    }

    /**
     * Returns what the backup holds: database, files.
     *
     * @return array<string, bool>
     */
    public function contents(): array
    {
        return array_map('boolval', (array) ($this->data['contents'] ?? []));
    }

    /**
     * Returns the sum of the parts' unpacked sizes, or null when a part does not record it.
     */
    public function rawBytes(): ?int
    {
        $sizes = array_column($this->data['parts'], 'rawBytes');

        return \count($sizes) === \count($this->data['parts']) ? (int) array_sum($sizes) : null;
    }

    /**
     * Returns the hex signature, or '' for an unsigned manifest.
     */
    public function signature(): string
    {
        return (string) ($this->data['signature'] ?? '');
    }

    /**
     * Returns the URL of the site the backup was made on.
     */
    public function siteUrl(): string
    {
        return (string) ($this->data['siteUrl'] ?? '');
    }

    /**
     * Returns the database table prefix of the backed-up site.
     */
    public function tablePrefix(): string
    {
        return (string) ($this->data['tablePrefix'] ?? '');
    }

    /**
     * Returns the WordPress version of the backed-up site.
     */
    public function wordpressVersion(): string
    {
        return (string) ($this->data['wordpress'] ?? '');
    }

    /**
     * Returns the backed-up tables and views: name, type and row count each.
     *
     * @return array<int, array{name: string, type: string, rows: int}>
     */
    public function tables(): array
    {
        return (array) ($this->data['tables'] ?? []);
    }

    /**
     * Returns the number of warnings.
     */
    public function warningCount(): int
    {
        return (int) ($this->data['warningCount'] ?? 0);
    }

    /**
     * Returns the data after checking the fields every reader relies on.
     */
    private static function checked(array $data): array
    {
        if (!\is_int($data['format'] ?? null) || $data['format'] < 1) {
            throw new InvalidArgumentException('The backup manifest has no valid format.');
        }

        BackupId::assertValid((string) ($data['id'] ?? ''));
        if (isset($data['signature']) && (!\is_string($data['signature']) || preg_match(self::SHA256_PATTERN, $data['signature']) !== 1)) {
            throw new InvalidArgumentException('The backup manifest has no valid signature.');
        }

        if (!\is_array($data['parts'] ?? null) || !self::isList($data['parts'])) {
            throw new InvalidArgumentException('The backup manifest has no valid part list.');
        }

        foreach ($data['parts'] as $part) {
            self::checkPart($part);
        }

        self::checkEncryption($data);

        return $data;
    }

    /**
     * Tells whether an array is a list (keys 0, 1, 2, …); array_is_list() needs PHP 8.1.
     */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, \count($value) - 1);
    }

    /**
     * Throws InvalidArgumentException unless the encrypted flag, the encryption block and the part names agree.
     */
    private static function checkEncryption(array $data): void
    {
        $encrypted = $data['encrypted'] ?? false;
        if (!\is_bool($encrypted) || $encrypted !== \array_key_exists('encryption', $data)) {
            throw new InvalidArgumentException('The backup manifest is damaged.');
        }

        if ($encrypted) {
            KeyParams::fromArray(\is_array($data['encryption']) ? $data['encryption'] : []);
        }

        foreach ($data['parts'] as $part) {
            if (BackupPaths::isEncryptedPart($part['file']) !== $encrypted) {
                throw new InvalidArgumentException('The backup manifest is damaged.');
            }
        }
    }

    /**
     * Throws unless a part entry names a part file of this backup with a size, a SHA-256 and, when present, a valid unpacked size.
     *
     * @param mixed $part
     */
    private static function checkPart($part): void
    {
        $valid = \is_array($part)
            && \is_string($part['file'] ?? null) && BackupPaths::isPartName($part['file'])
            && \in_array($part['source'] ?? null, BackupPaths::SOURCES, true)
            && \is_int($part['size'] ?? null) && $part['size'] >= 0
            && \is_string($part['sha256'] ?? null) && preg_match(self::SHA256_PATTERN, $part['sha256']) === 1
            && (!\array_key_exists('rawBytes', $part) || (\is_int($part['rawBytes']) && $part['rawBytes'] >= 0));
        if (!$valid) {
            throw new InvalidArgumentException('The backup manifest names a part that is not valid.');
        }
    }
}
