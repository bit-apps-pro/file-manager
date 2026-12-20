<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Shared temp folders, job helpers and zip checks for the zip writer tests.
 *
 * @internal
 *
 * @coversNothing
 */
abstract class ZipWriterTestCase extends TestCase
{
    protected const SECRET = 'test-secret-key-for-zip-jobs';

    private const MAX_STEPS = 100000;

    protected string $tempDir;

    protected string $root;

    protected string $jobDir;

    /** Creates a fresh temp folder with a source root and a job folder path. */
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->tempDir = sys_get_temp_dir() . '/bfm-zip-test-' . bin2hex(random_bytes(6));
        $this->root    = $this->tempDir . '/root';
        $this->jobDir  = $this->tempDir . '/jobs/job1';
        mkdir($this->root, 0700, true);
    }

    /** Deletes the temp folder without following links. */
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

    /** Writes a file below the root and returns its absolute path. */
    protected function makeFile(string $relative, string $content): string
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), 0700, true);
        }

        file_put_contents($path, $content);

        return $path;
    }

    /** Builds a file entry for a path below the root, named by its relative path unless a name is given. */
    protected function fileEntry(string $relative, ?string $name = null): ZipSourceEntry
    {
        $path = $this->root . '/' . $relative;

        return new ZipSourceEntry($name ?? $relative, $path, filesize($path), filemtime($path), false);
    }

    /** Builds a folder entry. */
    protected function folderEntry(string $relative): ZipSourceEntry
    {
        return new ZipSourceEntry($relative, $this->root . '/' . $relative, 0, time(), true);
    }

    /** Starts a job for the given entries. */
    protected function startJob(iterable $entries, int $zip64Threshold = 0xFFFFFFFF): ResumableZipWriter
    {
        return ResumableZipWriter::start($this->jobDir, $this->root, self::SECRET, $entries, $zip64Threshold);
    }

    /** Runs steps until the zip is finished, reopening the job for each step like separate requests; returns the step count. */
    protected function runJob(float $budget = 10.0): int
    {
        for ($steps = 1; $steps <= self::MAX_STEPS; ++$steps) {
            if (ResumableZipWriter::open($this->jobDir, self::SECRET)->step($budget)->isFinished()) {
                return $steps;
            }
        }

        $this->fail('The zip job did not finish.');
    }

    /** Returns the path of the job's zip. */
    protected function zipPath(): string
    {
        return $this->jobDir . '/archive.zip';
    }

    /** Checks the zip with every reader present: ZipArchive (names, content, CRC) and `unzip -t`. */
    protected function assertZipHolds(array $expected): void
    {
        $hasZipArchive = class_exists(ZipArchive::class);
        $hasUnzip      = self::hasUnzip();
        if (!$hasZipArchive && !$hasUnzip) {
            $this->markTestSkipped('Neither ext-zip nor the unzip command is available.');
        }

        if ($hasZipArchive) {
            $this->assertZipArchiveHolds($expected);
        }

        if ($hasUnzip) {
            $this->assertUnzipTestPasses();
        }
    }

    /**
     * Returns the compression method of each entry, read by ZipArchive.
     *
     * @return array<string, int>
     */
    protected function zipMethods(): array
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ext-zip is not available.');
        }

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->zipPath(), ZipArchive::RDONLY));
        $methods = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat                   = $zip->statIndex($i);
            $methods[$stat['name']] = $stat['comp_method'];
        }

        $zip->close();

        return $methods;
    }

    /** Checks names, content and CRC of every entry with ZipArchive in strict consistency mode. */
    private function assertZipArchiveHolds(array $expected): void
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->zipPath(), ZipArchive::CHECKCONS | ZipArchive::RDONLY), 'ZipArchive refused the zip.');
        $this->assertSame(\count($expected), $zip->numFiles);
        foreach ($expected as $name => $content) {
            $name = (string) $name;
            $stat = $zip->statName($name);
            $this->assertIsArray($stat, 'Missing entry ' . $name);
            $this->assertSame(\strlen($content), $stat['size'], 'Size of ' . $name);
            $this->assertSame(crc32($content), $stat['crc'], 'CRC of ' . $name);
            $this->assertSame($content, $zip->getFromName($name), 'Content of ' . $name);
        }

        $zip->close();
    }

    /** Runs `unzip -tq` on the zip. */
    private function assertUnzipTestPasses(): void
    {
        exec('unzip -tq ' . escapeshellarg($this->zipPath()) . ' 2>&1', $output, $code);
        $this->assertSame(0, $code, 'unzip -t failed: ' . implode("\n", \array_slice($output, 0, 5)));
    }

    /** Tells whether the unzip command exists. */
    private static function hasUnzip(): bool
    {
        static $hasUnzip = null;
        if ($hasUnzip === null) {
            exec('command -v unzip 2>/dev/null', $output, $code);
            $hasUnzip = $code === 0;
        }

        return $hasUnzip;
    }
}
