<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use DeflateContext;
use HashContext;
use Throwable;

\defined('ABSPATH') || exit();

/**
 * Builds one zip over many short steps (store or deflate, ZIP64), so big folders zip within PHP time and memory limits.
 *
 * The job folder holds the signed state, the entry list (one JSON line per entry), the growing zip and the
 * central directory records. Only one writer can hold a job (file lock), and it first cuts the files back to
 * the last saved state, so a killed step only loses its own work. A file can be split over steps: the CRC context and source offset are saved, and a
 * deflate piece ends with a full flush, so the next step can start a new raw deflate stream that joins cleanly.
 */
final class ResumableZipWriter
{
    private const STATE_VERSION = 2;

    private const CHUNK_SIZE = 1048576;

    private const DEFLATE_LEVEL = 6;

    private const CRC_ALGORITHM = 'crc32b';

    private const LIST_HASH_ALGORITHM = 'sha256';

    private const KEY_CONTEXT = 'bit-file-manager/zip-job-state/v1';

    private const NANOSECONDS_PER_SECOND = 1000000000;

    private const LIST_FILE = 'entries.jsonl';

    private const ZIP_FILE = 'archive.zip';

    private const CENTRAL_FILE = 'central.bin';

    private const STATE_FILE = 'state.json';

    private const INDEX_FILE = 'index.php';

    private const LOCK_FILE = 'job.lock';

    private const INDEX_CONTENT = "<?php\n// Silence is golden.\n";

    private string $jobDir;

    private SignedJsonFile $stateFile;

    private array $state;

    private ZipRecords $records;

    private SourceFileOpener $sources;

    /**
     * @var resource
     */
    private $zip;

    /**
     * @var resource
     */
    private $central;

    /**
     * @var resource
     */
    private $lock;

    private bool $closed = false;

    private bool $failed = false;

    private bool $readOnly;

    /**
     * Takes over the locked job and opens its files; a writable job is cut back to the saved state.
     *
     * @param resource $lock
     */
    private function __construct(string $jobDir, $lock, SignedJsonFile $stateFile, array $state, ZipRecords $records, SourceFileOpener $sources, bool $readOnly)
    {
        $this->jobDir    = $jobDir;
        $this->lock      = $lock;
        $this->stateFile = $stateFile;
        $this->state     = $state;
        $this->records   = $records;
        $this->sources   = $sources;
        $this->readOnly  = $readOnly;
        $this->zip       = FileOps::open($this->file(self::ZIP_FILE), $readOnly ? 'rb' : 'r+b');
        $this->central   = FileOps::open($this->file(self::CENTRAL_FILE), $readOnly ? 'rb' : 'r+b');
        if (!$readOnly) {
            self::rollBack($this->zip, $state['zipSize']);
            self::rollBack($this->central, $state['centralSize']);
        }
    }

    /**
     * Releases the job if close() was not called; data is already safe, as every step saves before it returns.
     */
    public function __destruct()
    {
        if (!$this->closed) {
            // A destructor must not throw, and a lost close here cannot lose saved work.
            array_map('fclose', array_filter([$this->zip, $this->central, $this->lock], 'is_resource'));
        }
    }

    /**
     * Starts a job: writes the entry list, empty output files and the first signed state.
     *
     * @param iterable<ZipSourceEntry> $entries           built by the caller; the writer never scans folders
     * @param int                      $zip64Threshold    sizes and offsets from this value on use ZIP64 fields;
     *                                                    only tests lower it, to cover ZIP64 without 4 GB of data
     * @param bool                     $skipBrokenSources leave out a source that vanishes or shrinks (backups) instead of failing
     * @param null|int                 $deflateMaxBytes   store, never deflate, files bigger than this (backups, so a restore can resume inside them)
     */
    public static function start(string $jobDir, string $rootPath, string $secret, iterable $entries, int $zip64Threshold = ZipRecords::ZIP64_LIMIT, bool $skipBrokenSources = false, ?int $deflateMaxBytes = null): self
    {
        if (PHP_INT_SIZE < 8) {
            throw new ZipWriterException('Zip jobs need 64-bit PHP.');
        }

        $records   = new ZipRecords($zip64Threshold);
        $sources   = new SourceFileOpener($rootPath);
        $jobDir    = self::trimDir($jobDir);
        $stateFile = self::stateFile($jobDir, $secret);
        FileOps::makePrivateDir($jobDir);
        $lock = self::acquireLock($jobDir);

        try {
            self::prepareJobDir($jobDir, $stateFile);
            $state = self::writeJobFiles($jobDir, $rootPath, $entries, $records, $sources) + ['skipBroken' => $skipBrokenSources, 'skipped' => [], 'deflateMax' => $deflateMaxBytes];
            $stateFile->write($state);

            return new self($jobDir, $lock, $stateFile, $state, $records, $sources, false);
        } catch (ZipWriterException $e) {
            FileOps::close($lock);

            throw $e;
        }
    }

