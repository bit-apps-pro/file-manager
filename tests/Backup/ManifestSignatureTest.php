<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Manifest;
use BitApps\FM\Backup\ManifestSignature;
use PHPUnit\Framework\TestCase;

/**
 * The manifest signature: an HMAC over the manifest with a key from the site's salt.
 *
 * @internal
 *
 * @coversNothing
 */
final class ManifestSignatureTest extends TestCase
{
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testSignedManifestVerifies(): void
    {
        $signature = new ManifestSignature('site-salt');

        $manifest = Manifest::build(self::fields())->signedWith($signature);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}\z/', $manifest->signature());
        $this->assertTrue($signature->verify(Manifest::fromJson($manifest->toJson())));
    }

    public function testChangedPartHashFailsVerify(): void
    {
        $signature = new ManifestSignature('site-salt');
        $data      = Manifest::build(self::fields())->signedWith($signature)->toArray();

        $data['parts'][0]['sha256'] = str_repeat('b', 64);

        $this->assertFalse($signature->verify(Manifest::fromJson(json_encode($data))));
    }

    public function testKeyOrderDoesNotMatter(): void
    {
        $signature = new ManifestSignature('site-salt');
        $data      = Manifest::build(self::fields())->signedWith($signature)->toArray();

        $reordered          = array_reverse($data, true);
        $reordered['parts'] = array_map(static fn (array $part): array => array_reverse($part, true), $data['parts']);

        $this->assertTrue($signature->verify(Manifest::fromJson(json_encode($reordered))));
    }

    public function testOtherSaltFailsVerify(): void
    {
        $manifest = Manifest::build(self::fields())->signedWith(new ManifestSignature('site-salt'));

        $this->assertFalse((new ManifestSignature('other-salt'))->verify($manifest));
    }

    public function testMissingSignatureFailsVerify(): void
    {
        $manifest = Manifest::build(self::fields());

        $this->assertSame('', $manifest->signature());
        $this->assertFalse((new ManifestSignature('site-salt'))->verify($manifest));
    }

    private static function fields(): array
    {
        return [
            'id'           => '20261220-153000-a1b2c3',
            'createdAt'    => '2026-12-20T15:30:00Z',
            'siteUrl'      => 'https://example.com/blog',
            'tablePrefix'  => 'wp_',
            'contents'     => ['database' => true, 'files' => true],
            'parts'        => [
                ['file' => 'database-001.zip', 'source' => 'database', 'size' => 10, 'sha256' => self::SHA, 'rawBytes' => 40],
                ['file' => 'wp-content-001.zip', 'source' => 'wp-content', 'size' => 20, 'sha256' => self::SHA, 'rawBytes' => 25],
            ],
            'tables'       => [['name' => 'wp_posts', 'type' => 'table', 'rows' => 3]],
            'warnings'     => ['Skipped (cannot read): wp-content/ü/x'],
            'warningCount' => 1,
        ];
    }
}
