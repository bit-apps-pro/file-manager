<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\Database\DatabaseError;
use BitApps\FM\Backup\Database\DatabaseWriter;
use BitApps\FM\Backup\Encryption\JobPassphrase;
use BitApps\FM\Backup\Encryption\KeyParams;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupJobs;
use BitApps\FM\Backup\Job\BackupLock;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Job\BackupRunner;
use BitApps\FM\Backup\Job\SitePause;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Drive\DriveRecords;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\SignedJsonFile;
use LogicException;
use RuntimeException;
use Throwable;

\defined('ABSPATH') || exit();

/**
 * Runs the site's restore job in short steps: safety backup, download and unpack, import, move files, swap tables, then keep or undo.
 *
 * Every step continues from a signed state in the restore's work folder (not in wp_options, which the swap replaces)
 * and saves it after each piece of work, under the restore lock. Nothing live changes before the site is paused.
 */
final class RestoreRunner
{
    private const STATE_FILE = 'state.json';

    private const PARTS_DIR = 'parts';

    private const STAGING_DIR = 'staging';

    private const SQL_DIR = 'sql';

    private const OLD_DIR = 'old';

    private const JOURNAL_FILE = 'journal.jsonl';

    private const KEY_CONTEXT = 'bit-file-manager/restore-state/v1';

    private const NANOSECONDS_PER_SECOND = 1000000000;

    private const PREPARE_PHASES = [RestoreJobRecord::SAFETY, RestoreJobRecord::FETCH, RestoreJobRecord::IMPORT];

    private const CHOICES = [RestoreJobRecord::KEEP, RestoreJobRecord::UNDO];

    private const CANCELLABLE_STATUSES = [RestoreJobRecord::RUNNING, RestoreJobRecord::STALLED];

    private const DECIDED_PHASES = [RestoreJobRecord::KEEP, RestoreJobRecord::UNDO];

    private const PHASE_LABELS = [
        RestoreJobRecord::SAFETY => 'The safety backup failed',
        RestoreJobRecord::FETCH  => 'The backup could not be downloaded',
        RestoreJobRecord::IMPORT => 'The database could not be imported',
    ];

    private const NOT_PAUSED = [
        SitePause::BUSY         => 'another maintenance is running',
        SitePause::NOT_WRITABLE => 'WordPress cannot write the .maintenance file in the site folder',
    ];

    private const SAFE_FAILURE = 'The restore stopped because of an error.';

    private const DATABASE_FAILURE = 'A database query failed (MySQL error %d).';

    private const ROLLED_BACK = 'The restore failed and was rolled back: %s';

    private const NOT_ROLLED_BACK = 'The restore failed and could not be fully rolled back. Old files are in the restore folder; contact support.';

    private const NOT_KEPT = 'The restore was kept, but its old copies could not all be deleted: %s';

    private const PAUSE_FAILED = 'The site could not be paused: %s. Nothing was changed.';

    private const STALLED = 'The restore stopped responding.';

    private const SAFETY_STOPPED = 'it stopped.';

    private const DRIVE_UNAVAILABLE = 'The backup drive is missing or not connected.';

    private const NOT_CANCELLABLE = 'The restore is changing the site now and cannot be cancelled.';

    private const CANCEL_REQUEST = 'cancel-requested';

    private const NOT_WAITING = 'Keep or undo is possible only while the restore waits for your choice.';

    private RestoreJobStore $store;

    /**
     * @var callable(\BitApps\FM\Drive\DriveRecord): Storage
     */
    private $storageFor;

    private DriveRecords $drives;

    private DatabaseWriter $db;

    private RestoreSite $site;

    private BackupJobs $backups;

    private string $secret;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @var array<string, PartKey> keys derived in this request, by restore ID, so the slow derivation runs once per request
     */
    private array $partKeys = [];

    /**
     * Keeps what a restore reads and writes.
     *
     * @param callable(\BitApps\FM\Drive\DriveRecord): Storage $storageFor opens a drive's storage
     * @param callable(): int                                  $clock      the current Unix time
     */
    public function __construct(RestoreJobStore $store, callable $storageFor, DriveRecords $drives, DatabaseWriter $db, RestoreSite $site, BackupJobs $backups, string $secret, callable $clock)
    {
        $this->store      = $store;
        $this->storageFor = $storageFor;
        $this->drives     = $drives;
        $this->db         = $db;
        $this->site       = $site;
        $this->backups    = $backups;
        $this->secret     = $secret;
        $this->clock      = $clock;
    }

