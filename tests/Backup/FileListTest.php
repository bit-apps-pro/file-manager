<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Files\FileListReader;
use BitApps\FM\Backup\Files\FileListWriter;
use BitApps\FM\Backup\Files\SkipRules;
use BitApps\FM\Backup\Files\SourceRoot;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The backup file list: written over many steps, sorted per source, safe names, warnings, and batches of one source.
 *
 * @internal
 *
 * @coversNothing
 */
final class FileListTest extends TestCase
{
    private string $dir;

    private string $list;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->dir  = sys_get_temp_dir() . '/bfm-list-' . bin2hex(random_bytes(6));
        $this->list = $this->dir . '/work/files.jsonl';
        mkdir($this->dir . '/work', 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir . '/site/content/closed')) {
            chmod($this->dir . '/site/content/closed', 0700);
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->dir);
    }

    public function testListsFilesAndFoldersSortedPerSource(): void
    {
        $this->files(['site/content/b.txt' => 'bb', 'site/content/a/z.txt' => 'z', 'site/content/a/y.txt' => 'yy', 'media/m.jpg' => 'm']);
        $sources = [$this->content(), $this->uploads()];

        $this->runAll($sources);

        $this->assertSame(
            [['wp-content', 'a/'], ['wp-content', 'a/y.txt'], ['wp-content', 'a/z.txt'], ['wp-content', 'b.txt'], ['uploads', 'm.jpg']],
            $this->names()
        );
    }

    public function testResumesInsideABigFolder(): void
    {
        $files = [];
        for ($i = 0; $i < 50; ++$i) {
            $files[\sprintf('site/content/f%02d.txt', $i)] = 'x';
        }

        $this->files($files);
        $writer = FileListWriter::start($this->list, [$this->content()], self::rules());
        $steps  = 1;
        while (!$writer->step(0)) {
            $writer = FileListWriter::fromState($this->list, [$this->content()], self::rules(), $writer->state());
            ++$steps;
        }

        $this->assertGreaterThan(10, $steps);
        $this->assertCount(50, $this->names());
        $this->assertSame(['files' => 50, 'bytes' => 50, 'warningCount' => 0], $writer->totals());
    }

    public function testUnsavedLinesAreDroppedOnResume(): void
    {
        $this->files(['site/content/a.txt' => 'a', 'site/content/b.txt' => 'b']);
        $writer = FileListWriter::start($this->list, [$this->content()], self::rules());
        $writer->step(0);
        $saved = $writer->state();
        $writer->step(0);

        FileListWriter::fromState($this->list, [$this->content()], self::rules(), $saved)->step(PHP_INT_MAX);

        $this->assertSame([['wp-content', 'a.txt'], ['wp-content', 'b.txt']], $this->names());
    }

    public function testSkipsRulesAndLinks(): void
    {
        $this->files(['site/content/cache/x.html' => 'x', 'site/content/keep.txt' => 'k']);
        symlink('/etc', $this->dir . '/site/content/etc-link');

        $writer = $this->runAll([$this->content()]);

        $this->assertSame([['wp-content', 'keep.txt']], $this->names());
        $this->assertSame(['Skipped link: wp-content/etc-link'], $writer->warnings());
    }

    public function testUnreadableFolderIsAWarning(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read every folder.');
        }

        $this->files(['site/content/closed/x.txt' => 'x', 'site/content/open.txt' => 'o']);
        chmod($this->dir . '/site/content/closed', 0000);

        $writer = $this->runAll([$this->content()]);

        $this->assertSame([['wp-content', 'open.txt']], $this->names());
        $this->assertSame(['Skipped (cannot read): wp-content/closed'], $writer->warnings());
    }

    public function testDotEntriesNeverListed(): void
    {
        $this->files(['site/content/a.txt' => 'a', 'site/outside.txt' => 'o']);

        $this->runAll([$this->content()]);

        $this->assertSame([['wp-content', 'a.txt']], $this->names());
    }

    public function testEntryNamesStayInsideTheSource(): void
    {
        $this->files(['site/content/a/b.txt' => 'b']);
        symlink('/', $this->dir . '/site/content/a/root-link');

        $this->runAll([$this->content()]);

        foreach ($this->lines() as $line) {
            $name = base64_decode($line['name']);
            $this->assertStringNotContainsString('..', $name);
            $this->assertStringStartsNotWith('/', $name);
            $this->assertStringStartsWith($this->dir . '/site/content/', base64_decode($line['path']));
        }
    }

    public function testUnsafeNameIsRenamedWithAWarning(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('A backslash cannot be part of a file name on Windows.');
        }

        $this->files(['site/content/a\\b.txt' => 'x']);

        $writer = $this->runAll([$this->content()]);

        $this->assertSame([['wp-content', 'a_b.txt']], $this->names());
        $this->assertSame($this->dir . '/site/content/a\\b.txt', base64_decode($this->lines()[0]['path']));
        $this->assertSame(['Renamed in the backup (unsafe characters): wp-content/a\\b.txt'], $writer->warnings());
    }

    public function testWarningsAreCappedButCounted(): void
    {
        $this->files(['site/content/keep.txt' => 'k']);
        for ($i = 0; $i < Manifest::MAX_WARNINGS + 5; ++$i) {
            symlink('/etc', \sprintf('%s/site/content/l%03d', $this->dir, $i));
        }

        $writer = $this->runAll([$this->content()]);

        $this->assertCount(Manifest::MAX_WARNINGS, $writer->warnings());
        $this->assertSame(Manifest::MAX_WARNINGS + 5, $writer->totals()['warningCount']);
    }

    public function testBatchesStayInOneSource(): void
    {
        $this->files(['site/content/a.txt' => 'aa', 'media/m.jpg' => 'mm']);
        $this->runAll([$this->content(), $this->uploads()]);
        $reader = new FileListReader($this->list);

        $first  = $reader->nextBatch(0, 1000);
        $second = $reader->nextBatch($first['to'], 1000);

        $this->assertSame(['wp-content', 2], [$first['sourceId'], $first['bytes']]);
        $this->assertSame(['a.txt'], self::entryNames($reader->entries($first['from'], $first['to'])));
        $this->assertSame(['uploads', ['m.jpg']], [$second['sourceId'], self::entryNames($reader->entries($second['from'], $second['to']))]);
        $this->assertNull($reader->nextBatch($second['to'], 1000));
    }

    public function testBatchTakesAtLeastOneEntryAndStopsAtMaxBytes(): void
    {
        $this->files(['site/content/a.txt' => str_repeat('a', 10), 'site/content/b.txt' => 'bb', 'site/content/c.txt' => 'cc']);
        $this->runAll([$this->content()]);
        $reader = new FileListReader($this->list);

        $first  = $reader->nextBatch(0, 4);
        $second = $reader->nextBatch($first['to'], 4);

        $this->assertSame(['a.txt'], self::entryNames($reader->entries($first['from'], $first['to'])));
        $this->assertSame(['b.txt', 'c.txt'], self::entryNames($reader->entries($second['from'], $second['to'])));
    }

    public function testEntryBytesCountTowardTheLimitButNotTheBytes(): void
    {
        $this->files(['site/content/a.txt' => 'aa', 'site/content/b.txt' => 'bb']);
        $this->runAll([$this->content()]);
        $reader = new FileListReader($this->list);

        $first = $reader->nextBatch(0, 10, 4);

        $this->assertSame(['a.txt'], self::entryNames($reader->entries($first['from'], $first['to'])));
        $this->assertSame(2, $first['bytes']);
        $this->assertSame(2, $reader->nextBatch(0, 12, 4)['count']);
    }

    private function content(): SourceRoot
    {
        return new SourceRoot('wp-content', $this->dir . '/site/content', 'wp-content');
    }

    private function uploads(): SourceRoot
    {
        return new SourceRoot('uploads', $this->dir . '/media', 'uploads');
    }

    private static function rules(): SkipRules
    {
        return new SkipRules([], [], 'wp-content/uploads');
    }

    private function runAll(array $sources): FileListWriter
    {
        $writer = FileListWriter::start($this->list, $sources, self::rules());
        $this->assertTrue($writer->step(PHP_INT_MAX));

        return $writer;
    }

    private function files(array $files): void
    {
        foreach ($files as $path => $content) {
            $full = $this->dir . '/' . $path;
            if (!is_dir(\dirname($full))) {
                mkdir(\dirname($full), 0700, true);
            }

            file_put_contents($full, $content);
        }
    }

    private function lines(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true), file($this->list, FILE_IGNORE_NEW_LINES) ?: []);
    }

    private function names(): array
    {
        return array_map(static fn (array $line): array => [$line['s'], base64_decode($line['name'])], $this->lines());
    }

    private static function entryNames(iterable $entries): array
    {
        $names = [];
        foreach ($entries as $entry) {
            self::assertInstanceOf(ZipSourceEntry::class, $entry);
            $names[] = $entry->name();
        }

        return $names;
    }
}
