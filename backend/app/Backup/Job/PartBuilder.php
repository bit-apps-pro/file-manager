<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Backup\Upload\ResumableUpload;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Providers\FileManager\Zip\ZipRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use LogicException;
use RuntimeException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() lets other code change the path and hides a failure before WordPress 6.7.

/**
 * Builds one backup part over many short steps: packs a batch into a local zip, uploads it, then deletes the local zip.
 *
 * The state says "uploaded" before the local zip is deleted, so a request that dies in between never uploads the part twice.
 */
final class PartBuilder
{
    public const PACK = 'pack';

    public const ENCRYPT = 'encrypt';

    public const UPLOAD = 'upload';

    public const UPLOADED = 'uploaded';

    public const DONE = 'done';

    public const DEFLATE_MAX_BYTES = 256 * 1048576;

    private const NANOSECONDS_PER_SECOND = 1000000000;

    private string $packDir;

    private string $secret;

    private Storage $storage;

    private array $state;

    private ?PartKey $key;

    /**
     * Keeps the pack folder, the secret, the drive, the state and the key of an encrypted part.
     */
    private function __construct(string $packDir, string $secret, Storage $storage, array $state, ?PartKey $key)
    {
        $this->packDir = $packDir;
        $this->secret  = $secret;
        $this->storage = $storage;
        $this->state   = $state;
        $this->key     = $key;
    }

    /**
     * Starts a part in its own pack folder (a left-over folder from a lost request is replaced); files over the deflate limit are stored.
     *
     * @param iterable<ZipSourceEntry> $entries
     */
    public static function start(string $packDir, string $secret, string $rootPath, iterable $entries, bool $skipBrokenSources, Storage $storage, string $remotePath, int $deflateMaxBytes = self::DEFLATE_MAX_BYTES, ?PartKey $key = null): self
    {
        if (file_exists($packDir) || is_link($packDir)) {
            ZipJobFolder::removeTree($packDir);
        }

        ResumableZipWriter::start($packDir, $rootPath, $secret, $entries, ZipRecords::ZIP64_LIMIT, $skipBrokenSources, $deflateMaxBytes)->close();

        return new self($packDir, $secret, $storage, ['phase' => self::PACK, 'remote' => $remotePath, 'packed' => 0, 'skipped' => [], 'upload' => null, 'encrypted' => $key !== null, 'encrypt' => null], $key);
    }

    /**
     * Continues a part from state().
     */
    public static function fromState(string $packDir, string $secret, Storage $storage, array $state, ?PartKey $key = null): self
    {
        return new self($packDir, $secret, $storage, $state, $key);
    }

    /**
     * Does one piece of work: packs until the deadline, sends one upload part, or deletes the local zip; true when the part is done.
     */
    public function step(int $deadlineNs): bool
    {
        switch ($this->state['phase']) {
            case self::PACK:
                $this->pack($deadlineNs);

                break;

            case self::ENCRYPT:
                $this->encrypt($deadlineNs);

                break;

            case self::UPLOAD:
                $this->upload();

                break;

            case self::UPLOADED:
                ZipJobFolder::removeTree($this->packDir);
                $this->state['phase'] = self::DONE;

                break;
        }

        return $this->state['phase'] === self::DONE;
    }

    /**
     * Returns the state to keep between requests.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Returns the source bytes packed so far.
     */
    public function packedBytes(): int
    {
        return $this->state['packed'];
    }

    /**
     * Returns the uploaded part: its file name, size, SHA-256, unpacked size, and the entries left out because they changed while read.
     *
     * @return array{file: string, size: int, sha256: string, rawBytes: int, skipped: string[]}
     */
    public function result(): array
    {
        return [
            'file'     => basename($this->state['remote']),
            'size'     => $this->state['upload']['size'],
            'sha256'   => $this->state['upload']['sha256'],
            'rawBytes' => $this->state['packed'],
            'skipped'  => $this->state['skipped'],
        ];
    }

    /**
     * Cancels an unfinished upload and deletes the local pack folder.
     */
    public function abort(): void
    {
        if ($this->state['phase'] === self::UPLOAD) {
            ResumableUpload::abandon($this->storage, $this->state['upload']);
        }

        if (is_dir($this->packDir)) {
            ZipJobFolder::removeTree($this->packDir);
        }
    }

    /**
     * Packs entries until the deadline; once the zip is finished, starts its upload.
     */
    private function pack(int $deadlineNs): void
    {
        $writer = ResumableZipWriter::open($this->packDir, $this->secret);

        try {
            $progress                = $writer->step(max(0, $deadlineNs - hrtime(true)) / self::NANOSECONDS_PER_SECOND);
            $this->state['packed']   = $progress->bytesDone();
            $this->state['skipped']  = $writer->skippedEntries();
            if ($progress->isFinished()) {
                $this->packed($writer->zipPath());
            }
        } finally {
            $writer->close();
        }
    }

    /**
     * Moves a finished zip on: to encryption when the part is encrypted, otherwise straight to the upload.
     */
    private function packed(string $zipPath): void
    {
        if (!($this->state['encrypted'] ?? false)) {
            $this->startUpload($zipPath);

            return;
        }

        $this->state['encrypt'] = $this->key()->encryptor($zipPath, $zipPath . BackupPaths::ENCRYPTED_SUFFIX)->state();
        $this->state['phase']   = self::ENCRYPT;
    }

    /**
     * Encrypts the zip until the deadline; once done, starts the upload of the encrypted file (the plain zip stays until the upload state is saved, so a failed start can encrypt again).
     */
    private function encrypt(int $deadlineNs): void
    {
        $encryptor              = $this->key()->resumeEncryptor($this->state['encrypt']);
        $done                   = $encryptor->step($deadlineNs);
        $this->state['encrypt'] = $encryptor->state();
        if ($done) {
            $this->startUpload($this->state['encrypt']['encrypted']);
        }
    }

    /**
     * Deletes the plain zip of an encrypted part, once its upload has started and that state was saved.
     */
    private function removePlainZip(): void
    {
        $plain = $this->state['encrypt']['plain'] ?? null;
        if ($plain !== null && file_exists($plain) && !unlink($plain)) {
            throw new RuntimeException('The plain backup part could not be deleted after it was encrypted.');
        }
    }

    /**
     * Starts the upload of the finished local file.
     */
    private function startUpload(string $localFile): void
    {
        $this->state['upload'] = ResumableUpload::start($this->storage, $localFile, $this->state['remote'])->state();
        $this->state['phase']  = self::UPLOAD;
    }

    /**
     * Returns the key of an encrypted part, or throws LogicException when the caller gave none.
     */
    private function key(): PartKey
    {
        if ($this->key === null) {
            throw new LogicException('An encrypted backup part needs its key.');
        }

        return $this->key;
    }

    /**
     * Sends one upload part, so the caller saves the state after every part.
     */
    private function upload(): void
    {
        $this->removePlainZip();
        $upload                = ResumableUpload::fromState($this->storage, $this->state['upload']);
        $progress              = $upload->step(0);
        $this->state['upload'] = $upload->state();
        if ($progress->isFinished()) {
            $this->state['phase'] = self::UPLOADED;
        }
    }
}