    /**
     * Creates the work folder, the first signed state and the running record of a new restore; an encrypted backup's passphrase is sealed into the work folder.
     */
    public function begin(Manifest $manifest, RestoreOptions $options, int $driveId, ?BackupOptions $safety, ?string $passphrase = null): RestoreJobRecord
    {
        if ($manifest->isEncrypted() && $passphrase === null) {
            throw new LogicException('An encrypted backup needs its passphrase.');
        }

        $now   = ($this->clock)();
        $id    = BackupId::create($now);
        $parts = $options->selectParts($manifest->parts());
        $this->store->workFolder()->prepare();
        foreach ($options->partSources() as $source) {
            FileOps::makePrivateDir($this->extractDir($id, $source));
        }

        FileOps::makePrivateDir($this->workDir($id) . '/' . self::PARTS_DIR);
        if ($manifest->isEncrypted()) {
            JobPassphrase::seal($this->workDir($id), (string) $passphrase, $this->site->secretBox());
        }

        $phase = $safety === null ? RestoreJobRecord::FETCH : RestoreJobRecord::SAFETY;
        $state = [
            'id'             => $id,
            'backupId'       => $manifest->id(),
            'driveId'        => $driveId,
            'manifest'       => $manifest->toJson(),
            'encryption'     => $manifest->isEncrypted() ? $manifest->keyParams()->toArray() : null,
            'options'        => $options->toArray(),
            'safetyOptions'  => $safety === null ? null : $safety->toArray(),
            'safety'         => null,
            'phase'          => $phase,
            'parts'          => $parts,
            'part'           => 0,
            'fetch'          => null,
            'extract'        => null,
            'import'         => null,
            'tableMap'       => [],
            'apply'          => [],
            'undo'           => [],
            'databaseUndone' => false,
            'paused'         => false,
            'result'         => null,
            'bytesDone'      => 0,
            'bytesTotal'     => self::bytesTotal($parts),
            'warnings'       => [],
            'warningCount'   => 0,
            'retries'        => 0,
            'retryAt'        => 0,
        ];
        $this->stateFile($id)->write($state);
        $record = RestoreJobRecord::started($id, $manifest->id(), $driveId, $now)->withProgress($phase, 0, $state['bytesTotal'], 0);
        $this->store->save($record);

        return $record;
    }

    /**
     * Works on the restore until the budget is used (at least one piece of work); returns the record, or null when there is none.
     *
     * A stalled keep or undo goes on, as both are safe to repeat; another stalled restore is settled: rolled back when it was changing the site, else cleaned up. When another request holds the lock, returns the record unchanged.
     */
    public function run(float $budgetSeconds): ?RestoreJobRecord
    {
        $lock = BackupLock::take($this->store->folder(), false, BackupLock::RESTORE);
        if ($lock === null) {
            return $this->store->current();
        }

        try {
            $record = $this->store->current();
            if ($record !== null && $record->status() === RestoreJobRecord::STALLED) {
                if (!\in_array($record->phase(), self::DECIDED_PHASES, true)) {
                    return $this->fail($record->touched(($this->clock)(), $record->tick()), $this->stateOrNull($record->id()), new BackupRefused(self::STALLED));
                }

                $record = $record->withStatus(RestoreJobRecord::RUNNING);
            }

            return $record !== null && $record->isRunning() ? $this->work($record, hrtime(true) + (int) ($budgetSeconds * self::NANOSECONDS_PER_SECOND)) : $record;
        } finally {
            BackupLock::release($lock);
        }
    }

    /**
     * Cancels a restore that has not changed the site yet: stops its safety backup, drops the imported tables, deletes the work folder.
     *
     * While another request runs the restore, only marks the cancel; that run honours it before its next piece if the site is still unchanged.
     * Throws BackupRefused once the site is changing; a stalled restore there is rolled back instead.
     */
    public function cancel(): ?RestoreJobRecord
    {
        $record = $this->store->current();
        if ($record === null || !\in_array($record->status(), self::CANCELLABLE_STATUSES, true)) {
            return $record;
        }

        $lock = BackupLock::take($this->store->folder(), false, BackupLock::RESTORE);
        if ($lock === null) {
            return $this->markCancel($record);
        }

        try {
            return $this->cancelNow($this->store->current() ?? $record);
        } finally {
            BackupLock::release($lock);
        }
    }

