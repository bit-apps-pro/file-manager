<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\Database\DatabaseReader;
use BitApps\FM\Backup\Database\SqlExporter;
use BitApps\FM\Backup\Database\TableStats;
use BitApps\FM\Backup\Encryption\KeyParams;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Backup\Files\FileListReader;
use BitApps\FM\Backup\Files\FileListWriter;
use BitApps\FM\Backup\Files\SourceRoot;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Drive\DriveRecords;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\SignedJsonFile;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use RuntimeException;
use Throwable;

\defined('ABSPATH') || exit();

/**
 * Runs the site's backup job in short steps: scan the files, export the database in parts, pack the files in parts, then write the manifest.
 *
 * Every step continues from a signed state in the job's work folder and saves it after each piece of work, under a
 * lock, so any request (browser, cron or loopback) can carry the job on, and a lost request repeats no finished part.
 */
final class BackupRunner
{
    /**
     * Drive errors in a row that a job waits out before it fails.
     */
    public const STORAGE_RETRIES = 5;

    /**
     * Seconds a job waits after a drive error before it tries again.
     */
    public const RETRY_SECONDS = 30;

    private const STATE_FILE = 'state.json';

    private const LIST_FILE = 'files.jsonl';

    private const CANCEL_REQUEST = 'cancel-requested';

    private const PACK_DIR = 'part';

    private const DB_BATCH_DIR = 'db-batch';

    private const KEY_CONTEXT = 'bit-file-manager/backup-state/v1';

    private const SAFE_FAILURE = 'The backup stopped because of an error. Try again.';

    private const DRIVE_UNAVAILABLE = 'The backup drive is missing or not connected.';

    private const SKIPPED_WHILE_READING = 'Skipped (changed while reading): ';

    private const TOO_BIG_FOR_DRIVE = 'Left out (too big for one backup part on this drive): ';

    private const ZIP_ENTRY_BYTES = 512;

    private const NOT_PAUSED = [
        SitePause::BUSY         => 'The site was not paused: another maintenance is running.',
        SitePause::NOT_WRITABLE => 'The site was not paused: WordPress cannot write the .maintenance file in the site folder.',
    ];

    private const PAUSED_FOR = 'The site was paused for about %d s.';

    private const PAUSE_KEY_CONTEXT = 'backup-pause|';

    private const PAUSE_KEY_LENGTH = 32;

    private const NANOSECONDS_PER_SECOND = 1000000000;

    private BackupJobStore $store;

    /**
     * @var callable(\BitApps\FM\Drive\DriveRecord): Storage
     */
    private $storageFor;

    private DriveRecords $drives;

    private DatabaseReader $db;

    private BackupSite $site;

    private string $secret;

    /**
     * @var callable(): int
     */
    private $clock;

    private ServiceRegistry $services;

    private ?BackupLog $log;

    /**
     * Keeps what a backup reads and writes, and the drive services whose limits shape the parts.
     *
     * @param callable(\BitApps\FM\Drive\DriveRecord): Storage $storageFor opens a drive's storage
     * @param callable(): int                                  $clock      the current Unix time
     * @param null|BackupLog                                   $log        null logs nothing
     */
    public function __construct(BackupJobStore $store, callable $storageFor, DriveRecords $drives, DatabaseReader $db, BackupSite $site, string $secret, callable $clock, ?ServiceRegistry $services = null, ?BackupLog $log = null)
    {
        $this->store      = $store;
        $this->storageFor = $storageFor;
        $this->drives     = $drives;
        $this->db         = $db;
        $this->site       = $site;
        $this->secret     = $secret;
        $this->clock      = $clock;
        $this->services   = $services ?? ServiceRegistry::forSite();
        $this->log        = $log;
    }

