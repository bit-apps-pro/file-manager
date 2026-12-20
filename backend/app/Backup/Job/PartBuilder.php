<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\Upload\ResumableUpload;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Providers\FileManager\Zip\ZipRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;

\defined('ABSPATH') || exit();

/**
 * Builds one backup part over many short steps: packs a batch into a local zip, uploads it, then deletes the local zip.
 *
 * The state says "uploaded" before the local zip is deleted, so a request that dies in between never uploads the part twice.
 */
final class PartBuilder
{
    public const PACK = 'pack';

    public const UPLOAD = 'upload';

    public const UPLOADED = 'uploaded';

    public const DONE = 'done';

    public const DEFLATE_MAX_BYTES = 256 * 1048576;

    private const NANOSECONDS_PER_SECOND = 1000000000;

    private string $packDir;

    private string $secret;

    private Storage $storage;

    private array $state;

    /**
     * Keeps the pack folder, the secret, the drive and the state.
     */
    private function __construct(string $packDir, string $secret, Storage $storage, array $state)
    {
        $this->packDir = $packDir;
        $this->secret  = $secret;
        $this->storage = $storage;
        $this->state   = $state;
    }

    /**
     * Starts a part in its own pack folder (a left-over folder from a lost request is replaced); files over the deflate limit are stored.
     *
     * @param iterable<ZipSourceEntry> $entries
     */
    public static function start(string $packDir, string $secret, string $rootPath, iterable $entries, bool $skipBrokenSources, Storage $storage, string $remotePath, int $deflateMaxBytes = self::DEFLATE_MAX_BYTES): self
    {
        if (file_exists($packDir) || is_link($packDir)) {
            ZipJobFolder::removeTree($packDir);
        }

        ResumableZipWriter::start($packDir, $rootPath, $secret, $entries, ZipRecords::ZIP64_LIMIT, $skipBrokenSources, $deflateMaxBytes)->close();

        return new self($packDir, $secret, $storage, ['phase' => self::PACK, 'remote' => $remotePath, 'packed' => 0, 'skipped' => [], 'upload' => null]);
    }

    /**
     * Continues a part from state().
     */
    public static function fromState(string $packDir, string $secret, Storage $storage, array $state): self
    {
        return new self($packDir, $secret, $storage, $state);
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
                $this->state['upload'] = ResumableUpload::start($this->storage, $writer->zipPath(), $this->state['remote'])->state();
                $this->state['phase']  = self::UPLOAD;
            }
        } finally {
            $writer->close();
        }
    }

    /**
     * Sends one upload part, so the caller saves the state after every part.
     */
    private function upload(): void
    {
        $upload                = ResumableUpload::fromState($this->storage, $this->state['upload']);
        $progress              = $upload->step(0);
        $this->state['upload'] = $upload->state();
        if ($progress->isFinished()) {
            $this->state['phase'] = self::UPLOADED;
        }
    }
}