    /**
     * Returns the key that lets the restore's own requests through the site pause, or null when the site is not paused by us.
     */
    public function pauseKey(): ?string
    {
        return $this->site->pause()->key();
    }

    /**
     * Returns the warnings kept for the current restore (the first Manifest::MAX_WARNINGS), or none once its work folder is gone.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        $record = $this->store->current();
        $state  = $record === null ? null : $this->stateOrNull($record->id());

        return $state === null ? [] : array_map('strval', array_values((array) $state['warnings']));
    }

    /**
     * Records the admin's choice (KEEP or UNDO) for a restore that waits for it; undo pauses the site first, or throws BackupRefused and leaves the restore waiting.
     */
    public function decide(string $choice): RestoreJobRecord
    {
        $lock = BackupLock::take($this->store->folder(), true, BackupLock::RESTORE);

        try {
            $record = $this->store->current();
            if ($record === null || $record->status() !== RestoreJobRecord::WAITING || !\in_array($choice, self::CHOICES, true)) {
                throw new BackupRefused(self::NOT_WAITING);
            }

            $state = $this->readState($record->id());
            if ($choice === RestoreJobRecord::UNDO) {
                $this->pauseSite();
                $state['paused'] = true;
            }

            $state['phase'] = $choice;
            $this->stateFile($record->id())->write($state);
            $record = $record->withProgress($choice, $state['bytesDone'], $state['bytesTotal'], $state['warningCount'])
                ->withStatus(RestoreJobRecord::RUNNING)
                ->touched(($this->clock)(), $record->tick());
            $this->store->save($record);

            return $record;
        } finally {
            $lock === null || BackupLock::release($lock);
        }
    }

    /**
     * Does pieces of work until the restore waits, ends or the deadline passes, saving the state and the record after each; a failure stops it.
     *
     * A safety backup piece runs once per call: the backup uses the budget itself, and may be waiting out a drive error.
     * A piece that turns the site pause on or off also ends the call, so the admin's browser gets the pause key before any file moves.
     */
    private function work(RestoreJobRecord $record, int $deadline): RestoreJobRecord
    {
        $tick  = $record->tick() + 1;
        $state = null;

        try {
            $state = $this->readState($record->id());
            do {
                if ($this->cancelRequested($record->id(), $state)) {
                    return $this->cancelled($record->touched(($this->clock)(), $tick), $state);
                }

                if ($state['retryAt'] > ($this->clock)()) {
                    return $record;
                }

                $wasPaused        = $state['paused'];
                $state            = $this->advance($state, $deadline);
                $state['retries'] = 0;
                $record           = $this->progressOf($record, $state, $tick);
                if ($state['phase'] === RestoreJobRecord::DONE) {
                    $this->store->workFolder()->delete($record->id());

                    return $this->finish($record, $state['result'], '');
                }

                $this->stateFile($record->id())->write($state);
                if ($state['phase'] === RestoreJobRecord::DECIDE) {
                    return $this->finish($record, RestoreJobRecord::WAITING, '');
                }

                $this->store->save($record);
            } while ($state['phase'] !== RestoreJobRecord::SAFETY && $state['paused'] === $wasPaused && hrtime(true) < $deadline);

            return $record;
        } catch (StorageException $e) {
            return $state !== null && $state['phase'] === RestoreJobRecord::FETCH && $state['retries'] < BackupRunner::STORAGE_RETRIES
                ? $this->retryLater($record, $state)
                : $this->fail($record->touched(($this->clock)(), $tick), $state, $e);
        } catch (Throwable $e) {
            return $this->fail($record->touched(($this->clock)(), $tick), $state, $e);
        }
    }

    /**
     * Does one piece of work of the current phase and returns the new state.
     */
    private function advance(array $state, int $deadline): array
    {
        switch ($state['phase']) {
            case RestoreJobRecord::SAFETY:
                return $this->safety($state, $deadline);

            case RestoreJobRecord::FETCH:
                return $this->fetch($state, $deadline);

            case RestoreJobRecord::IMPORT:
                return $this->import($state, $deadline);

            case RestoreJobRecord::APPLY_FILES:
                return $this->applyFiles($state, $deadline);

            case RestoreJobRecord::SWAP:
                return $this->swap($state);

            case RestoreJobRecord::KEEP:
                return $this->keep($state);

            default:
                return $this->undo($state, $deadline);
        }
    }