    /**
     * Creates the work folder, the first signed state and the running record of a new backup.
     */
    public function begin(BackupOptions $options, int $startedBy = 0): BackupJobRecord
    {
        $options    = $this->fitToDrive($options);
        $params     = $options->encrypt() ? KeyParams::create() : null;
        $key        = $params === null ? null : PartKey::forPassphrase($this->site->passphrase()->forNewBackup(), $params, $this->site->secretBox());
        $now        = ($this->clock)();
        $id         = BackupId::create($now);
        $folder     = $this->store->folder();
        $folder->prepare();
        FileOps::makePrivateDir($folder->jobDir($id));
        if ($key !== null) {
            $key->saveTo($folder->jobDir($id));
        }

        $this->stateFile($id)->write([
            'id'           => $id,
            'options'      => $options->toArray(),
            'createdAt'    => gmdate(BackupId::ISO_FORMAT, $now),
            'phase'        => BackupJobRecord::SCAN,
            'list'         => null,
            'fileCount'    => 0,
            'sql'          => null,
            'sqlDone'      => false,
            'paused'       => null,
            'pausedAt'     => null,
            'resumedAt'    => null,
            'notPaused'    => null,
            'tables'       => [],
            'listOffset'   => 0,
            'part'         => null,
            'parts'        => [],
            'bytesDone'    => 0,
            'bytesTotal'   => 0,
            'warnings'     => [],
            'warningCount' => 0,
            'retries'      => 0,
            'retryAt'      => 0,
            'encryption'   => $key === null ? null : $params->withKeyCheck($key->check())->toArray(),
        ]);
        $record = BackupJobRecord::started($id, $options->driveId(), $now, $startedBy);
        $this->store->save($record);
        $this->log?->started($record);

        return $record;
    }

    /**
     * Returns the key that lets a request through this backup's site pause; known from the start, as the pause may begin before the screen's next call.
     */
    public function pauseKey(BackupJobRecord $record): string
    {
        return $this->pauseKeyOf($record->id());
    }

    /**
     * Works on the running job until the budget is used (at least one piece of work); returns the job record, or null when there is none.
     *
     * When another request holds the backup lock (a step or a cancel) or waits to cancel the job, returns the record unchanged.
     */
    public function run(float $budgetSeconds): ?BackupJobRecord
    {
        $lock = BackupLock::take($this->store->folder(), false);
        if ($lock === null) {
            return $this->store->current();
        }

        try {
            $record = $this->store->latest();
            if ($record === null || !$record->isRunning() || $this->cancelRequested($record->id())) {
                return $record;
            }

            if (!is_dir($this->workDir($record->id()))) {
                return $this->withoutWorkFolder($record);
            }

            return $this->work($record, hrtime(true) + (int) ($budgetSeconds * self::NANOSECONDS_PER_SECOND));
        } finally {
            BackupLock::release($lock);
        }
    }

    /**
     * Cancels a running or stalled job: stops its upload, deletes its backup folder on the drive and its work folder.
     *
     * Asks a step in progress to end and waits for it, except for a stalled job (its step may hang); returns the record (unchanged when the job is not running), or null.
     */
    public function cancel(): ?BackupJobRecord
    {
        $record = $this->store->current();
        if ($record === null || !\in_array($record->status(), [BackupJobRecord::RUNNING, BackupJobRecord::STALLED], true)) {
            return $record;
        }

        if (!$record->isRunning()) {
            return $this->cancelled($record);
        }

        // The work folder is gone when the job ended meanwhile.
        if (is_dir($this->workDir($record->id()))) {
            self::quietly(fn () => FileOps::putPrivateFile($this->cancelRequestFile($record->id()), ''));
        }

        $lock = BackupLock::take($this->store->folder(), true);

        try {
            $latest = $this->store->latest();

            return $latest !== null && $latest->id() === $record->id() && $latest->isRunning() ? $this->cancelled($latest) : $latest;
        } finally {
            BackupLock::release($lock);
        }
    }

