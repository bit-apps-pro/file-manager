<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\Encryption\PartDecryptError;
use BitApps\FM\Backup\Encryption\PartDecryptor;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\HashState;
use HashContext;
use LogicException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() lets other code change the path and hides a failure before WordPress 6.7.

/**
 * Downloads one backup part in ranges over many short steps and checks its SHA-256 against the manifest; an encrypted part is decrypted range by range, so only the plain zip is kept.
 *
 * The caller builds both paths from checked parts; this class never builds a path.
 */
final class PartFetch
{
    public const CHUNK = 8 * 1048576;

    private const HASH_ALGORITHM = 'sha256';

    private const RANGE_SUFFIX = '.range';

    private array $state;

    /**
     * Keeps the state.
     */
    private function __construct(array $state)
    {
        $this->state = $state;
    }

    /**
     * Starts the download of a part of a known size and SHA-256 (both of the file as stored on the drive).
     */
    public static function start(string $remotePath, string $localFile, int $size, string $sha256, bool $encrypted = false): self
    {
        return new self([
            'remote'    => $remotePath,
            'local'     => $localFile,
            'size'      => $size,
            'sha256'    => $sha256,
            'offset'    => 0,
            'hash'      => null,
            'encrypted' => $encrypted,
            'decrypt'   => null,
        ]);
    }

    /**
     * Continues a download from state().
     */
    public static function fromState(array $state): self
    {
        return new self($state);
    }

    /**
     * Downloads ranges until the deadline (at least one); true when the whole part is here and its SHA-256 matches, DamagedPart when it does not or an encrypted part does not decrypt.
     */
    public function step(Storage $storage, int $deadlineNs, ?PartKey $key = null): bool
    {
        $decryptor = $this->decryptor($key);
        $handle    = FileOps::open($this->state['local'], 'cb');

        try {
            $kept = $decryptor === null ? $this->state['offset'] : $decryptor->written();
            FileOps::truncate($handle, $kept);
            FileOps::seek($handle, $kept);
            $hash = $this->hash();
            do {
                $this->appendRange($storage, $handle, $hash, $decryptor);
            } while ($this->state['offset'] < $this->state['size'] && hrtime(true) < $deadlineNs);
        } catch (PartDecryptError $error) {
            throw DamagedPart::in($this->state['remote'], $error->getMessage());
        } finally {
            FileOps::close($handle);
        }

        if ($this->state['offset'] < $this->state['size']) {
            $this->state['hash']    = HashState::export($hash);
            $this->state['decrypt'] = $decryptor === null ? null : $decryptor->state();

            return false;
        }

        $this->assertWhole($hash, $decryptor);

        return true;
    }

    /**
     * Returns the state to keep between requests.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Returns the bytes downloaded so far.
     */
    public function bytesDone(): int
    {
        return $this->state['offset'];
    }

    /**
     * Returns the decryptor of an encrypted part, new or resumed from the state, or null for a plain part.
     */
    private function decryptor(?PartKey $key): ?PartDecryptor
    {
        if (empty($this->state['encrypted'])) {
            return null;
        }

        if ($key === null) {
            throw new LogicException('An encrypted backup part needs its key.');
        }

        return $this->state['decrypt'] === null ? $key->decryptor() : $key->resumeDecryptor($this->state['decrypt']);
    }

    /**
     * Throws DamagedPart unless the whole stored file matches its SHA-256 and an encrypted part reached its final piece.
     */
    private function assertWhole(HashContext $hash, ?PartDecryptor $decryptor): void
    {
        if (!hash_equals($this->state['sha256'], hash_final($hash))) {
            throw DamagedPart::in($this->state['remote'], 'the file does not match its checksum');
        }

        try {
            $decryptor?->assertFinished();
        } catch (PartDecryptError $error) {
            throw DamagedPart::in($this->state['remote'], $error->getMessage());
        }
    }

    /**
     * Downloads the next range through a side file, adds it to the hash and appends it (decrypted when encrypted) to the part, streaming so memory does not grow with the range.
     *
     * @param resource $handle
     */
    private function appendRange(Storage $storage, $handle, HashContext $hash, ?PartDecryptor $decryptor): void
    {
        $length = $decryptor === null
            ? min(self::CHUNK, $this->state['size'] - $this->state['offset'])
            : $decryptor->nextRangeLength($this->state['offset'], $this->state['size']);
        $rangeFile = $this->state['local'] . self::RANGE_SUFFIX;

        try {
            $storage->downloadRange($this->state['remote'], $this->state['offset'], $length, $rangeFile);
            clearstatcache(true, $rangeFile);
            if (filesize($rangeFile) !== $length) {
                throw new StorageException('The backup file changed on the drive during the download.');
            }

            hash_update_file($hash, $rangeFile);
            $decryptor === null ? $this->copyRange($rangeFile, $handle, $length) : $decryptor->decryptRange($rangeFile, $handle);
        } finally {
            if (file_exists($rangeFile)) {
                unlink($rangeFile);
            }
        }

        $this->state['offset'] += $length;
    }

    /**
     * Appends a plain range file to the part.
     *
     * @param resource $handle
     */
    private function copyRange(string $rangeFile, $handle, int $length): void
    {
        $range = FileOps::open($rangeFile, 'rb');

        try {
            FileOps::copy($range, $handle, $length);
        } finally {
            FileOps::close($range);
        }
    }

    /**
     * Returns the running SHA-256: new at the start, restored from the state on resume.
     */
    private function hash(): HashContext
    {
        $hash = $this->state['offset'] === 0 ? hash_init(self::HASH_ALGORITHM) : HashState::import((string) $this->state['hash']);
        if (!$hash instanceof HashContext) {
            throw DamagedPart::in($this->state['remote'], 'the saved download state is not valid');
        }

        return $hash;
    }
}