    /**
     * Starts the safety backup once, then carries it on; moves on to the download when it is complete, and fails when it stopped.
     */
    private function safety(array $state, int $deadline): array
    {
        if ($state['safety'] === null) {
            $state['safety'] = $this->backups->startSafetyBackup(BackupOptions::fromArray($state['safetyOptions']))->id();

            return $state;
        }

        $backup = $this->backups->runFor(max(0.0, ($deadline - hrtime(true)) / self::NANOSECONDS_PER_SECOND)) ?? $this->backups->status();
        if ($backup === null || $backup->id() !== $state['safety']) {
            throw new BackupRefused(self::SAFETY_STOPPED);
        }

        if ($backup->status() === BackupJobRecord::COMPLETE) {
            $state['phase'] = RestoreJobRecord::FETCH;
        } elseif (!$backup->isRunning()) {
            throw new BackupRefused($backup->message() !== '' ? $backup->message() : self::SAFETY_STOPPED);
        }

        return $state;
    }

    /**
     * Downloads and checks the current part, then unpacks it and deletes the zip; moves on after the last part.
     */
    private function fetch(array $state, int $deadline): array
    {
        if ($state['part'] >= \count($state['parts'])) {
            $state['phase'] = self::options($state)->database() ? RestoreJobRecord::IMPORT : RestoreJobRecord::APPLY_FILES;

            return $state;
        }

        $part = $state['parts'][$state['part']];
        $zip  = $this->workDir($state['id']) . '/' . self::PARTS_DIR . '/' . $part['file'];
        if ($state['extract'] === null) {
            return $this->download($state, $part, $zip, $deadline);
        }

        $cursor = ZipPartReader::open($zip, $part['source'])->extractUntil($this->extractDir($state['id'], $part['source']), $state['extract'], $deadline);
        if (empty($cursor['done'])) {
            $state['extract'] = $cursor;

            return $state;
        }

        if (!unlink($zip)) {
            throw new RuntimeException('A backup part could not be deleted after it was unpacked.');
        }

        $state['extract'] = null;
        ++$state['part'];

        return $state;
    }

    /**
     * Downloads the next range of a part; when the part is in and checked, starts its unpacking.
     */
    private function download(array $state, array $part, string $zip, int $deadline): array
    {
        $fetch = $state['fetch'] === null
            ? PartFetch::start(BackupPaths::remotePath($this->site->siteFolder(), $state['backupId'], $part['file']), $zip, (int) $part['size'], (string) $part['sha256'], BackupPaths::isEncryptedPart($part['file']))
            : PartFetch::fromState($state['fetch']);
        if (!$fetch->step($this->storage($state['driveId']), $deadline, $this->partKey($state))) {
            $state['fetch'] = $fetch->state();

            return $state;
        }

        $state['fetch']   = null;
        $state['extract'] = [];
        $state['bytesDone'] += (int) $part['size'];

        return $state;
    }

    /**
     * Returns the key of an encrypted backup, derived once per request from the sealed passphrase copy; null for a plain backup.
     */
    private function partKey(array $state): ?PartKey
    {
        if (($state['encryption'] ?? null) === null) {
            return null;
        }

        return $this->partKeys[$state['id']] ??= PartKey::forPassphrase(
            JobPassphrase::open($this->workDir($state['id']), $this->site->secretBox()),
            KeyParams::fromArray($state['encryption']),
            $this->site->secretBox()
        );
    }

    /**
     * Imports the next SQL batch into temporary tables; moves on to the files when the import is done.
     */
    private function import(array $state, int $deadline): array
    {
        $importer = $state['import'] === null
            ? SqlImporter::start(Manifest::fromJson($state['manifest']), $this->workDir($state['id']) . '/' . self::SQL_DIR, $state['id'], $this->site->tablePrefix(), $this->site->pluginBasename())
            : SqlImporter::fromState($state['import']);
        $done            = $importer->step($this->db, $deadline);
        $state['import'] = $importer->state();
        if ($done) {
            $state['tableMap'] = $importer->tableMap();
            $state['phase']    = RestoreJobRecord::APPLY_FILES;
        }

        return $state;
    }

