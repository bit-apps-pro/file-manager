<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\HashState;
use HashContext;

\defined('ABSPATH') || exit();

/**
 * Downloads one backup part in ranges over many short steps and checks its SHA-256 against the manifest.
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
     * Starts the download of a part of a known size and SHA-256.
     */
    public static function start(string $remotePath, string $localFile, int $size, string $sha256): self
    {
        return new self(['remote' => $remotePath, 'local' => $localFile, 'size' => $size, 'sha256' => $sha256, 'offset' => 0, 'hash' => null]);
    }

    /**
     * Continues a download from state().
     */
    public static function fromState(array $state): self
    {
        return new self($state);
    }

    /**
     * Downloads ranges until the deadline (at least one); true when the whole part is here and its SHA-256 matches, DamagedPart when it does not.
     */
    public function step(Storage $storage, int $deadlineNs): bool
    {
        $handle = FileOps::open($this->state['local'], 'cb');

        try {
            FileOps::truncate($handle, $this->state['offset']);
            FileOps::seek($handle, $this->state['offset']);
            $hash = $this->hash();
            do {
                $this->appendRange($storage, $handle, $hash);
            } while ($this->state['offset'] < $this->state['size'] && hrtime(true) < $deadlineNs);
        } finally {
            FileOps::close($handle);
        }

        if ($this->state['offset'] < $this->state['size']) {
            $this->state['hash'] = HashState::export($hash);

            return false;
        }

        if (!hash_equals($this->state['sha256'], hash_final($hash))) {
            throw DamagedPart::in($this->state['remote'], 'the file does not match its checksum');
        }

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
     * Downloads the next range through a side file, adds it to the hash and appends it to the part, streaming so memory does not grow with the range.
     *
     * @param resource $handle
     */
    private function appendRange(Storage $storage, $handle, HashContext $hash): void
    {
        $length    = min(self::CHUNK, $this->state['size'] - $this->state['offset']);
        $rangeFile = $this->state['local'] . self::RANGE_SUFFIX;

        try {
            $storage->downloadRange($this->state['remote'], $this->state['offset'], $length, $rangeFile);
            clearstatcache(true, $rangeFile);
            if (filesize($rangeFile) !== $length) {
                throw new StorageException('The backup file changed on the drive during the download.');
            }

            hash_update_file($hash, $rangeFile);
            $range = FileOps::open($rangeFile, 'rb');

            try {
                FileOps::copy($range, $handle, $length);
            } finally {
                FileOps::close($range);
            }
        } finally {
            if (file_exists($rangeFile)) {
                unlink($rangeFile);
            }
        }

        $this->state['offset'] += $length;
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
