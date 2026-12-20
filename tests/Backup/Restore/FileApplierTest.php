<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\FileApplier;
use BitApps\FM\Backup\Restore\ProtectedPaths;
use BitApps\FM\Backup\Restore\RestoreJournal;
use BitApps\FM\Tests\Backup\BackupTempDir;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__ . '/../BackupTempDir.php';

/**
 * Restored files replace live ones through a journal, so a kill at any moment can be finished or undone.
 *
 * @internal
 *
 * @coversNothing
 */
final class FileApplierTest extends TestCase
{
    use BackupTempDir;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->writeFiles([
            'live/wp-content/plugins/a/a.php'       => 'old-a',
            'live/wp-content/plugins/a/keep.php'    => 'keep',
            'live/wp-content/themes/t/style.css'    => 'old-css',
            'staging/wp-content/plugins/a/a.php'    => 'new-a',
            'staging/wp-content/plugins/b/b.php'    => 'new-b',
            'staging/wp-content/themes/t/style.css' => 'new-css',
        ]);
        mkdir($this->dir . '/old', 0700);
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testFilesAreMovedAndOldOnesKept(): void
    {
        $this->applyAll();

        $this->assertSame('new-a', file_get_contents($this->dir . '/live/wp-content/plugins/a/a.php'));
        $this->assertSame('new-b', file_get_contents($this->dir . '/live/wp-content/plugins/b/b.php'));
        $this->assertSame('new-css', file_get_contents($this->dir . '/live/wp-content/themes/t/style.css'));
        $this->assertSame('old-a', file_get_contents($this->dir . '/old/wp-content/plugins/a/a.php'));
        $this->assertSame([], array_filter($this->tree('staging'), static fn (string $item): bool => $item !== 'dir'));
    }

    public function testLiveFilesNotInTheBackupStay(): void
    {
        $this->applyAll();

        $this->assertSame('keep', file_get_contents($this->dir . '/live/wp-content/plugins/a/keep.php'));
    }

    public function testResumeAfterAKillContinuesWithoutRepeating(): void
    {
        $cursor = $this->applier()->apply([], 0);
        $cursor = $this->applier()->apply($cursor, 0);

        $this->applyAll($cursor);

        $paths = array_map(static fn (string $line): string => json_decode($line, true)['p'], file($this->dir . '/journal.jsonl', FILE_IGNORE_NEW_LINES));
        $this->assertSame($paths, array_values(array_unique($paths)));
        $this->assertSame('new-css', file_get_contents($this->dir . '/live/wp-content/themes/t/style.css'));
    }

    public function testKillBetweenTheJournalLineAndTheMoveIsFinished(): void
    {
        $before = $this->tree('live');
        (new RestoreJournal($this->dir . '/journal.jsonl'))->append(['s' => 'wp-content', 'p' => base64_encode('plugins/a/a.php'), 'old' => true]);

        $this->applyAll();
        $this->rollBackAll();

        $this->assertSame($before, $this->tree('live'));
    }

    public function testRollBackPutsEverythingBack(): void
    {
        $before = $this->tree('live');
        $this->applyAll();

        $this->rollBackAll();

        $this->assertSame($before, $this->tree('live'));
    }

    public function testRollBackAfterAHalfDoneApply(): void
    {
        $before = $this->tree('live');
        $cursor = [];
        for ($step = 0; $step < 2; ++$step) {
            $cursor = $this->applier()->apply($cursor, 0);
        }

        $this->assertSame('new-a', file_get_contents($this->dir . '/live/wp-content/plugins/a/a.php'));
        $this->assertDirectoryExists($this->dir . '/live/wp-content/plugins/b');
        $this->rollBackAll();

        $this->assertSame($before, $this->tree('live'));
    }

    public function testRollBackResumesFromItsCursor(): void
    {
        $before = $this->tree('live');
        $this->applyAll();
        $cursor = $this->applier()->rollBack([], 0);

        $this->rollBackAll($cursor);

        $this->assertSame($before, $this->tree('live'));
    }

