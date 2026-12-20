<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud;

use BitApps\FM\Drive\Cloud\CloudItem;
use BitApps\FM\Drive\Cloud\PathResolver;
use PHPUnit\Framework\TestCase;

/**
 * Turning drive paths into service IDs, one listing per folder, with stable names for duplicates.
 *
 * @internal
 *
 * @coversNothing
 */
final class PathResolverTest extends TestCase
{
    /**
     * @var array<string, CloudItem[]>
     */
    private array $folders = [];

    /**
     * @var string[]
     */
    private array $listed = [];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->folders = [
            'root'   => [self::folder('f-docs', 'docs'), self::file('f-a', 'a.txt', 10)],
            'f-docs' => [self::folder('f-2026', '2026')],
            'f-2026' => [self::file('f-r', 'report.pdf', 5)],
        ];
    }

    public function testResolvesNestedPathWithOneListPerFolder(): void
    {
        $paths = $this->resolver();

        $this->assertSame('f-r', $paths->idOf('docs/2026/report.pdf'));
        $this->assertSame('f-2026', $paths->idOf('docs/2026'));
        $this->assertSame('root', $paths->idOf(''));
        $this->assertSame(['root', 'f-docs', 'f-2026'], $this->listed);
    }

    public function testMissingPathIsNull(): void
    {
        $paths = $this->resolver();

        $this->assertNull($paths->idOf('docs/none/report.pdf'));
        $this->assertNull($paths->idOf('a.txt/inside'));
        $this->assertNull($paths->itemOf('nothing'));
    }

    public function testDuplicateNamesGetStableIdSuffixes(): void
    {
        $this->folders['root'] = [
            self::file('zz9999new', 'notes.txt', 1, 300),
            self::file('aa1111old', 'notes.txt', 1, 100),
            self::file('mm5555mid', 'notes.txt', 1, 200),
            self::file('x-plain', 'README', 1, 50),
            self::file('y-plain', 'README', 1, 60),
        ];

        $names = array_keys($this->resolver()->children('root'));

        $this->assertSame(['notes (id:zz9999).txt', 'notes.txt', 'notes (id:mm5555).txt', 'README', 'README (id:y-plai)'], $names);
    }

    public function testRenamingASiblingKeepsTheSuffix(): void
    {
        $this->folders['root'] = [self::file('aa1111old', 'notes.txt', 1, 100), self::file('mm5555mid', 'notes.txt', 1, 200), self::file('zz9999new', 'notes.txt', 1, 300)];
        $before                = $this->resolver()->children('root');

        $this->folders['root'][1] = self::file('mm5555mid', 'renamed.txt', 1, 200);
        $after                    = $this->resolver()->children('root');

        $this->assertSame('zz9999new', $before['notes (id:zz9999).txt']->id());
        $this->assertSame('zz9999new', $after['notes (id:zz9999).txt']->id());
    }

    public function testSuffixCollisionUsesTheWholeId(): void
    {
        $this->folders['root'] = [self::file('abcdef-1', 'n', 1, 1), self::file('abcdef-2', 'n', 1, 2), self::file('abcdef-3', 'n', 1, 3)];

        $this->assertSame(['n', 'n (id:abcdef-2)', 'n (id:abcdef-3)'], array_keys($this->resolver()->children('root')));
    }

    public function testForgetRelistsTheFolder(): void
    {
        $paths = $this->resolver();
        $paths->idOf('docs/2026');

        $paths->forget('docs');
        $paths->idOf('docs/2026');

        $this->assertSame(['root', 'f-docs', 'f-docs'], $this->listed);
    }

    private function resolver(): PathResolver
    {
        return new PathResolver(function (string $folderId): array {
            $this->listed[] = $folderId;

            return $this->folders[$folderId] ?? [];
        }, 'root');
    }

    private static function folder(string $id, string $name): CloudItem
    {
        return new CloudItem($id, $name, true);
    }

    private static function file(string $id, string $name, int $size, int $created = 0): CloudItem
    {
        return new CloudItem($id, $name, false, $size, 0, '', false, $created);
    }
}