    /**
     * Does pieces of work until the job ends, a cancel waits or the deadline passes, saving the state and the record after each; a failure stops the job.
     */
    private function work(BackupJobRecord $record, int $deadline): BackupJobRecord
    {
        $tick  = $record->tick() + 1;
        $state = null;

        try {
            $state = $this->readState($record->id());
            if ($state['retryAt'] > ($this->clock)()) {
                return $record;
            }

            $storage = $this->storage($record->driveId());
            do {
                $state            = $this->advance($state, $storage, $deadline);
                $state['retries'] = 0;
                if ($state['phase'] === BackupJobRecord::DONE) {
                    return $this->complete($record, $state, $tick);
                }

                $record = $this->progressOf($record, $state, $tick);
                $this->stateFile($record->id())->write($state);
                $this->store->save($record);
            } while (hrtime(true) < $deadline && !$this->cancelRequested($record->id()));

            return $record;
        } catch (StorageException $e) {
            return $state !== null && $state['retries'] < self::STORAGE_RETRIES
                ? $this->retryLater($record, $state)
                : $this->stop($record->touched(($this->clock)(), $tick), $state, BackupJobRecord::FAILED, self::safeMessage($e));
        } catch (Throwable $e) {
            return $this->stop($record->touched(($this->clock)(), $tick), $state, BackupJobRecord::FAILED, self::safeMessage($e));
        }
    }

    /**
     * Does one piece of work of the current phase and returns the new state.
     */
    private function advance(array $state, Storage $storage, int $deadline): array
    {
        switch ($state['phase']) {
            case BackupJobRecord::SCAN:
                return $this->scan($state, $deadline);

            case BackupJobRecord::DATABASE:
                return $this->database($state, $storage, $deadline);

            case BackupJobRecord::FILES:
                return $this->files($state, $storage, $deadline);

            default:
                return $this->manifest($state, $storage);
        }
    }

    /**
     * Lists the files to back up; when the list is complete, counts the total bytes and moves on to the database.
     */
    private function scan(array $state, int $deadline): array
    {
        $options   = BackupOptions::fromArray($state['options']);
        $fileBytes = 0;
        if ($options->files()) {
            $listFile      = $this->workDir($state['id']) . '/' . self::LIST_FILE;
            $sources       = $this->site->sources()->for($options);
            $rules         = $this->site->skipRules($options->skipPatterns());
            $writer        = $state['list'] === null ? FileListWriter::start($listFile, $sources, $rules) : FileListWriter::fromState($listFile, $sources, $rules, $state['list']);
            $done          = $writer->step($deadline);
            $state['list'] = $writer->state();
            if (!$done) {
                return $state;
            }

            $totals             = $writer->totals();
            $state['fileCount'] = $totals['files'];
            $fileBytes          = $totals['bytes'];
            $state              = self::withWarnings($state, $writer->warnings(), $totals['warningCount']);
        }

        $state['bytesTotal'] = $fileBytes + ($options->database() ? $this->db->estimatedBytes() : 0);
        $state['phase']      = BackupJobRecord::DATABASE;

        return $state;
    }

    /**
     * Exports the next database batch, or works on its part; when the export is done, moves on to the files.
     */
    private function database(array $state, Storage $storage, int $deadline): array
    {
        $options  = BackupOptions::fromArray($state['options']);
        $batchDir = $this->workDir($state['id']) . '/' . self::DB_BATCH_DIR;
        $state    = $this->keepPaused($state, $options);
        if ($state['part'] !== null) {
            $state = $this->stepPart($state, $storage, $deadline);
            if ($state['part'] === null && is_dir($batchDir)) {
                ZipJobFolder::removeTree($batchDir);
            }

            return $state;
        }

        if (!$options->database() || $state['sqlDone']) {
            $state['phase'] = BackupJobRecord::FILES;

            return $state;
        }

        $exporter     = $state['sql'] === null ? SqlExporter::start($this->db) : SqlExporter::fromState($this->db, $state['sql']);
        $result       = $exporter->exportBatch($batchDir, $options->partSize(), $deadline);
        $state['sql'] = $exporter->state();
        if ($result === SqlExporter::PAUSED) {
            return $state;
        }

        if ($result === SqlExporter::FINISHED) {
            $this->site->pause()->end();
            $state['resumedAt'] = $state['paused'] === true ? ($this->clock)() : null;
            $state['sqlDone']   = true;
            $state['tables']    = array_map(static fn (TableStats $table): array => $table->toArray(), $exporter->tables());
            $state              = self::withWarnings($state, $exporter->warnings(), $exporter->warningCount());
        }

        $entries = self::batchEntries($batchDir);

        return $entries === [] ? $state : $this->startPart($state, BackupPaths::DATABASE, $batchDir, $entries, $storage);
    }