    /**
     * Pauses the site in a step of its own (so the saved state knows before anything moves), then moves files with the pause renewed.
     */
    private function applyFiles(array $state, int $deadline): array
    {
        if (!$state['paused']) {
            $this->pauseSite();
            $state['paused'] = true;

            return $state;
        }

        $this->site->pause()->refresh();
        if (!self::options($state)->files()) {
            $state['phase'] = RestoreJobRecord::SWAP;

            return $state;
        }

        $applier        = $this->applier($state);
        $state['apply'] = $applier->apply($state['apply'], $deadline);
        $state          = self::withWarnings($state, $applier->warnings());
        if ($state['apply']['done']) {
            $state['phase'] = RestoreJobRecord::SWAP;
        }

        return $state;
    }

    /**
     * Swaps the imported tables in, ends the pause and waits for the admin's choice.
     */
    private function swap(array $state): array
    {
        if (self::options($state)->database()) {
            $this->databaseSwap($state)->swap();
        }

        $state          = $this->endPause($state);
        $state['phase'] = RestoreJobRecord::DECIDE;

        return $state;
    }

    /**
     * Drops the old tables and the replaced files.
     */
    private function keep(array $state): array
    {
        $options = self::options($state);
        if ($options->database()) {
            $this->databaseSwap($state)->keep();
        }

        if ($options->files()) {
            $this->applier($state)->discardOld();
        }

        $state['phase']  = RestoreJobRecord::DONE;
        $state['result'] = RestoreJobRecord::COMPLETE;

        return $state;
    }

    /**
     * Puts the old tables back in one step, then the old files in steps, and ends the pause.
     */
    private function undo(array $state, int $deadline): array
    {
        $this->site->pause()->refresh();
        $options = self::options($state);
        if ($options->database() && !$state['databaseUndone']) {
            $this->databaseSwap($state)->undo();
            $state['databaseUndone'] = true;

            return $state;
        }

        if ($options->files()) {
            $applier       = $this->applier($state);
            $state['undo'] = $applier->rollBack($state['undo'], $deadline);
            $state         = self::withWarnings($state, $applier->warnings());
            if (!$state['undo']['done']) {
                return $state;
            }
        }

        $state           = $this->endPause($state);
        $state['phase']  = RestoreJobRecord::DONE;
        $state['result'] = RestoreJobRecord::UNDONE;

        return $state;
    }

    /**
     * Stops a restore after an error: rolls back what was changed (or cleans up when nothing was), and saves the failure with a safe message.
     */
    private function fail(RestoreJobRecord $record, ?array $state, Throwable $error): RestoreJobRecord
    {
        $message = self::safeMessage($error);
        $phase   = $state['phase'] ?? $record->phase();
        if ($phase === RestoreJobRecord::UNDO) {
            $this->endPauseQuietly();

            return $this->finish($record, RestoreJobRecord::FAILED, self::NOT_ROLLED_BACK);
        }

        if ($phase === RestoreJobRecord::KEEP) {
            return $this->finish($record, RestoreJobRecord::FAILED, \sprintf(self::NOT_KEPT, $message));
        }

        if ($state !== null && $state['paused']) {
            return $this->rollBackAndFail($record, $state, $message);
        }

        $this->discard($record->id(), $state);
        $label = self::PHASE_LABELS[$phase] ?? null;

        return $this->finish($record, RestoreJobRecord::FAILED, $label === null ? $message : $label . ': ' . $message);
    }

    /**
     * Rolls back the swapped tables and the moved files, ends the pause and deletes the work folder; keeps the folder when the rollback fails.
     */
    private function rollBackAndFail(RestoreJobRecord $record, array $state, string $message): RestoreJobRecord
    {
        try {
            $options = self::options($state);
            if ($options->database()) {
                $this->databaseSwap($state)->undo();
            }

            if ($options->files()) {
                $applier = $this->applier($state);
                for ($cursor = []; empty($cursor['done']);) {
                    $cursor = $applier->rollBack($cursor, PHP_INT_MAX);
                }
            }
        } catch (Throwable $e) {
            $this->endPauseQuietly();

            return $this->finish($record, RestoreJobRecord::FAILED, self::NOT_ROLLED_BACK);
        }

        $this->endPauseQuietly();
        self::quietly(fn () => $this->store->workFolder()->delete($record->id()));

        return $this->finish($record, RestoreJobRecord::FAILED, \sprintf(self::ROLLED_BACK, $message));
    }

