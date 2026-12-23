<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecord;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipJobService;
use BitApps\FM\Providers\FileManager\Zip\ZipJobStore;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Temp folders, an in-memory record store and service helpers for the zip job tests.
 *
 * @internal
 *
 * @coversNothing
 */
abstract class ZipJobTestCase extends TestCase
{
    protected const SECRET = 'zip-job-test-secret';

    protected const USER_A = 7;

    protected const USER_B = 8;

    protected const PLENTY_OF_SPACE = 1.0e15;

    protected const TARGETS = ['l1_YS50eHQ', 'l1_Yi50eHQ'];

    protected string $tempDir;

    protected string $root;

    protected string $jobsDir;

    /**
     * @var false|float|int
     */
    protected $freeSpace = self::PLENTY_OF_SPACE;

    protected ZipJobRecords $records;

    protected ZipJobFolder $folder;

    protected ZipJobStore $store;

    /**
     * Creates a source root with two files, an empty jobs folder path and a fresh store.
     */
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        require_once __DIR__ . '/../backend/functions/global.php';

        $this->tempDir = realpath(sys_get_temp_dir()) . '/bfm-zipjob-' . bin2hex(random_bytes(6));
        $this->root    = $this->tempDir . '/root';
        $this->jobsDir = $this->tempDir . '/uploads/' . ZipJobFolder::DIR_NAME;
        mkdir($this->root, 0700, true);
        file_put_contents($this->root . '/a.txt', str_repeat('a', 2000));
        file_put_contents($this->root . '/b.txt', 'bee');

        $this->records = self::inMemoryRecords();
        $this->folder  = new ZipJobFolder($this->jobsDir, fn () => $this->freeSpace);
        $this->store   = new ZipJobStore($this->records, $this->folder);
    }

    /**
     * Deletes the temp folder without following links.
     */
    protected function tearDown(): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            is_dir($path) && !is_link($path) ? rmdir($path) : unlink($path);
        }

        rmdir($this->tempDir);
    }

    /**
     * Returns the service of a user over the shared store.
     */
    protected function service(int $userId = self::USER_A): ZipJobService
    {
        return new ZipJobService($userId, $this->store, self::SECRET);
    }

    /**
     * Returns entries for both source files.
     */
    protected function entries(): array
    {
        return [$this->fileEntry('a.txt'), $this->fileEntry('b.txt')];
    }

    /**
     * Builds a file entry for a file below the root.
     */
    protected function fileEntry(string $name): ZipSourceEntry
    {
        $path = $this->root . '/' . $name;

        return new ZipSourceEntry($name, $path, filesize($path), filemtime($path), false);
    }

    /**
     * Starts a job for both source files.
     */
    protected function startJob(int $userId = self::USER_A): ZipJobRecord
    {
        return $this->service($userId)->start($this->root, $this->entries(), 'files.zip', self::TARGETS);
    }

    /**
     * Returns the IDs of the job folders on disk.
     */
    protected function jobFolders(): array
    {
        return is_dir($this->jobsDir) ? $this->folder->ids() : [];
    }

    /**
     * Returns a ZipJobRecords kept in memory, with a counter of every call.
     */
    protected static function inMemoryRecords(): ZipJobRecords
    {
        return new class() implements ZipJobRecords {
            /**
             * @var array<int, array>
             */
            public array $slots = [];

            public int $calls = 0;

            public function forUser(int $userId): ?ZipJobRecord
            {
                ++$this->calls;

                return isset($this->slots[$userId]) ? ZipJobRecord::fromArray($this->slots[$userId]) : null;
            }

            public function save(ZipJobRecord $record): void
            {
                ++$this->calls;
                $this->slots[$record->ownerId()] = $record->toArray();
            }

            public function delete(int $userId): void
            {
                ++$this->calls;
                unset($this->slots[$userId]);
            }

            public function deleteAll(): void
            {
                ++$this->calls;
                $this->slots = [];
            }

            public function all(): array
            {
                ++$this->calls;

                return array_values(array_filter(array_map([ZipJobRecord::class, 'fromArray'], $this->slots)));
            }
        };
    }
}
