<?php

namespace BitApps\FM\Backup\Upload;

use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\Storage\UploadSession;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\HashState;
use HashContext;
use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Uploads one local file to a drive in parts over many short steps, keeping a SHA-256 of the sent bytes.
 *
 * The service checks every part against the hash signed into its request (S3: x-amz-content-sha256), so the
 * SHA-256 of the sent bytes is the checksum of what was uploaded. The final size is checked with stat().
 */
final class ResumableUpload
{
    private const HASH_ALGORITHM = 'sha256';

    private const NANOSECONDS_PER_SECOND = 1000000000;

    private Storage $storage;

    private array $state;

    /**
     * Keeps the storage and the upload state.
     */
    private function __construct(Storage $storage, array $state)
    {
        $this->storage = $storage;
        $this->state   = $state;
    }

    /**
     * Starts the upload of a local file to a drive path.
     */
    public static function start(Storage $storage, string $localFile, string $remotePath): self
    {
        clearstatcache(true, $localFile);

        return new self($storage, [
            'file'     => $localFile,
            'size'     => (int) filesize($localFile),
            'mtime'    => (int) filemtime($localFile),
            'session'  => $storage->startUpload($remotePath)->toArray(),
            'hash'     => HashState::export(hash_init(self::HASH_ALGORITHM)),
            'finished' => false,
            'sha256'   => '',
        ]);
    }

    /**
     * Continues an upload from state(); refuses when the local file changed since then.
     */
    public static function fromState(Storage $storage, array $state): self
    {
        clearstatcache(true, $state['file']);
        if (!is_file($state['file']) || filesize($state['file']) !== $state['size'] || filemtime($state['file']) !== $state['mtime']) {
            throw new RuntimeException('The backup part changed on disk.');
        }

        $upload = new self($storage, $state);
        $upload->recoverLostFinish();

        return $upload;
    }

    /**
     * Cancels a saved, unfinished upload without reading the local file (for cleanup after a failure).
     */
    public static function abandon(Storage $storage, array $state): void
    {
        (new self($storage, $state))->abort();
    }

    /**
     * Sends parts until the deadline (at least one), then finishes and checks the upload after the last part.
     */
    public function step(int $deadlineNs): UploadProgress
    {
        if (!$this->state['finished']) {
            $this->sendParts($deadlineNs);
        }

        return $this->progress();
    }

    /**
     * Returns the state to keep between requests.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Cancels an unfinished upload and frees its parts on the drive.
     */
    public function abort(): void
    {
        if (!$this->state['finished']) {
            $this->storage->abortUpload($this->session());
        }
    }

    /**
     * Returns the current progress.
     */
    public function progress(): UploadProgress
    {
        return new UploadProgress($this->session()->sent(), $this->state['size'], $this->state['finished'], $this->state['sha256']);
    }

    /**
     * Reads and sends parts from the saved offset, then finishes when every byte is sent.
     */
    private function sendParts(int $deadlineNs): void
    {
        $session = $this->session();
        $hash    = $this->hash();
        $handle  = FileOps::open($this->state['file'], 'rb');

        try {
            FileOps::seek($handle, $session->sent());
            do {
                $bytes = FileOps::readExactly($handle, min($session->partSize(), $this->state['size'] - $session->sent()));
                hash_update($hash, $bytes);
                $session                = $this->storage->uploadPart($session, $bytes);
                $this->state['session'] = $session->toArray();
                $this->state['hash']    = HashState::export($hash);
            } while ($session->sent() < $this->state['size'] && hrtime(true) < $deadlineNs);
        } finally {
            FileOps::close($handle);
        }

        if ($session->sent() >= $this->state['size']) {
            $this->finish($session, hash_final($hash));
        }
    }

    /**
     * Joins the parts, checks the size on the drive and records the checksum.
     */
    private function finish(UploadSession $session, string $sha256): void
    {
        $this->storage->finishUpload($session);
        $item = $this->storage->stat($session->path());
        if ($item === null || $item->size() !== $this->state['size']) {
            throw new StorageException('The uploaded backup part has the wrong size.');
        }

        $this->state['finished'] = true;
        $this->state['sha256']   = $sha256;
    }

    /**
     * Marks the upload finished when only the last part was left and the drive already holds the whole file:
     * the request that finished it died before its state was saved, and sending again would hit a closed upload.
     */
    private function recoverLostFinish(): void
    {
        $session = $this->session();
        if ($this->state['finished'] || $this->state['size'] - $session->sent() > $session->partSize()) {
            return;
        }

        $item = $this->storage->stat($session->path());
        if ($item !== null && $item->size() === $this->state['size']) {
            $this->state['finished'] = true;
            $this->state['sha256']   = (string) hash_file(self::HASH_ALGORITHM, $this->state['file']);
        }
    }

    /**
     * Returns the saved upload session.
     */
    private function session(): UploadSession
    {
        return UploadSession::fromArray($this->state['session']);
    }

    /**
     * Returns the saved hash context.
     */
    private function hash(): HashContext
    {
        $hash = HashState::import($this->state['hash']);
        if ($hash === null) {
            throw new RuntimeException('The saved checksum of the backup part is invalid.');
        }

        return $hash;
    }
}