    /**
     * Opens a started job: takes its lock (ZipJobBusyException if another request holds it), checks the signed
     * state, the entry list and the root, and rolls back any unsaved work.
     */
    public static function open(string $jobDir, string $secret): self
    {
        return self::openLocked($jobDir, $secret, false);
    }

    /**
     * Opens a finished job only to read its zip, under a shared lock, so parallel downloads of one zip work; it can never step.
     *
     * @throws ZipWriterException when the job is not finished or is damaged
     */
    public static function openFinished(string $jobDir, string $secret): self
    {
        $writer = self::openLocked($jobDir, $secret, true);
        if (!$writer->state['finished']) {
            $writer->close();

            throw new ZipWriterException('The zip job is not finished.');
        }

        return $writer;
    }

    /**
     * Runs a task while holding the job lock, without reading the job (cheap; for cleanup); throws ZipJobBusyException when another request holds it.
     */
    public static function whileLocked(string $jobDir, callable $task): void
    {
        $lock = self::acquireLock(self::trimDir($jobDir));

        try {
            $task();
        } finally {
            FileOps::close($lock);
        }
    }

    /**
     * Works until the time budget is used (at least one piece of work), saves the state and returns the progress.
     */
    public function step(float $budgetSeconds): ZipProgress
    {
        if ($this->readOnly) {
            throw new ZipWriterException('This zip writer was opened only to read the finished zip.');
        }

        if ($this->closed || $this->failed) {
            throw new ZipWriterException('This zip writer was closed or failed; open the job again.');
        }

        if (!$this->state['finished']) {
            try {
                $this->work(hrtime(true) + (int) ($budgetSeconds * self::NANOSECONDS_PER_SECOND));
                $this->saveState();
            } catch (Throwable $e) {
                $this->failed = true;

                throw $e;
            }
        }

        return $this->progress();
    }

    /**
     * Closes the job files and releases the job lock.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        FileOps::close($this->zip);
        FileOps::close($this->central);
        FileOps::close($this->lock);
    }

    /**
     * Returns the progress as of the last saved state.
     */
    public function progress(): ZipProgress
    {
        return new ZipProgress(
            $this->state['bytesDone'],
            $this->state['bytesTotal'],
            $this->state['entriesDone'],
            $this->state['entriesTotal'],
            $this->state['finished']
        );
    }

    /**
     * Returns the names of entries left out because their source vanished or shrank (only in skip mode).
     *
     * @return string[]
     */
    public function skippedEntries(): array
    {
        return $this->state['skipped'] ?? [];
    }

    /**
     * Returns the path of the zip file; it is complete only when the progress says finished.
     */
    public function zipPath(): string
    {
        return $this->file(self::ZIP_FILE);
    }

    /**
     * Takes the job lock (exclusive to write, shared to read), checks the signed state, the entry list and the root, and opens the job.
     */
    private static function openLocked(string $jobDir, string $secret, bool $readOnly): self
    {
        $jobDir    = self::trimDir($jobDir);
        $stateFile = self::stateFile($jobDir, $secret);
        $lock      = self::acquireLock($jobDir, $readOnly ? LOCK_SH : LOCK_EX);

        try {
            $state = $stateFile->read();
            self::assertJobIntact($jobDir, $state);
            $records = new ZipRecords($state['zip64Threshold']);
            $sources = new SourceFileOpener(base64_decode($state['root']));
            if (!hash_equals($state['rootFingerprint'], base64_encode($sources->rootFingerprint()))) {
                throw new ZipWriterException('The zip source root was replaced after the job started.');
            }

            return new self($jobDir, $lock, $stateFile, $state, $records, $sources, $readOnly);
        } catch (ZipWriterException $e) {
            FileOps::close($lock);

            throw $e;
        }
    }

    /**
     * Writes entries from the list until the deadline passes or the zip is finished.
     */
    private function work(int $deadline): void
    {
        $list = FileOps::open($this->file(self::LIST_FILE), 'rb');

        try {
            FileOps::seek($list, $this->state['listOffset']);
            do {
                if ($this->state['current'] === null && !$this->beginNextEntry($list)) {
                    $this->finish();

                    return;
                }

                $this->writeCurrentEntry($deadline);
            } while (hrtime(true) < $deadline);
        } finally {
            FileOps::close($list);
        }
    }

