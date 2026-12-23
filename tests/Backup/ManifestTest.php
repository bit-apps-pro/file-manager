<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Encryption\KeyParams;
use BitApps\FM\Backup\Manifest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The backup manifest: built last, read back from the drive as untrusted input.
 *
 * @internal
 *
 * @coversNothing
 */
final class ManifestTest extends TestCase
{
    private const SHA = 'aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404';

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testJsonRoundTrip(): void
    {
        $manifest = Manifest::build(self::fields());
        $read     = Manifest::fromJson($manifest->toJson());

        $this->assertSame($manifest->toArray(), $read->toArray());
        $this->assertSame(1, $read->format());
        $this->assertFalse($read->toArray()['encrypted']);
        $this->assertSame('20261220-153000-a1b2c3', $read->id());
        $this->assertSame(30, $read->totalSize());
        $this->assertSame(['database-001.zip', 'wp-content-001.zip'], array_column($read->parts(), 'file'));
        $this->assertStringNotContainsString('\\/', $manifest->toJson());
    }

    public static function badParts(): array
    {
        return [
            'parent'        => ['../x.zip'],
            'after part'    => ['wp-content-001.zip/..'],
            'sub folder'    => ['a/b.zip'],
            'other site'    => ['../../other-site/20261220-153000-a1b2c3/database-001.zip'],
            'core part'     => ['core-001.zip'],
            'config part'   => ['config-001.zip'],
        ];
    }

    public function testCoreOrConfigPartIsRefused(): void
    {
        $fields                       = self::fields();
        $fields['parts'][0]['source'] = 'core';
        $fields['parts'][0]['file']   = 'core-001.zip';

        $this->expectException(InvalidArgumentException::class);
        Manifest::fromJson(json_encode($fields + ['format' => 1]));
    }

    #[DataProvider('badParts')]
    public function testRefusesBadPartName(string $file): void
    {
        $fields                     = self::fields();
        $fields['parts'][0]['file'] = $file;

        $this->expectException(InvalidArgumentException::class);
        Manifest::fromJson(json_encode($fields + ['format' => 1]));
    }