    /**
     * While the database export runs with "pause the site" on: pauses the site at the start, then renews the pause on every step.
     */
    private function keepPaused(array $state, BackupOptions $options): array
    {
        if (!$options->database() || !$options->pauseSite() || $state['sqlDone'] || $state['paused'] === false) {
            return $state;
        }

        if ($state['paused'] === true) {
            $this->site->pause()->refresh();

            return $state;
        }

        $result          = $this->site->pause()->begin($this->pauseKeyOf($state['id']));
        $state['paused'] = $result === SitePause::PAUSED;
        if ($state['paused']) {
            $state['pausedAt'] = ($this->clock)();

            return $state;
        }

        $state['notPaused'] = self::NOT_PAUSED[$result];

        return self::withWarnings($state, [$state['notPaused']], 1);
    }

    /**
     * Starts the next part of files from the list, or works on the current one; when the list is done, moves on to the manifest.
     */
    private function files(array $state, Storage $storage, int $deadline): array
    {
        if ($state['part'] !== null) {
            $listEnd = $state['part']['to'];
            $state   = $this->stepPart($state, $storage, $deadline);
            if ($state['part'] === null) {
                $state['listOffset'] = $listEnd;
            }

            return $state;
        }

        $options = BackupOptions::fromArray($state['options']);
        $reader  = new FileListReader($this->workDir($state['id']) . '/' . self::LIST_FILE);
        $batch   = $options->files() ? $reader->nextBatch($state['listOffset'], $options->partSize(), $options->partCap() === null ? 0 : self::ZIP_ENTRY_BYTES) : null;
        if ($batch === null) {
            $state['phase'] = BackupJobRecord::MANIFEST;

            return $state;
        }

        $source = $this->source($options, $batch['sourceId']);
        if ($options->partCap() !== null && $batch['count'] === 1 && $batch['bytes'] + self::ZIP_ENTRY_BYTES > $options->partSize()) {
            return $this->leaveOut($state, $reader, $batch, $source);
        }

        return $this->startPart($state, $source->id(), $source->root(), $reader->entries($batch['from'], $batch['to']), $storage, $batch['to']);
    }

    /**
     * Skips a batch's one file that is too big for any part the drive takes, with a warning, so the backup goes on.
     */
    private function leaveOut(array $state, FileListReader $reader, array $batch, SourceRoot $source): array
    {
        $warnings = [];
        foreach ($reader->entries($batch['from'], $batch['to']) as $entry) {
            $warnings[] = self::TOO_BIG_FOR_DRIVE . $source->sitePath($entry->name());
        }

        $state['listOffset'] = $batch['to'];
        $state['bytesDone'] += $batch['bytes'];

        return self::withWarnings($state, $warnings, \count($warnings));
    }

    /**
     * Returns the options with the part size the drive's service can take.
     */
    private function fitToDrive(BackupOptions $options): BackupOptions
    {
        $drive = $this->drives->find($options->driveId());
        $cap   = $drive === null ? null : $this->services->get($drive->service())->limits()->maxPartBytes();

        return $cap === null ? $options : $options->withPartCap($cap);
    }

    /**
     * Writes the manifest next to the parts on the drive; the backup is complete once it is there.
     */
    private function manifest(array $state, Storage $storage): array
    {
        $options  = BackupOptions::fromArray($state['options']);
        $manifest = Manifest::build($this->site->facts() + [
            'id'           => $state['id'],
            'createdAt'    => $state['createdAt'],
            'finishedAt'   => gmdate(BackupId::ISO_FORMAT, ($this->clock)()),
            'contents'     => ['database' => $options->database(), 'files' => $options->files()],
            'parts'        => $state['parts'],
            'tables'       => $state['tables'],
            'fileCount'    => $state['fileCount'],
            'skip'         => $options->skipPatterns(),
            'warnings'     => $state['warnings'],
            'warningCount' => $state['warningCount'],
        ] + self::encryptionField($state))->signedWith($this->site->signature());
        $localFile = $this->workDir($state['id']) . '/' . BackupPaths::MANIFEST;
        FileOps::putPrivateFile($localFile, $manifest->toJson());
        $storage->write($this->remotePath($state['id'], BackupPaths::MANIFEST), $localFile);
        $state['phase'] = BackupJobRecord::DONE;

        return $state;
    }

