<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Live;

use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Drive\CurlHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Drive/CurlHttpTransport.php';

/**
 * The S3 storage against a real S3-compatible server; skipped unless BITFM_S3_LIVE_* is set (see llm-tools minio-test-up.sh).
 *
 * @internal
 *
 * @coversNothing
 */
final class S3LiveTest extends TestCase
{
    private const BIG_FILE_BYTES = 20 * 1024 * 1024;

    private string $root;

    private string $tmp;

    protected function setUp(): void
    {
        if (getenv('BITFM_S3_LIVE_ENDPOINT') === false) {
            $this->markTestSkipped('Set BITFM_S3_LIVE_* (start one with minio-test-up.sh) to run the live S3 tests.');
        }

        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->root = 'live-' . bin2hex(random_bytes(4));
        $this->tmp  = sys_get_temp_dir() . '/bfm-live-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        if (!isset($this->root)) {
            return;
        }

        $this->storage()->deleteFolder($this->root);
        array_map('unlink', glob($this->tmp . '/*') ?: []);
        rmdir($this->tmp);
    }

    public function testFullFileCycle(): void
    {
        $storage = $this->storage();
        $big     = $this->file('big.bin', random_bytes(self::BIG_FILE_BYTES));

        $storage->makeFolder($this->root . '/docs');
        $storage->write($this->root . '/docs/a.txt', $this->file('a.txt', 'hello'));
        $storage->write($this->root . '/big.bin', $big);

        $this->assertEqualsCanonicalizing(['big.bin', 'docs'], self::names($storage->list($this->root)));
        $this->assertSame(self::BIG_FILE_BYTES, $storage->stat($this->root . '/big.bin')->size());

        $storage->download($this->root . '/big.bin', $this->tmp . '/big.copy');
        $this->assertSame(hash_file('sha256', $big), hash_file('sha256', $this->tmp . '/big.copy'));

        $storage->copy($this->root . '/docs/a.txt', $this->root . '/docs/b.txt');
        $storage->move($this->root . '/docs/b.txt', $this->root . '/c.txt');
        $this->assertNull($storage->stat($this->root . '/docs/b.txt'));
        $this->assertSame(5, $storage->stat($this->root . '/c.txt')->size());

        $storage->delete($this->root . '/c.txt');
        $storage->deleteFolder($this->root . '/docs');
        $this->assertSame(['big.bin'], self::names($storage->list($this->root)));
    }

    public function testWrongSecretGivesAccessDenied(): void
    {
        try {
            $this->storage('wrong-secret-key')->test();
            $this->fail('A wrong secret must be refused.');
        } catch (StorageException $e) {
            $this->assertSame(403, $e->status());
            $this->assertStringNotContainsString('wrong-secret-key', $e->getMessage());
        }
    }

    public function testOddNamesRoundTrip(): void
    {
        $storage = $this->storage();

        $storage->write($this->root . '/a b/ü+%.txt', $this->file('odd.txt', 'odd'));
        $storage->download($this->root . '/a b/ü+%.txt', $this->tmp . '/odd.copy');

        $this->assertSame(['ü+%.txt'], self::names($storage->list($this->root . '/a b')));
        $this->assertSame('odd', file_get_contents($this->tmp . '/odd.copy'));
    }

    private function storage(?string $secretKey = null): Storage
    {
        $settings = [
            'endpoint'      => getenv('BITFM_S3_LIVE_ENDPOINT'),
            'region'        => getenv('BITFM_S3_LIVE_REGION') ?: 'us-east-1',
            'bucket'        => getenv('BITFM_S3_LIVE_BUCKET'),
            'pathStyle'     => true,
            'allowInsecure' => true,
        ];
        $secrets = ['accessKey' => getenv('BITFM_S3_LIVE_ACCESS_KEY'), 'secretKey' => $secretKey ?? getenv('BITFM_S3_LIVE_SECRET_KEY')];

        return (new StorageFactory(new SecretBox('live'), static fn (bool $insecure): CurlHttpTransport => new CurlHttpTransport()))
            ->forSettings('s3', $settings, $secrets);
    }

    private function file(string $name, string $content): string
    {
        file_put_contents($this->tmp . '/' . $name, $content);

        return $this->tmp . '/' . $name;
    }

    /**
     * @param StorageItem[] $items
     *
     * @return string[]
     */
    private static function names(array $items): array
    {
        return array_map(static fn (StorageItem $item): string => $item->name(), $items);
    }
}