    public function testRefusesBadId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Manifest::fromJson(json_encode(['id' => '../x'] + self::fields() + ['format' => 1]));
    }

    public static function badJson(): array
    {
        return [
            'not json'       => ['{'],
            'not an object'  => ['[1]'],
            'format text'    => [json_encode(['format' => '1'] + self::fields())],
            'bad sha'        => [json_encode(['format' => 1, 'parts' => [['file' => 'database-001.zip', 'source' => 'database', 'size' => 1, 'sha256' => 'xyz']]] + self::fields())],
            'negative size'  => [json_encode(['format' => 1, 'parts' => [['file' => 'database-001.zip', 'source' => 'database', 'size' => -1, 'sha256' => self::SHA]]] + self::fields())],
        ];
    }

    #[DataProvider('badJson')]
    public function testRefusesBrokenManifests(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        Manifest::fromJson($json);
    }

    public function testWarningsCappedWithCount(): void
    {
        $fields                 = self::fields();
        $fields['warnings']     = array_fill(0, 250, 'Skipped link: wp-content/x');
        $fields['warningCount'] = 260;

        $manifest = Manifest::build($fields);

        $this->assertCount(Manifest::MAX_WARNINGS, $manifest->toArray()['warnings']);
        $this->assertSame(260, $manifest->warningCount());
    }

    public function testEncryptedManifestHasFormat2AndItsBlock(): void
    {
        $fields = self::encryptedFields();
        $read   = Manifest::fromJson(Manifest::build($fields)->toJson());

        $this->assertSame(Manifest::FORMAT_ENCRYPTED, $read->format());
        $this->assertTrue($read->isEncrypted());
        $this->assertSame($fields['encryption'], $read->keyParams()->toArray());
    }

    public function testPlainManifestStaysFormat1(): void
    {
        $manifest = Manifest::build(self::fields());

        $this->assertSame(1, $manifest->format());
        $this->assertFalse($manifest->isEncrypted());
        $this->assertNull($manifest->keyParams());
        $this->assertArrayNotHasKey('encryption', $manifest->toArray());
    }

    public function testRefusesEncryptedManifestWithPlainPartName(): void
    {
        $fields                     = self::encryptedFields();
        $fields['parts'][0]['file'] = 'database-001.zip';

        $this->expectException(InvalidArgumentException::class);

        Manifest::fromJson(Manifest::build($fields)->toJson());
    }

    public function testRefusesPlainManifestWithEncryptedPartName(): void
    {
        $fields                     = self::fields();
        $fields['parts'][0]['file'] = 'database-001.zip.enc';

        $this->expectException(InvalidArgumentException::class);

        Manifest::build($fields);
    }

    public function testRefusesEncryptedFlagWithoutBlock(): void
    {
        $data              = Manifest::build(self::encryptedFields())->toArray();
        unset($data['encryption']);

        $this->expectException(InvalidArgumentException::class);

        Manifest::fromJson((string) json_encode($data));
    }

    public function testRefusesBlockOnAPlainManifest(): void
    {
        $data               = Manifest::build(self::fields())->toArray();
        $data['encryption'] = self::encryptedFields()['encryption'];

        $this->expectException(InvalidArgumentException::class);

        Manifest::fromJson((string) json_encode($data));
    }

    public function testSignatureMustBeHex(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Manifest::fromJson(json_encode(['format' => 1, 'signature' => 'not-hex'] + self::fields()));
    }

    public function testRawBytesIsNullWhenAPartLacksIt(): void
    {
        $fields                         = self::fields();
        $fields['parts'][0]['rawBytes'] = 40;

        $this->assertNull(Manifest::build($fields)->rawBytes());

        $fields['parts'][1]['rawBytes'] = 25;
        $this->assertSame(65, Manifest::build($fields)->rawBytes());
    }

    public function testRawBytesMustBeANonNegativeInteger(): void
    {
        $fields                         = self::fields();
        $fields['parts'][0]['rawBytes'] = -1;

        $this->expectException(InvalidArgumentException::class);
        Manifest::build($fields);
    }

    public function testSiteFactsAreRead(): void
    {
        $manifest = Manifest::build(self::fields());

        $this->assertSame(['https://example.com/blog', 'wp_', '6.9'], [$manifest->siteUrl(), $manifest->tablePrefix(), $manifest->wordpressVersion()]);
        $this->assertSame([['name' => 'wp_posts', 'type' => 'table', 'rows' => 3]], $manifest->tables());
    }

    public function testNewerFormatStillLists(): void
    {
        $this->assertSame(7, Manifest::fromJson(json_encode(['format' => 7] + self::fields()))->format());
    }

    /**
     * Returns the test fields of an encrypted backup: .enc parts and a valid encryption block.
     */
    private static function encryptedFields(): array
    {
        $fields               = self::fields();
        $fields['encryption'] = KeyParams::create()->withKeyCheck(str_repeat('k', 32))->toArray();
        foreach ($fields['parts'] as $index => $part) {
            $fields['parts'][$index]['file'] = $part['file'] . '.enc';
        }

        return $fields;
    }

    private static function fields(): array
    {
        return [
            'id'           => '20261220-153000-a1b2c3',
            'createdAt'    => '2026-12-20T15:30:00Z',
            'finishedAt'   => '2026-12-20T15:40:00Z',
            'siteUrl'      => 'https://example.com/blog',
            'wordpress'    => '6.9',
            'php'          => '8.3.1',
            'plugin'       => '7.1',
            'tablePrefix'  => 'wp_',
            'dbCharset'    => 'utf8mb4',
            'dbCollate'    => 'utf8mb4_unicode_ci',
            'contents'     => ['database' => true, 'files' => true],
            'parts'        => [
                ['file' => 'database-001.zip', 'source' => 'database', 'size' => 10, 'sha256' => self::SHA],
                ['file' => 'wp-content-001.zip', 'source' => 'wp-content', 'size' => 20, 'sha256' => self::SHA],
            ],
            'tables'       => [['name' => 'wp_posts', 'type' => 'table', 'rows' => 3]],
            'fileCount'    => 12,
            'skip'         => ['*.log'],
            'warnings'     => [],
            'warningCount' => 0,
        ];
    }
}