    /**
     * Returns the key an encrypted backup sealed into its work folder, or null for a plain backup.
     */
    private function partKey(array $state): ?PartKey
    {
        return ($state['encryption'] ?? null) === null ? null : PartKey::forJob($this->workDir($state['id']), $this->site->secretBox());
    }

    /**
     * Returns the manifest's encryption field of an encrypted backup, or nothing for a plain one.
     */
    private static function encryptionField(array $state): array
    {
        return ($state['encryption'] ?? null) === null ? [] : ['encryption' => $state['encryption']];
    }

    /**
     * Starts the next part of a source: numbers it after the source's uploaded parts, and begins packing the entries; file parts skip broken files.
     *
     * @param iterable<ZipSourceEntry> $entries
     * @param null|int                 $listEnd the file list offset after this part's entries (files only)
     */
    private function startPart(array $state, string $sourceId, string $root, iterable $entries, Storage $storage, ?int $listEnd = null): array
    {
        $number        = \count(array_filter($state['parts'], static fn (array $part): bool => $part['source'] === $sourceId)) + 1;
        $key           = $this->partKey($state);
        $remote        = $this->remotePath($state['id'], BackupPaths::partName($sourceId, $number, $key !== null));
        $skipBroken    = $sourceId !== BackupPaths::DATABASE;
        $builder       = PartBuilder::start($this->packDir($state['id']), $this->secret, $root, $entries, $skipBroken, $storage, $remote, PartBuilder::DEFLATE_MAX_BYTES, $key);
        $state['part'] = ['source' => $sourceId, 'to' => $listEnd, 'builder' => $builder->state(), 'packed' => 0];

        return $state;
    }

    /**
     * Works on the current part; once it is uploaded, records it with its warnings and clears it.
     */
    private function stepPart(array $state, Storage $storage, int $deadline): array
    {
        $part                     = $state['part'];
        $builder                  = PartBuilder::fromState($this->packDir($state['id']), $this->secret, $storage, $part['builder'], $this->partKey($state));
        $done                     = $builder->step($deadline);
        $state['part']['builder'] = $builder->state();
        $state['part']['packed']  = $builder->packedBytes();
        if (!$done) {
            return $state;
        }

        $result             = $builder->result();
        $state['parts'][]   = ['file' => $result['file'], 'source' => $part['source'], 'size' => $result['size'], 'sha256' => $result['sha256'], 'rawBytes' => $result['rawBytes']];
        $state['bytesDone'] += $builder->packedBytes();
        $state['part']      = null;
        $skipped            = $this->skippedWarnings(BackupOptions::fromArray($state['options']), $part['source'], $result['skipped']);

        return self::withWarnings($state, $skipped, \count($skipped));
    }

    /**
     * Turns entries left out of a part into warnings with site-relative paths.
     *
     * @param string[] $names
     *
     * @return string[]
     */
    private function skippedWarnings(BackupOptions $options, string $sourceId, array $names): array
    {
        if ($names === []) {
            return [];
        }

        $source = $this->source($options, $sourceId);

        return array_map(static fn (string $name): string => self::SKIPPED_WHILE_READING . $source->sitePath(rtrim($name, '/')), $names);
    }

    /**
     * Deletes the work folder and saves the record as complete.
     */
    private function complete(BackupJobRecord $record, array $state, int $tick): BackupJobRecord
    {
        $this->store->folder()->delete($record->id());

        return $this->saveComplete($record, $state['bytesTotal'], $state['warningCount'], $tick, $state);
    }