    /**
     * Reads the next entry from the list and writes its local header; returns false at the end of the list.
     *
     * @param resource $list
     */
    private function beginNextEntry($list): bool
    {
        $line = fgets($list);
        if ($line === false) {
            if (!feof($list)) {
                throw new ZipWriterException('Could not read the zip job entry list.');
            }

            return false;
        }

        $entry        = ZipSourceEntry::fromJsonLine($line);
        $method       = ZipCompression::methodFor($entry, $this->state['deflateMax'] ?? null);
        $zip64        = !$entry->isFolder() && $this->records->needsLocalZip64($entry->size());
        $headerOffset = FileOps::tell($this->zip);
        FileOps::write($this->zip, $this->records->localHeader($entry, $method, $zip64));

        $this->state['listOffset'] = FileOps::tell($list);
        $this->state['current']    = [
            'entry'        => $entry->toArray(),
            'method'       => $method,
            'zip64'        => $zip64,
            'headerOffset' => $headerOffset,
            'dataOffset'   => FileOps::tell($this->zip),
            'bytesBefore'  => $this->state['bytesDone'],
            'sourceOffset' => 0,
            'crc'          => HashState::export(hash_init(self::CRC_ALGORITHM)),
        ];

        return true;
    }

    /**
     * Writes data of the current entry until it ends or the deadline passes, then saves its position or ends it.
     */
    private function writeCurrentEntry(int $deadline): void
    {
        $current = $this->state['current'];
        $entry   = ZipSourceEntry::fromArray($current['entry']);
        if ($entry->isFolder()) {
            $this->endCurrentEntry($entry, 0);

            return;
        }

        $crc     = HashState::import($current['crc']);
        if ($crc === null) {
            throw new ZipWriterException('The saved CRC state of the zip job is invalid.');
        }

        $deflate = $current['method'] === ZipCompression::DEFLATE ? self::newDeflate() : null;

        try {
            $offset = $this->copyFromSource($entry, $current['sourceOffset'], $crc, $deflate, $deadline);
        } catch (ZipSourceUnreadable $e) {
            if (empty($this->state['skipBroken'])) {
                throw $e;
            }

            $this->skipCurrentEntry($entry);

            return;
        }

        if ($offset < $entry->size()) {
            $this->state['current']['sourceOffset'] = $offset;
            $this->state['current']['crc']          = HashState::export($crc);

            return;
        }

        $this->endCurrentEntry($entry, unpack('N', hash_final($crc, true))[1]);
    }

    /**
     * Opens the entry's source and copies its bytes from $offset; returns the new offset.
     */
    private function copyFromSource(ZipSourceEntry $entry, int $offset, HashContext $crc, ?DeflateContext $deflate, int $deadline): int
    {
        try {
            $source = $this->sources->open($entry->path());
        } catch (ZipWriterException $e) {
            throw new ZipSourceUnreadable($e->getMessage(), 0, $e);
        }

        try {
            FileOps::seek($source, $offset);

            return $this->copySource($source, $entry->size(), $offset, $crc, $deflate, $deadline);
        } finally {
            FileOps::close($source);
        }
    }

    /**
     * Cuts the zip back to the current entry's header, so the entry is left out, and records its name.
     */
    private function skipCurrentEntry(ZipSourceEntry $entry): void
    {
        FileOps::truncate($this->zip, $this->state['current']['headerOffset']);
        FileOps::seek($this->zip, $this->state['current']['headerOffset']);
        $this->state['bytesDone'] = $this->state['current']['bytesBefore'];
        $this->state['skipped'][] = $entry->name();
        ++$this->state['entriesDone'];
        $this->state['current'] = null;
    }

    /**
     * Copies source bytes into the zip from $offset; returns the new offset (equal to $size when the entry is complete).
     *
     * @param resource $source
     */
    private function copySource($source, int $size, int $offset, HashContext $crc, ?DeflateContext $deflate, int $deadline): int
    {
        if ($size === 0) {
            $this->writeData('', $deflate, ZLIB_FINISH);

            return 0;
        }

        while ($offset < $size) {
            $chunk = self::readSource($source, min(self::CHUNK_SIZE, $size - $offset));
            hash_update($crc, $chunk);
            $offset                   += \strlen($chunk);
            $this->state['bytesDone'] += \strlen($chunk);
            $pause = $offset < $size && hrtime(true) >= $deadline;
            // deflate_add() drops a flush sent with empty input, so the flush must ride on this last real chunk.
            $this->writeData($chunk, $deflate, self::flushMode($offset === $size, $pause));
            if ($pause) {
                break;
            }
        }

        return $offset;
    }

