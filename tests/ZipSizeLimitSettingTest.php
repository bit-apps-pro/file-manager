<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Http\Requests\Settings\SettingsUpdateRequest;
use BitApps\FM\Http\Rules\ValidZipSizeLimitRule;
use BitApps\FM\Http\Services\ZipJob\ZipJobError;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\FileManager\FileRoot;
use BitApps\FM\Providers\FileManager\Options;
use BitApps\FM\Providers\FileManager\Zip\ZipDownloadJobs;
use BitApps\FM\Providers\FileManager\Zip\ZipSizeLimit;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\PreferenceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_Mock;

/**
 * B7: the "Max zip download size" setting, its validation, its bytes, and the two places that use it.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipSizeLimitSettingTest extends TestCase
{
    private const TWO_GB = 2147483648;

    /**
     * Defines ABSPATH and sets up WP_Mock.
     */
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
    }

    /**
     * Removes the fake plugin instance and resets WP_Mock.
     */
    protected function tearDown(): void
    {
        (new ReflectionClass(Plugin::class))->setStaticPropertyValue('_instance', null);
        WP_Mock::tearDown();
    }

    /**
     * Values the setting accepts, as JSON numbers or form strings.
     */
    public static function validValues(): array
    {
        return [
            'zero is no limit' => [0],
            'zero as text'     => ['0'],
            'one'              => [1],
            'default'          => [2048],
            'default as text'  => ['2048'],
            'largest'          => [ZipSizeLimit::MAX_MB],
        ];
    }

    #[DataProvider('validValues')]
    public function testValidValuesPass(int|string $value): void
    {
        $this->assertTrue(ZipSizeLimit::isValidMb($value));
        $this->assertTrue((new ValidZipSizeLimitRule())->validate($value));
    }

    /**
     * Values the setting refuses.
     */
    public static function invalidValues(): array
    {
        return [
            'negative'          => [-1],
            'negative as text'  => ['-1'],
            'too big'           => [ZipSizeLimit::MAX_MB + 1],
            'too big as text'   => [(string) (ZipSizeLimit::MAX_MB + 1)],
            'decimal'           => [1.5],
            'decimal as text'   => ['1.5'],
            'whole float'       => [2048.0],
            'word'              => ['abc'],
            'empty'             => [''],
            'missing'           => [null],
            'boolean'           => [true],
            'list'              => [[2048]],
        ];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValuesFail(mixed $value): void
    {
        $this->assertFalse(ZipSizeLimit::isValidMb($value));
        $this->assertFalse((new ValidZipSizeLimitRule())->validate($value));
    }

    public function testRuleMessageNamesTheRange(): void
    {
        $message = (new ValidZipSizeLimitRule())->message();

        $this->assertStringContainsString('from 0 to ' . ZipSizeLimit::MAX_MB, $message);
    }

    public function testSettingsRequestValidatesTheKey(): void
    {
        $request = (new ReflectionClass(SettingsUpdateRequest::class))->newInstanceWithoutConstructor();

        $this->assertSame(['required', ValidZipSizeLimitRule::class], $request->rules()['zip_size_limit_mb']);
    }

    public function testMegabytesBecomeBytes(): void
    {
        $this->assertSame(0, ZipSizeLimit::toBytes(0));
        $this->assertSame(1048576, ZipSizeLimit::toBytes(1));
        $this->assertSame(self::TWO_GB, ZipSizeLimit::toBytes(ZipSizeLimit::DEFAULT_MB));
        $this->assertSame(1099511627776, ZipSizeLimit::toBytes(ZipSizeLimit::MAX_MB));
    }

    public function testMissingOrBrokenValueGivesTheDefault(): void
    {
        $this->assertSame(ZipSizeLimit::DEFAULT_MB, $this->preferences([])->getZipSizeLimitMb());
        $this->assertSame(self::TWO_GB, $this->preferences([])->zipSizeLimitBytes());
        $this->assertSame(ZipSizeLimit::DEFAULT_MB, $this->preferences(['zip_size_limit_mb' => -5])->getZipSizeLimitMb());
        $this->assertSame(ZipSizeLimit::DEFAULT_MB, $this->preferences(['zip_size_limit_mb' => 'x'])->getZipSizeLimitMb());
    }

    public function testStoredValueIsUsed(): void
    {
        $preferences = $this->preferences([]);

        $preferences->setZipSizeLimitMb(100);
        $this->assertSame(100, $preferences->getZipSizeLimitMb());
        $this->assertSame(104857600, $preferences->zipSizeLimitBytes());

        $preferences->setZipSizeLimitMb(ZipSizeLimit::NO_LIMIT);
        $this->assertSame(ZipSizeLimit::NO_LIMIT, $preferences->zipSizeLimitBytes());
    }

    public function testZipJobLimitComesFromTheSetting(): void
    {
        $this->usePreferences(['zip_size_limit_mb' => 100]);

        $this->assertSame(104857600, ZipDownloadJobs::maxZipBytes());
    }

    public function testElFinderGetsTheZipJobLimitOnEveryVolume(): void
    {
        $this->usePreferences(['zip_size_limit_mb' => 100]);
        $options = (new Options())
            ->setRoot(new FileRoot('/a', ''))
            ->setRoot(new FileRoot('/b', ''))
            ->setMaxArcFilesSize(ZipDownloadJobs::maxZipBytes());

        $this->assertSame([104857600, 104857600], array_column($options->getRoots(), 'maxArcFilesSize'));
    }

    public function testNoLimitKeepsElFinderDefaultOnVolumes(): void
    {
        $roots = (new Options())->setRoot(new FileRoot('/a', ''))->setMaxArcFilesSize(ZipSizeLimit::NO_LIMIT)->getRoots();

        $this->assertArrayNotHasKey('maxArcFilesSize', $roots[0]);
    }

    public function testLimitAboveTwoGigabytesKeepsElFinderDefaultOnVolumes(): void
    {
        $this->usePreferences(['zip_size_limit_mb' => 20480]);
        $roots = (new Options())->setRoot(new FileRoot('/a', ''))->setMaxArcFilesSize(ZipDownloadJobs::maxZipBytes())->getRoots();

        $this->assertArrayNotHasKey('maxArcFilesSize', $roots[0]);
        $this->assertSame(20480 * 1048576, ZipDownloadJobs::maxZipBytes());
    }

    public function testNoLimitStaysZeroForTheZipJob(): void
    {
        $this->usePreferences(['zip_size_limit_mb' => 0]);

        $this->assertSame(ZipSizeLimit::NO_LIMIT, ZipDownloadJobs::maxZipBytes());
    }

    public function testVolumesKeepElFinderDefaultWhenNoLimitIsSet(): void
    {
        $roots = (new Options())->setRoot(new FileRoot('/a', ''))->getRoots();

        $this->assertArrayNotHasKey('maxArcFilesSize', $roots[0]);
    }

    public function testTooLargeKeepsTheLimit(): void
    {
        $exception = ZipSourceException::tooLarge(self::TWO_GB);

        $this->assertSame(ZipSourceException::TOO_LARGE, $exception->reason());
        $this->assertSame(self::TWO_GB, $exception->limitBytes());
    }

    public function testTooLargeMessageNamesTheLimit(): void
    {
        WP_Mock::userFunction('size_format', ['args' => [self::TWO_GB], 'return' => '2 GB']);

        $error = ZipJobError::fromException(ZipSourceException::tooLarge(self::TWO_GB));

        $this->assertSame('TOO_LARGE', $error->code());
        $this->assertSame(422, $error->httpStatus());
        $this->assertSame(
            'The selected files are larger than the zip download limit (2 GB). An administrator can change the limit in Settings.',
            $error->message()
        );
    }

    public function testTooLargeMessageWithoutAKnownLimit(): void
    {
        $error = ZipJobError::fromException(new ZipSourceException(ZipSourceException::TOO_LARGE));

        $this->assertSame(
            'The selected files are larger than the zip download limit. An administrator can change the limit in Settings.',
            $error->message()
        );
    }

    /**
     * Returns preferences holding the given stored values, without reading the database.
     */
    private function preferences(array $stored): PreferenceProvider
    {
        $preferences              = (new ReflectionClass(PreferenceProvider::class))->newInstanceWithoutConstructor();
        $preferences->preferences = $stored;

        return $preferences;
    }

    /**
     * Makes Plugin::instance()->preferences() return preferences holding the given stored values.
     */
    private function usePreferences(array $stored): void
    {
        $pluginClass = new ReflectionClass(Plugin::class);
        $plugin      = $pluginClass->newInstanceWithoutConstructor();
        $pluginClass->getProperty('_container')->setValue($plugin, ['preferences' => $this->preferences($stored)]);
        $pluginClass->setStaticPropertyValue('_instance', $plugin);
    }
}