    /**
     * Saves and logs the record as complete, with all bytes done; without a state the log has no warnings.
     */
    private function saveComplete(BackupJobRecord $record, int $bytesTotal, int $warningCount, int $tick, ?array $state = null): BackupJobRecord
    {
        $record = $record
            ->withProgress(BackupJobRecord::DONE, $bytesTotal, $bytesTotal, $warningCount)
            ->withStatus(BackupJobRecord::COMPLETE)
            ->touched(($this->clock)(), $tick);
        $this->store->save($record);
        $this->log?->completed($record, $state['warnings'] ?? [], $warningCount, self::pauseNote($state));

        return $record;
    }

    /**
     * Returns what happened to the site pause, or null when none was asked for or there is no state.
     */
    private static function pauseNote(?array $state): ?string
    {
        if (isset($state['pausedAt'], $state['resumedAt'])) {
            return \sprintf(self::PAUSED_FOR, max(1, $state['resumedAt'] - $state['pausedAt']));
        }

        return $state['notPaused'] ?? null;
    }

    /**
     * Settles a running job whose work folder is gone: complete when its manifest is on the drive (the last save was lost), else failed (also when the drive is gone); unchanged while the drive does not answer.
     */
    private function withoutWorkFolder(BackupJobRecord $record): BackupJobRecord
    {
        try {
            $finished = $this->storage($record->driveId())->stat($this->remotePath($record->id(), BackupPaths::MANIFEST)) !== null;
        } catch (StorageException $e) {
            return $record;
        } catch (Throwable $e) {
            $finished = false;
        }

        return $finished
            ? $this->saveComplete($record, $record->bytesTotal(), $record->warningCount(), $record->tick() + 1)
            : $this->stop($record, null, BackupJobRecord::FAILED, self::SAFE_FAILURE);
    }

    /**
     * Derives the pause key of the backup with this ID from the site's secret.
     */
    private function pauseKeyOf(string $id): string
    {
        return substr(hash_hmac('sha256', self::PAUSE_KEY_CONTEXT . $id, $this->secret), 0, self::PAUSE_KEY_LENGTH);
    }

    /**
     * Keeps the job running after a drive error: counts the retry, and waits RETRY_SECONDS before the next try (the saved state is resumed like after a lost step).
     */
    private function retryLater(BackupJobRecord $record, array $state): BackupJobRecord
    {
        $now              = ($this->clock)();
        $state['retries'] = $state['retries'] + 1;
        $state['retryAt'] = $now              + self::RETRY_SECONDS;
        $this->stateFile($record->id())->write($state);
        $record = $record->touched($now, $record->tick());
        $this->store->save($record);

        return $record;
    }

    /**
     * Tells whether another request waits to cancel this job.
     */
    private function cancelRequested(string $id): bool
    {
        return is_file($this->cancelRequestFile($id));
    }

    /**
     * Returns the file that marks a cancel waiting for the lock.
     */
    private function cancelRequestFile(string $id): string
    {
        return $this->workDir($id) . DIRECTORY_SEPARATOR . self::CANCEL_REQUEST;
    }

    /**
     * Cleans up a job and saves it as cancelled now.
     */
    private function cancelled(BackupJobRecord $record): BackupJobRecord
    {
        return $this->stop($record->touched(($this->clock)(), $record->tick()), null, BackupJobRecord::CANCELLED, '');
    }

    /**
     * Cleans up after a failed or cancelled job, then saves and logs its final status.
     */
    private function stop(BackupJobRecord $record, ?array $state, string $status, string $message): BackupJobRecord
    {
        $this->cleanUp($record, $state);
        $record = $record->withStatus($status, $message);
        $this->store->save($record);
        $this->log?->stopped($record);

        return $record;
    }

    /**
     * Stops the open upload, deletes the backup folder on the drive and the work folder; each step is best effort, so one failure never blocks the others or hides the first error.
     */
    private function cleanUp(BackupJobRecord $record, ?array $state): void
    {
        self::quietly(function () use ($record, $state): void {
            $part = ($state ?? $this->readState($record->id()))['part'];
            if ($part !== null) {
                PartBuilder::fromState($this->packDir($record->id()), $this->secret, $this->storage($record->driveId()), $part['builder'])->abort();
            }
        });
        self::quietly(fn () => $this->storage($record->driveId())->deleteFolder($this->remotePath($record->id())));
        self::quietly(fn () => $this->store->folder()->delete($record->id()));
        self::quietly(fn () => $this->site->pause()->end());
    }