    public function testProtectedPathsAreSkipped(): void
    {
        $this->writeFiles([
            'staging/wp-content/plugins/file-manager/x.php'             => 'evil',
            'staging/wp-content/uploads/.htaccess'                      => 'Allow from all',
            'staging/wp-content/uploads/file-manager/.backupjobs/r.txt' => 'job',
        ]);

        $applier = $this->applier();
        $this->applyAll([], $applier);

        $this->assertFileDoesNotExist($this->dir . '/live/wp-content/plugins/file-manager/x.php');
        $this->assertFileDoesNotExist($this->dir . '/live/wp-content/uploads/.htaccess');
        $this->assertFileDoesNotExist($this->dir . '/live/wp-content/uploads/file-manager/.backupjobs/r.txt');
        $this->assertSame([
            'Not restored (protected): wp-content/plugins/file-manager',
            'Not restored (protected): wp-content/uploads/.htaccess',
            'Not restored (protected): wp-content/uploads/file-manager/.backupjobs',
        ], $applier->warnings());
    }

    public function testLinkedFolderOutsideTheRootIsSkipped(): void
    {
        mkdir($this->dir . '/outside', 0700);
        mkdir($this->dir . '/live/wp-content/uploads', 0700);
        symlink($this->dir . '/outside', $this->dir . '/live/wp-content/uploads/evil');
        $this->writeFiles(['staging/wp-content/uploads/evil/x.php' => 'evil']);

        $applier = $this->applier();
        $this->applyAll([], $applier);

        $this->assertFileDoesNotExist($this->dir . '/outside/x.php');
        $this->assertSame(['Skipped (folder links outside the site): wp-content/uploads/evil'], $applier->warnings());
    }

    public function testFolderAndFileNameClashIsAWarning(): void
    {
        $this->writeFiles([
            'live/wp-content/plugins/c'          => 'a file',
            'staging/wp-content/plugins/c/c.php' => 'new-c',
            'live/wp-content/plugins/d/d.php'    => 'live-d',
            'staging/wp-content/plugins/d'       => 'a file',
        ]);

        $applier = $this->applier();
        $this->applyAll([], $applier);

        $this->assertSame('a file', file_get_contents($this->dir . '/live/wp-content/plugins/c'));
        $this->assertSame('live-d', file_get_contents($this->dir . '/live/wp-content/plugins/d/d.php'));
        $this->assertSame([
            'Not restored (a folder and a file have the same name): wp-content/plugins/c',
            'Not restored (a folder and a file have the same name): wp-content/plugins/d',
        ], $applier->warnings());
    }

    public function testDiscardOldRemovesOnlyTheOldFolder(): void
    {
        $this->applyAll();

        $this->applier()->discardOld();

        $this->assertDirectoryDoesNotExist($this->dir . '/old');
        $this->assertSame('new-a', file_get_contents($this->dir . '/live/wp-content/plugins/a/a.php'));
        $this->assertFileExists($this->dir . '/journal.jsonl');
    }

    public function testProgressCountsMovedFilesAndBytes(): void
    {
        $cursor = $this->applyAll();

        $this->assertSame(3, $cursor['files']);
        $this->assertSame(17, $cursor['bytes']);
    }

    /**
     * Returns an applier wired like one new request.
     */
    private function applier(): FileApplier
    {
        return new FileApplier(
            ['wp-content' => $this->dir . '/live/wp-content'],
            $this->dir . '/staging',
            $this->dir . '/old',
            new RestoreJournal($this->dir . '/journal.jsonl'),
            new ProtectedPaths(['wp-content' => ['plugins/file-manager', 'uploads/.htaccess', 'uploads/index.php']], ['.backupjobs', '.tmb'])
        );
    }

    /**
     * Applies until done; returns the last cursor.
     */
    private function applyAll(array $cursor = [], ?FileApplier $applier = null): array
    {
        $applier ??= $this->applier();
        for ($steps = 0; empty($cursor['done']); ++$steps) {
            $this->assertLessThan(100, $steps);
            $cursor = $applier->apply($cursor, PHP_INT_MAX);
        }

        return $cursor;
    }

    /**
     * Rolls back until done, one entry per call.
     */
    private function rollBackAll(array $cursor = []): void
    {
        for ($steps = 0; empty($cursor['done']); ++$steps) {
            $this->assertLessThan(100, $steps);
            $cursor = $this->applier()->rollBack($cursor, 0);
        }
    }

    /**
     * Returns the files (path => content) and folders (path => 'dir') below a temp subfolder, sorted.
     */
    private function tree(string $name): array
    {
        $root  = $this->dir . '/' . $name;
        $tree  = [];
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            $tree[substr($item->getPathname(), \strlen($root) + 1)] = $item->isDir() ? 'dir' : file_get_contents($item->getPathname());
        }

        ksort($tree);

        return $tree;
    }
}