    /**
     * Cleans up a restore that changed nothing live: stops its safety backup, drops imported tables, deletes the work folder; each step is best effort.
     */
    private function discard(string $id, ?array $state): void
    {
        self::quietly(function () use ($state): void {
            $backup = $this->backups->status();
            if ($backup !== null && $backup->isRunning() && $backup->id() === ($state['safety'] ?? null)) {
                $this->backups->cancel();
            }
        });
        self::quietly(fn () => (new DatabaseSwap($this->db, [], $id, $this->site->tablePrefix()))->dropNew());
        self::quietly(fn () => $this->store->workFolder()->delete($id));
        $this->endPauseQuietly();
    }

    /**
     * Marks a cancel for the request that runs the restore now; throws BackupRefused once the site is changing.
     */
    private function markCancel(RestoreJobRecord $record): RestoreJobRecord
    {
        if (!\in_array($record->phase(), self::PREPARE_PHASES, true)) {
            throw new BackupRefused(self::NOT_CANCELLABLE);
        }

        FileOps::putPrivateFile($this->cancelRequestFile($record->id()), '');

        return $record;
    }

    /**
     * Cancels the restore while holding the lock; a stalled restore that was changing the site is rolled back instead.
     */
    private function cancelNow(RestoreJobRecord $record): RestoreJobRecord
    {
        if (!\in_array($record->status(), self::CANCELLABLE_STATUSES, true)) {
            return $record;
        }

        $record = $record->touched(($this->clock)(), $record->tick());
        if (\in_array($record->phase(), self::PREPARE_PHASES, true)) {
            return $this->cancelled($record, $this->stateOrNull($record->id()));
        }

        if ($record->status() === RestoreJobRecord::STALLED) {
            return $this->fail($record, $this->stateOrNull($record->id()), new BackupRefused(self::STALLED));
        }

        throw new BackupRefused(self::NOT_CANCELLABLE);
    }

    /**
     * Cleans up a restore that changed nothing live and saves it as cancelled.
     */
    private function cancelled(RestoreJobRecord $record, ?array $state): RestoreJobRecord
    {
        $this->discard($record->id(), $state);

        return $this->finish($record, RestoreJobRecord::CANCELLED, '');
    }

    /**
     * Tells whether the admin asked to cancel while another request ran the restore, and it has not changed the site yet.
     */
    private function cancelRequested(string $id, array $state): bool
    {
        return \in_array($state['phase'], self::PREPARE_PHASES, true) && is_file($this->cancelRequestFile($id));
    }

    /**
     * Returns the file that marks a cancel asked for while another request held the lock.
     */
    private function cancelRequestFile(string $id): string
    {
        return $this->workDir($id) . DIRECTORY_SEPARATOR . self::CANCEL_REQUEST;
    }

    /**
     * Ends the pause and records it in the state.
     */
    private function endPause(array $state): array
    {
        $this->site->pause()->end();
        $state['paused'] = false;

        return $state;
    }

    /**
     * Ends the pause on a failure path, where an error must not hide the first one.
     */
    private function endPauseQuietly(): void
    {
        self::quietly(fn () => $this->site->pause()->end());
    }

    /**
     * Returns the restore options saved in the state.
     */
    private static function options(array $state): RestoreOptions
    {
        return RestoreOptions::fromArray($state['options']);
    }

    /**
     * Pauses the site, or throws BackupRefused saying nothing was changed.
     */
    private function pauseSite(): void
    {
        $result = $this->site->pause()->begin();
        if ($result !== SitePause::PAUSED) {
            throw new BackupRefused(\sprintf(self::PAUSE_FAILED, self::NOT_PAUSED[$result]));
        }
    }

    /**
     * Keeps the restore running after a drive error: counts the retry and waits RETRY_SECONDS before the next try.
     */
    private function retryLater(RestoreJobRecord $record, array $state): RestoreJobRecord
    {
        $now              = ($this->clock)();
        ++$state['retries'];
        $state['retryAt'] = $now + BackupRunner::RETRY_SECONDS;
        $this->stateFile($record->id())->write($state);
        $record = $record->touched($now, $record->tick());
        $this->store->save($record);

        return $record;
    }