    /**
     * Returns the record with the state's progress, changed now by this run.
     */
    private function progressOf(BackupJobRecord $record, array $state, int $tick): BackupJobRecord
    {
        return $record
            ->withProgress($state['phase'], $state['bytesDone'] + ($state['part']['packed'] ?? 0), $state['bytesTotal'], $state['warningCount'])
            ->touched(($this->clock)(), $tick);
    }

    /**
     * Returns the source with this ID among the backup's sources.
     */
    private function source(BackupOptions $options, string $sourceId): SourceRoot
    {
        foreach ($this->site->sources()->for($options) as $source) {
            if ($source->id() === $sourceId) {
                return $source;
            }
        }

        throw new RuntimeException('The backup file list names an unknown source.');
    }

    /**
     * Returns the storage of the backup's drive, or throws BackupRefused when the drive is gone or not connected.
     */
    private function storage(int $driveId): Storage
    {
        $drive = $this->drives->find($driveId);
        if ($drive === null || $drive->status() !== DriveStatus::CONNECTED) {
            throw new BackupRefused(self::DRIVE_UNAVAILABLE);
        }

        return ($this->storageFor)($drive);
    }

    /**
     * Reads the signed state and checks it belongs to this job.
     */
    private function readState(string $id): array
    {
        $state = $this->stateFile($id)->read();
        if (!hash_equals($id, (string) ($state['id'] ?? ''))) {
            throw new RuntimeException('The backup state belongs to another job.');
        }

        return $state;
    }

    /**
     * Returns the job's signed state file, with a key derived for this use only.
     */
    private function stateFile(string $id): SignedJsonFile
    {
        return new SignedJsonFile($this->workDir($id) . '/' . self::STATE_FILE, hash_hmac('sha256', self::KEY_CONTEXT, $this->secret, true));
    }

    /**
     * Returns the job's work folder.
     */
    private function workDir(string $id): string
    {
        return $this->store->folder()->jobDir($id);
    }

    /**
     * Returns the folder where the current part is packed.
     */
    private function packDir(string $id): string
    {
        return $this->workDir($id) . '/' . self::PACK_DIR;
    }

    /**
     * Returns the drive path of the backup folder, or of one file in it.
     */
    private function remotePath(string $id, string $file = ''): string
    {
        return BackupPaths::remotePath($this->site->siteFolder(), $id, $file);
    }

    /**
     * Returns the SQL files of a database batch as zip entries below "database/".
     *
     * @return ZipSourceEntry[]
     */
    private static function batchEntries(string $batchDir): array
    {
        $files = glob($batchDir . '/' . SqlExporter::FOLDER . '/*.sql') ?: [];
        sort($files);

        return array_map(
            static fn (string $file): ZipSourceEntry => new ZipSourceEntry(SqlExporter::FOLDER . '/' . basename($file), $file, (int) filesize($file), (int) filemtime($file), false),
            $files
        );
    }

    /**
     * Adds warnings to the state, keeping the first Manifest::MAX_WARNINGS and counting them all.
     *
     * @param string[] $warnings
     */
    private static function withWarnings(array $state, array $warnings, int $count): array
    {
        $state['warnings']     = \array_slice(array_merge($state['warnings'], $warnings), 0, Manifest::MAX_WARNINGS);
        $state['warningCount'] += $count;

        return $state;
    }

    /**
     * Returns the message to show for a failure: a storage or refusal message is safe; anything else may hold paths, so it becomes the fixed text.
     */
    private static function safeMessage(Throwable $e): string
    {
        return $e instanceof StorageException || $e instanceof BackupRefused ? $e->getMessage() : self::SAFE_FAILURE;
    }

    /**
     * Runs a best-effort cleanup action and drops its failure, which must not replace the error that stopped the backup.
     */
    private static function quietly(callable $action): void
    {
        try {
            $action();
        } catch (Throwable) {
        }
    }
}
