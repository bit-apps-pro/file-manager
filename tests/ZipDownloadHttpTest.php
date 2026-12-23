<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Http\Rules\ValidZipTargetsRule;
use BitApps\FM\Http\Services\ZipJob\ByteRange;
use BitApps\FM\Http\Services\ZipJob\ContentDisposition;
use BitApps\FM\Http\Services\ZipJob\UnsatisfiableRangeException;
use BitApps\FM\Http\Services\ZipJob\ZipJobError;
use BitApps\FM\Providers\FileManager\Zip\ZipJobException;
use BitApps\FM\Providers\FileManager\Zip\ZipName;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use WP_Mock;

/**
 * B3e / S11: Range parsing, the download header, the zip name, the input rule and the error answers.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipDownloadHttpTest extends TestCase
{
    private const SIZE = 1000;

    /**
     * Defines ABSPATH and sets up WP_Mock.
     */
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        WP_Mock::userFunction('wp_sprintf', ['return' => static fn (string $format, ...$args) => vsprintf($format, $args)]);
    }

    /**
     * Resets WP_Mock.
     */
    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    /**
     * Range headers and the [first, length] they select in a 1000-byte file.
     */
    public static function satisfiableRanges(): array
    {
        return [
            'first ten'         => ['bytes=0-9', 0, 10],
            'middle'            => ['bytes=500-599', 500, 100],
            'open ended'        => ['bytes=990-', 990, 10],
            'last byte only'    => ['bytes=999-999', 999, 1],
            'end past the file' => ['bytes=900-5000', 900, 100],
            'suffix'            => ['bytes=-100', 900, 100],
            'suffix too long'   => ['bytes=-5000', 0, 1000],
            'spaces around'     => [' bytes=0-0 ', 0, 1],
        ];
    }

    #[DataProvider('satisfiableRanges')]
    public function testSatisfiableRange(string $header, int $first, int $length): void
    {
        $range = ByteRange::fromHeader($header, self::SIZE);

        $this->assertSame($first, $range->first());
        $this->assertSame($length, $range->length());
        $this->assertSame('bytes ' . $first . '-' . ($first + $length - 1) . '/' . self::SIZE, $range->contentRange(self::SIZE));
    }

    /**
     * Headers that mean "send the whole file".
     */
    public static function wholeFileHeaders(): array
    {
        return [
            'no header'     => [''],
            'several'       => ['bytes=0-9,20-29'],
            'other unit'    => ['items=0-9'],
            'no numbers'    => ['bytes=-'],
            'garbage'       => ['bytes=abc'],
            'negative'      => ['bytes=-5-9'],
            'missing equal' => ['bytes 0-9'],
        ];
    }

    #[DataProvider('wholeFileHeaders')]
    public function testHeaderForTheWholeFile(string $header): void
    {
        $this->assertNull(ByteRange::fromHeader($header, self::SIZE));
    }

    /**
     * Ranges that no byte of a 1000-byte file can satisfy.
     */
    public static function unsatisfiableRanges(): array
    {
        return [
            'starts at the end'  => ['bytes=1000-'],
            'starts past it'     => ['bytes=5000-6000'],
            'ends before start'  => ['bytes=9-0'],
            'empty suffix'       => ['bytes=-0'],
            'huge start'         => ['bytes=99999999999999999999999-'],
        ];
    }

    #[DataProvider('unsatisfiableRanges')]
    public function testUnsatisfiableRange(string $header): void
    {
        $this->expectException(UnsatisfiableRangeException::class);

        ByteRange::fromHeader($header, self::SIZE);
    }

    public function testAnyRangeOfAnEmptyFileIsUnsatisfiable(): void
    {
        $this->expectException(UnsatisfiableRangeException::class);

        ByteRange::fromHeader('bytes=-10', 0);
    }

    /**
     * File names and the Content-Disposition they must give.
     */
    public static function dispositions(): array
    {
        return [
            'plain'        => ['photos.zip', 'attachment; filename="photos.zip"; filename*=UTF-8\'\'photos.zip'],
            'quotes'       => ['a"b".zip', 'attachment; filename="ab.zip"; filename*=UTF-8\'\'ab.zip'],
            'CR LF'        => ["a\r\nSet-Cookie: x=1.zip", 'attachment; filename="aSet-Cookie: x=1.zip"; filename*=UTF-8\'\'aSet-Cookie%3A%20x%3D1.zip'],
            'slashes'      => ['..\\..\\a/b.zip', 'attachment; filename=".._.._a_b.zip"; filename*=UTF-8\'\'.._.._a_b.zip'],
            'UTF-8'        => ['Fotos ü 写真.zip', 'attachment; filename="Fotos _ __.zip"; filename*=UTF-8\'\'Fotos%20%C3%BC%20%E5%86%99%E7%9C%9F.zip'],
            'percent'      => ['100%.zip', 'attachment; filename="100_.zip"; filename*=UTF-8\'\'100%25.zip'],
            'quote in *'   => ["it's.zip", 'attachment; filename="it\'s.zip"; filename*=UTF-8\'\'it%27s.zip'],
            'invalid UTF8' => ["a\xFFb.zip", 'attachment; filename="a_b.zip"; filename*=UTF-8\'\'a_b.zip'],
            'empty'        => ["\r\n", 'attachment; filename="download.zip"; filename*=UTF-8\'\'download.zip'],
        ];
    }

    #[DataProvider('dispositions')]
    public function testContentDispositionIsSafe(string $fileName, string $expected): void
    {
        $this->assertSame($expected, ContentDisposition::attachment($fileName));
    }

    /**
     * Targets (path => folder?) and the zip name they give, with the volume root at /r.
     */
    public static function zipNames(): array
    {
        return [
            'one file'             => [['/r/docs/a.txt' => false], 'a.txt.zip'],
            'one folder'           => [['/r/docs/photos' => true], 'photos.zip'],
            'several, one parent'  => [['/r/docs/a.txt' => false, '/r/docs/b.txt' => false], 'docs.zip'],
            'several in the root'  => [['/r/a.txt' => false, '/r/b.txt' => false], 'files.zip'],
            'several parents'      => [['/r/x/a.txt' => false, '/r/y/b.txt' => false], 'files.zip'],
            'control characters'   => [["/r/a\nb\x01.txt" => false], 'a_b_.txt.zip'],
            'invalid UTF-8 parent' => [["/r/d\xFF/a" => false, "/r/d\xFF/b" => false], 'd_.zip'],
            'UTF-8 kept'           => [['/r/写真' => true], '写真.zip'],
            'long name cut'        => [['/r/' . str_repeat('ü', 150) => true], str_repeat('ü', ZipName::MAX_CHARACTERS) . '.zip'],
        ];
    }

    #[DataProvider('zipNames')]
    public function testZipNameComesFromTheTargets(array $targets, string $expected): void
    {
        $entries = [];
        foreach ($targets as $path => $isFolder) {
            $entries[] = new ZipSourceEntry(basename($path), $path, 0, 0, $isFolder);
        }

        $this->assertSame($expected, ZipName::forTargets($entries, '/r/'));
    }

    /**
     * Target lists and whether the input rule accepts them.
     */
    public static function targetLists(): array
    {
        return [
            'one hash'         => [['l1_Lw'], true],
            'several'          => [['l1_YQ', 'BitAppsFm2_ZG9jcy9h.Yi1j'], true],
            'most allowed'     => [array_fill(0, ValidZipTargetsRule::MAX_TARGETS, 'l1_YQ'), true],
            'too many'         => [array_fill(0, ValidZipTargetsRule::MAX_TARGETS + 1, 'l1_YQ'), false],
            'empty'            => [[], false],
            'not a list'       => ['l1_YQ', false],
            'keyed'            => [['a' => 'l1_YQ'], false],
            'not text'         => [[12], false],
            'empty hash'       => [[''], false],
            'path-like'        => [['../etc/passwd'], false],
            'space'            => [['l1 YQ'], false],
            'too long'         => [[str_repeat('a', ValidZipTargetsRule::MAX_HASH_LENGTH + 1)], false],
            'longest accepted' => [[str_repeat('a', ValidZipTargetsRule::MAX_HASH_LENGTH)], true],
        ];
    }

    #[DataProvider('targetLists')]
    public function testTargetsRule($targets, bool $valid): void
    {
        $rule = new ValidZipTargetsRule();

        $this->assertSame($valid, $rule->validate($targets));
        $this->assertStringContainsString((string) ValidZipTargetsRule::MAX_TARGETS, $rule->message());
    }

    /**
     * Every typed failure and the HTTP status and code it must give.
     */
    public static function errorAnswers(): array
    {
        return [
            'not supported'  => [new ZipSourceException(ZipSourceException::NOT_SUPPORTED), 422, 'NOT_SUPPORTED'],
            'no permission'  => [new ZipSourceException(ZipSourceException::NO_PERMISSION), 403, 'NO_PERMISSION'],
            'mixed volumes'  => [new ZipSourceException(ZipSourceException::MIXED_VOLUMES), 422, 'MIXED_VOLUMES'],
            'source missing' => [new ZipSourceException(ZipSourceException::NOT_FOUND), 404, 'NOT_FOUND'],
            'too large'      => [new ZipSourceException(ZipSourceException::TOO_LARGE), 422, 'TOO_LARGE'],
            'invalid id'     => [new ZipJobException(ZipJobException::INVALID_ID), 400, 'INVALID_ID'],
            'job missing'    => [new ZipJobException(ZipJobException::NOT_FOUND), 404, 'JOB_NOT_FOUND'],
            'busy'           => [new ZipJobException(ZipJobException::BUSY), 409, 'BUSY'],
            'site busy'      => [new ZipJobException(ZipJobException::SITE_BUSY), 429, 'SITE_BUSY'],
            'no space'       => [new ZipJobException(ZipJobException::NO_SPACE), 507, 'NO_SPACE'],
            'not finished'   => [new ZipJobException(ZipJobException::NOT_FINISHED), 409, 'NOT_FINISHED'],
            'writer failure' => [new ZipWriterException('Short read in /var/www/secret/a.txt'), 500, 'FAILED'],
        ];
    }

    #[DataProvider('errorAnswers')]
    public function testEveryFailureHasAStatusCodeAndAPathFreeMessage(Throwable $exception, int $status, string $code): void
    {
        $error = ZipJobError::fromException($exception);

        $this->assertSame($status, $error->httpStatus());
        $this->assertSame($code, $error->code());
        $this->assertNotSame('', $error->message());
        $this->assertStringNotContainsString('/', $error->message());
    }

    public function testConnectorPermissionMessageIsKept(): void
    {
        $error = ZipJobError::fromException(new ZipSourceException(ZipSourceException::NO_PERMISSION, "You don't have permission to download files here."));

        $this->assertSame("You don't have permission to download files here.", $error->message());
    }

    public function testOtherSourceTextsAreReplaced(): void
    {
        $error = ZipJobError::fromException(new ZipSourceException(ZipSourceException::NOT_FOUND, '/var/www/a.txt'));

        $this->assertSame('Some selected files no longer exist or cannot be read.', $error->message());
    }
}