    /**
     * Reads exactly $length source bytes; a short source throws ZipSourceUnreadable.
     *
     * @param resource $source
     */
    private static function readSource($source, int $length): string
    {
        try {
            return FileOps::readExactly($source, $length);
        } catch (ZipWriterException $e) {
            throw new ZipSourceUnreadable($e->getMessage(), 0, $e);
        }
    }

    /**
     * Appends entry data to the zip, deflating it when a deflate context is given.
     */
    private function writeData(string $data, ?DeflateContext $deflate, int $flushMode): void
    {
        $output = $deflate === null ? $data : deflate_add($deflate, $data, $flushMode);
        if ($output === false) {
            throw new ZipWriterException('Could not compress zip entry data.');
        }

        FileOps::write($this->zip, $output);
    }

    /**
     * Fills in the local header of the finished entry and appends its central directory record.
     */
    private function endCurrentEntry(ZipSourceEntry $entry, int $crc): void
    {
        $current    = $this->state['current'];
        $end        = FileOps::tell($this->zip);
        $compressed = $end - $current['dataOffset'];
        foreach ($this->records->localHeaderPatches($entry, $current['zip64'], $crc, $compressed) as $offset => $bytes) {
            FileOps::seek($this->zip, $current['headerOffset'] + $offset);
            FileOps::write($this->zip, $bytes);
        }

        FileOps::seek($this->zip, $end);
        FileOps::write(
            $this->central,
            $this->records->centralRecord($entry, $current['method'], $current['zip64'], $crc, $compressed, $current['headerOffset'])
        );
        ++$this->state['entriesDone'];
        $this->state['current'] = null;
    }

    /**
     * Appends the central directory and the end records, which completes the zip.
     */
    private function finish(): void
    {
        if ($this->state['entriesDone'] !== $this->state['entriesTotal']) {
            throw new ZipWriterException('The zip job wrote a different number of entries than it listed.');
        }

        $centralOffset = FileOps::tell($this->zip);
        $centralSize   = FileOps::tell($this->central);
        if ($centralSize > 0) {
            FileOps::flush($this->central);
            FileOps::seek($this->central, 0);
            FileOps::copy($this->central, $this->zip, $centralSize);
        }

        $written = $this->state['entriesDone'] - \count($this->state['skipped'] ?? []);
        FileOps::write($this->zip, $this->records->endRecords($written, $centralOffset, $centralSize));
        $this->state['finished'] = true;
    }

    /**
     * Saves the file sizes and progress in a new signed state.
     */
    private function saveState(): void
    {
        FileOps::flush($this->zip);
        FileOps::flush($this->central);
        $this->state['zipSize']     = FileOps::tell($this->zip);
        $this->state['centralSize'] = FileOps::tell($this->central);
        $this->stateFile->write($this->state);
    }

    /**
     * Returns the path of a file in the job folder.
     */
    private function file(string $name): string
    {
        return $this->jobDir . '/' . $name;
    }

    /**
     * Takes the job's lock (exclusive unless LOCK_SH is asked) without waiting; throws ZipJobBusyException when another request holds it.
     *
     * @return resource
     */
    private static function acquireLock(string $jobDir, int $operation = LOCK_EX)
    {
        $lock = FileOps::createPrivateFile($jobDir . '/' . self::LOCK_FILE, 'cb');
        if (!flock($lock, $operation | LOCK_NB)) {
            FileOps::close($lock);

            throw new ZipJobBusyException('Another request is working on this zip job.');
        }

        return $lock;
    }

    /**
     * Throws unless the signed state belongs to this job folder and the entry list is unchanged.
     */
    private static function assertJobIntact(string $jobDir, array $state): void
    {
        if (($state['version'] ?? null) !== self::STATE_VERSION || ($state['job'] ?? null) !== basename($jobDir)) {
            throw new ZipWriterException('The zip job state does not belong to this job folder.');
        }

        if (!hash_equals($state['listHash'], self::hashList($jobDir))) {
            throw new ZipWriterException('The zip job entry list was changed after the job started.');
        }
    }

