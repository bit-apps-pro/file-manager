<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\ZipEntryName;
use BitApps\FM\Providers\FileManager\Zip\ZipRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zip entry name cleaning (S7) and header fields that depend on the name and size.
 *
 * @internal
 *
 * @coversNothing
 */
class ZipEntryNameTest extends TestCase
{
    private const FLAGS_OFFSET = 6;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    #[DataProvider('refusedNames')]
    public function testUnsafeNamesAreRefused(string $name, bool $isFolder): void
    {
        $this->expectException(ZipWriterException::class);
        ZipEntryName::clean($name, $isFolder);
    }

    public static function refusedNames(): array
    {
        return [
            'parent'                => ['../x', false],
            'parent in the middle'  => ['a/../../b', false],
            'parent at the end'     => ['a/..', true],
            'absolute'              => ['/abs', false],
            'empty'                 => ['', false],
            'only a slash folder'   => ['/', true],
            'dot'                   => ['.', false],
            'dot part'              => ['a/./b', false],
            'empty part'            => ['a//b', false],
            'trailing slash file'   => ['a/', false],
            'newline then parent'   => ["a\n/../b", false],
        ];
    }

    #[DataProvider('cleanedNames')]
    public function testUnsafeCharactersAreReplaced(string $name, bool $isFolder, string $expected): void
    {
        $this->assertSame($expected, ZipEntryName::clean($name, $isFolder));
    }

    public static function cleanedNames(): array
    {
        return [
            'plain'              => ['docs/a.txt', false, 'docs/a.txt'],
            'folder gets slash'  => ['docs/sub', true, 'docs/sub/'],
            'folder keeps slash' => ['docs/sub/', true, 'docs/sub/'],
            'backslash'          => ['..\\..\\evil.bat', false, '.._.._evil.bat'],
            'newline'            => ["a\nb.txt", false, 'a_b.txt'],
            'tab and delete'     => ["a\tb\x7f.txt", false, 'a_b_.txt'],
            'null byte'          => ["a\0.php", false, 'a_.php'],
            'drive letter'       => ['C:/Windows/x.txt', false, 'C_/Windows/x.txt'],
            'colon later'        => ['notes/10:30.txt', false, 'notes/10:30.txt'],
            'utf8 kept'          => ['fotos/ümlaut ✓.jpg', false, 'fotos/ümlaut ✓.jpg'],
            'dots in a name'     => ['a/..b/c..', false, 'a/..b/c..'],
        ];
    }

    public function testTooLongNameIsRefused(): void
    {
        $this->expectException(ZipWriterException::class);
        ZipEntryName::clean(str_repeat('a', ZipEntryName::MAX_LENGTH + 1), false);
    }

    public function testUtf8FlagIsSetOnlyForValidUtf8(): void
    {
        $records = new ZipRecords();

        $this->assertSame(0x0800, $this->flagsOf($records, 'ümlaut.txt'));
        $this->assertSame(0x0800, $this->flagsOf($records, 'plain.txt'));
        $this->assertSame(0, $this->flagsOf($records, "latin1-\xFC.txt"));
    }

    public function testFolderWithSizeIsRefused(): void
    {
        $this->expectException(ZipWriterException::class);
        new ZipSourceEntry('dir', '/x', 10, 0, true);
    }

    public function testDefaultLocalZip64StartsAt0xF0000000(): void
    {
        $records = new ZipRecords();

        $this->assertFalse($records->needsLocalZip64(0xF0000000 - 1));
        $this->assertTrue($records->needsLocalZip64(0xF0000000));
    }

    public function testEndRecordsUseZip64FromEntryCount65535(): void
    {
        $records = new ZipRecords();

        $this->assertSame(22, \strlen($records->endRecords(65534, 100, 100)));
        $this->assertSame(98, \strlen($records->endRecords(65535, 100, 100)));
        $this->assertSame(98, \strlen($records->endRecords(1, 0xFFFFFFFF, 100)));
    }

    public function testThresholdOutsideRangeIsRefused(): void
    {
        $this->expectException(ZipWriterException::class);
        new ZipRecords(0x100000000);
    }

    /** Returns the general purpose flags of a local header for a name. */
    private function flagsOf(ZipRecords $records, string $name): int
    {
        $header = $records->localHeader(new ZipSourceEntry($name, '/x', 1, 0, false), 8, false);

        return unpack('v', substr($header, self::FLAGS_OFFSET, 2))[1];
    }
}
