<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Backup\ManifestSignature;
use BitApps\FM\Backup\Restore\RestoreCheck;
use BitApps\FM\Backup\Restore\RestoreOptions;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestoreFixtures.php';

/**
 * Refusals before a restore starts: multisite, another site, a newer format, another table prefix, a changed backup, a full disk.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreCheckTest extends TestCase
{
    private const MB = 1048576;

    private array $site;

    private float $free;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->site = ['multisite' => false, 'siteUrl' => 'https://example.com/blog', 'tablePrefix' => 'wp_'];
        $this->free = 1024 * self::MB;
    }

    public function testSignedBackupOfThisSitePasses(): void
    {
        $this->check()->assertCanRestore(RestoreFixtures::signed(), $this->options(RestoreFixtures::signed()), '');

        $this->addToAssertionCount(1);
    }

    public function testMultisiteIsRefused(): void
    {
        $this->site['multisite'] = true;

        $this->assertRefused('Restore is not available on multisite.', RestoreFixtures::signed());
    }

    public function testAnotherSiteIsRefused(): void
    {
        $this->assertRefused('This backup is from another site (other.example/blog). Restore it only on that site.', RestoreFixtures::signed(['siteUrl' => 'https://other.example/blog']));
    }

    public function testAnotherPathIsAnotherSite(): void
    {
        $this->assertRefused('This backup is from another site (example.com/shop). Restore it only on that site.', RestoreFixtures::signed(['siteUrl' => 'https://example.com/shop']));
    }

    public function testHttpAndHttpsAreTheSameSite(): void
    {
        $manifest = RestoreFixtures::signed(['siteUrl' => 'http://EXAMPLE.com/blog']);

        $this->check()->assertCanRestore($manifest, $this->options($manifest), '');

        $this->assertTrue($this->check()->isSameSite($manifest));
    }

    public function testTrailingSlashIsIgnored(): void
    {
        $this->site['siteUrl'] = 'https://example.com/blog/';

        $this->assertTrue($this->check()->isSameSite(RestoreFixtures::signed()));
    }

    public function testNewerFormatIsRefused(): void
    {
        $newer = Manifest::fromJson((string) json_encode(['format' => Manifest::NEWEST_FORMAT + 1] + RestoreFixtures::signed()->toArray()));

        $this->assertRefused('This backup was made by a newer version of Bit File Manager. Update the plugin first.', $newer);
    }

    public function testOtherTablePrefixIsRefused(): void
    {
        $this->site['tablePrefix'] = 'wpx_';

        $this->assertRefused('This backup uses the table prefix wp_, but this site uses wpx_.', RestoreFixtures::signed());
    }

    public function testUnsignedBackupNeedsTrustAndTheTypedId(): void
    {
        $manifest = RestoreFixtures::unsigned();
        $message  = 'This backup was changed or was made with other site keys. Type the backup ID to restore it anyway.';

        $this->assertRefused($message, $manifest, RestoreOptions::fromInput(['trustUnsigned' => true], $manifest), 'wrong');
        $this->assertRefused($message, $manifest, RestoreOptions::fromInput([], $manifest), RestoreFixtures::ID);
        $this->check()->assertCanRestore($manifest, RestoreOptions::fromInput(['trustUnsigned' => true], $manifest), RestoreFixtures::ID);
    }

    public function testSignedBackupNeedsNoTypedId(): void
    {
        $this->assertTrue($this->check()->isSigned(RestoreFixtures::signed()));
        $this->assertFalse($this->check()->isSigned(RestoreFixtures::unsigned()));
    }

    public function testFullDiskIsRefused(): void
    {
        $this->free = 50 * self::MB;

        $this->assertRefused('Not enough free disk space. The restore needs about 51 MB.', RestoreFixtures::signed());
    }

    public function testDiskNeedCountsOnlyTheChosenParts(): void
    {
        $manifest = RestoreFixtures::signed();

        $this->assertSame(400 + 100 + 50 * self::MB, $this->check()->neededBytes($manifest, RestoreOptions::fromInput(['files' => false], $manifest)));
        $this->assertSame(400 + 500 + 250 + 300 + 50 * self::MB, $this->check()->neededBytes($manifest, RestoreOptions::fromInput([], $manifest)));
    }

    public function testDiskNeedUsesPartSizesWhenRawBytesIsMissing(): void
    {
        $parts = array_map(static function (array $part): array {
            unset($part['rawBytes']);

            return $part;
        }, RestoreFixtures::fields()['parts']);
        $manifest = RestoreFixtures::signed(['parts' => $parts]);

        $this->assertSame(100 + 300 + 200 + 300 + 50 * self::MB, $this->check()->neededBytes($manifest, RestoreOptions::fromInput([], $manifest)));
    }

    private function check(): RestoreCheck
    {
        return new RestoreCheck(fn (): array => $this->site, new ManifestSignature(RestoreFixtures::SALT), fn (): float => $this->free);
    }

    private function options(Manifest $manifest): RestoreOptions
    {
        return RestoreOptions::fromInput([], $manifest);
    }

    private function assertRefused(string $message, Manifest $manifest, ?RestoreOptions $options = null, string $typedId = ''): void
    {
        try {
            $this->check()->assertCanRestore($manifest, $options ?? $this->options($manifest), $typedId);
            $this->fail('The restore was not refused.');
        } catch (BackupRefused $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