    /**
     * Writes the entry list and empty output files, and returns the first state.
     *
     * @param iterable<ZipSourceEntry> $entries
     */
    private static function writeJobFiles(string $jobDir, string $rootPath, iterable $entries, ZipRecords $records, SourceFileOpener $sources): array
    {
        [$entryCount, $byteCount] = self::writeEntryList($jobDir . '/' . self::LIST_FILE, $entries);
        FileOps::close(FileOps::createPrivateFile($jobDir . '/' . self::ZIP_FILE, 'wb'));
        FileOps::close(FileOps::createPrivateFile($jobDir . '/' . self::CENTRAL_FILE, 'wb'));

        return [
            'version'         => self::STATE_VERSION,
            'job'             => basename($jobDir),
            'root'            => base64_encode($rootPath),
            'rootFingerprint' => base64_encode($sources->rootFingerprint()),
            'listHash'        => self::hashList($jobDir),
            'zip64Threshold'  => $records->zip64Threshold(),
            'listOffset'      => 0,
            'zipSize'         => 0,
            'centralSize'     => 0,
            'entriesDone'     => 0,
            'entriesTotal'    => $entryCount,
            'bytesDone'       => 0,
            'bytesTotal'      => $byteCount,
            'current'         => null,
            'finished'        => false,
        ];
    }

    /**
     * Adds the index.php to the job folder; refuses a folder that already holds a job.
     */
    private static function prepareJobDir(string $jobDir, SignedJsonFile $stateFile): void
    {
        if ($stateFile->exists()) {
            throw new ZipWriterException('The zip job folder already holds a job.');
        }

        FileOps::putPrivateFile($jobDir . '/' . self::INDEX_FILE, self::INDEX_CONTENT);
    }

    /**
     * Writes one JSON line per entry and returns the entry count and total source bytes.
     *
     * @param iterable<ZipSourceEntry> $entries
     *
     * @return int[]
     */
    private static function writeEntryList(string $path, iterable $entries): array
    {
        $handle = FileOps::createPrivateFile($path, 'wb');
        $count  = 0;
        $bytes  = 0;

        try {
            foreach ($entries as $entry) {
                if (!$entry instanceof ZipSourceEntry) {
                    throw new ZipWriterException('Zip job entries must be ZipSourceEntry objects.');
                }

                FileOps::write($handle, $entry->toJsonLine());
                ++$count;
                $bytes += $entry->size();
            }

            FileOps::flush($handle);
        } finally {
            FileOps::close($handle);
        }

        return [$count, $bytes];
    }

    /**
     * Builds the signed state file with a key derived for this use only from the caller's secret.
     */
    private static function stateFile(string $jobDir, string $secret): SignedJsonFile
    {
        if ($secret === '') {
            throw new ZipWriterException('A secret key is required to sign the zip job state.');
        }

        return new SignedJsonFile($jobDir . '/' . self::STATE_FILE, hash_hmac('sha256', self::KEY_CONTEXT, $secret, true));
    }

    /**
     * Hashes the entry list, so the signed state pins it.
     */
    private static function hashList(string $jobDir): string
    {
        $hash = hash_file(self::LIST_HASH_ALGORITHM, $jobDir . '/' . self::LIST_FILE);
        if ($hash === false) {
            throw new ZipWriterException('Could not read the zip job entry list.');
        }

        return $hash;
    }

    /**
     * Cuts a job file back to its saved size; a file shorter than that was damaged.
     *
     * @param resource $handle
     */
    private static function rollBack($handle, int $savedSize): void
    {
        if (FileOps::size($handle) < $savedSize) {
            throw new ZipWriterException('A zip job file is shorter than its saved state.');
        }

        FileOps::truncate($handle, $savedSize);
        FileOps::seekEnd($handle);
    }

    /**
     * Starts a raw deflate stream; a new one per step joins cleanly after a full flush.
     */
    private static function newDeflate(): DeflateContext
    {
        $context = deflate_init(ZLIB_ENCODING_RAW, ['level' => self::DEFLATE_LEVEL]);
        if ($context === false) {
            throw new ZipWriterException('Could not start deflate compression.');
        }

        return $context;
    }

    /**
     * Picks the deflate flush mode: finish the last chunk, fully flush before a pause, otherwise none.
     */
    private static function flushMode(bool $isLast, bool $pause): int
    {
        if ($isLast) {
            return ZLIB_FINISH;
        }

        return $pause ? ZLIB_FULL_FLUSH : ZLIB_NO_FLUSH;
    }

    /**
     * Removes trailing separators from a folder path.
     */
    private static function trimDir(string $dir): string
    {
        return rtrim($dir, '/\\');
    }
}