    /**
     * Saves the record with its final status and message.
     */
    private function finish(RestoreJobRecord $record, string $status, string $message): RestoreJobRecord
    {
        $record = $record->withStatus($status, $message);
        $this->store->save($record);

        return $record;
    }

    /**
     * Returns the record with the state's progress, changed now by this run.
     */
    private function progressOf(RestoreJobRecord $record, array $state, int $tick): RestoreJobRecord
    {
        return $record
            ->withProgress($state['phase'], $state['bytesDone'] + ($state['apply']['bytes'] ?? 0), $state['bytesTotal'], $state['warningCount'])
            ->withSafetyBackup((string) $state['safety'])
            ->touched(($this->clock)(), $tick);
    }

    /**
     * Returns the file applier over the chosen sources.
     */
    private function applier(array $state): FileApplier
    {
        $dir   = $this->workDir($state['id']);
        $roots = array_intersect_key($this->site->roots(), array_flip(self::options($state)->sources()));

        return new FileApplier($roots, $dir . '/' . self::STAGING_DIR, $dir . '/' . self::OLD_DIR, new RestoreJournal($dir . '/' . self::JOURNAL_FILE), $this->site->protectedPaths());
    }

    /**
     * Returns the database swap of this restore.
     */
    private function databaseSwap(array $state): DatabaseSwap
    {
        return new DatabaseSwap($this->db, $state['tableMap'], $state['id'], $this->site->tablePrefix());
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
     * Returns where a source's part is unpacked: the SQL folder for the database, else the source's staging folder.
     */
    private function extractDir(string $id, string $sourceId): string
    {
        return $this->workDir($id) . '/' . ($sourceId === BackupPaths::DATABASE ? self::SQL_DIR : self::STAGING_DIR . '/' . $sourceId);
    }

    /**
     * Reads the signed state and checks it belongs to this restore.
     */
    private function readState(string $id): array
    {
        $state = $this->stateFile($id)->read();
        if (!hash_equals($id, (string) ($state['id'] ?? ''))) {
            throw new RuntimeException('The restore state belongs to another job.');
        }

        return $state;
    }

    /**
     * Returns the state, or null when it cannot be read (the cleanup then works without it).
     */
    private function stateOrNull(string $id): ?array
    {
        try {
            return $this->readState($id);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Returns the restore's signed state file, with a key derived for this use only.
     */
    private function stateFile(string $id): SignedJsonFile
    {
        return new SignedJsonFile($this->workDir($id) . '/' . self::STATE_FILE, hash_hmac('sha256', self::KEY_CONTEXT, $this->secret, true));
    }

    /**
     * Returns the restore's work folder.
     */
    private function workDir(string $id): string
    {
        return $this->store->workFolder()->jobDir($id);
    }

    /**
     * Returns the bytes the progress counts: every chosen part downloaded, plus the unpacked file bytes moved into place.
     */
    private static function bytesTotal(array $parts): int
    {
        $total = 0;
        foreach ($parts as $part) {
            $total += (int) $part['size'] + ($part['source'] === BackupPaths::DATABASE ? 0 : (int) ($part['rawBytes'] ?? $part['size']));
        }

        return $total;
    }

    /**
     * Adds warnings to the state, keeping the first Manifest::MAX_WARNINGS and counting them all.
     *
     * @param string[] $warnings
     */
    private static function withWarnings(array $state, array $warnings): array
    {
        $state['warnings'] = \array_slice(array_merge($state['warnings'], $warnings), 0, Manifest::MAX_WARNINGS);
        $state['warningCount'] += \count($warnings);

        return $state;
    }

    /**
     * Returns the message to show for a failure: known failures keep their safe text, a database error shows only its number, anything else the fixed text.
     */
    private static function safeMessage(Throwable $e): string
    {
        if ($e instanceof DatabaseError) {
            return \sprintf(self::DATABASE_FAILURE, $e->getCode());
        }

        if ($e instanceof BackupRefused || $e instanceof StorageException || $e instanceof DamagedPart || $e instanceof DamagedSql) {
            return $e->getMessage();
        }

        return self::SAFE_FAILURE;
    }

    /**
     * Runs a best-effort cleanup action and drops its failure, which must not replace the error that stopped the restore.
     */
    private static function quietly(callable $action): void
    {
        try {
            $action();
        } catch (Throwable) {
        }
    }
}
