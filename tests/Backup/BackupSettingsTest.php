<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Saved backup settings (part size, skip patterns) and the options of one backup.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupSettingsTest extends TestCase
{
    private array $stored = [];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        $this->stored = [];
        WP_Mock::userFunction('get_option')->andReturnUsing(fn (string $name, $default = false) => $this->stored[$name] ?? $default);
        WP_Mock::userFunction('update_option')->andReturnUsing(function (string $name, $value, $autoload = null): bool {
            $this->assertFalse($autoload);
            $this->stored[$name] = $value;

            return true;
        });
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testDefaults(): void
    {
        $this->assertSame(['partSizeMb' => 500, 'skipPatterns' => [], 'encrypt' => false], (new BackupSettings())->get());
        $this->assertSame(500 * 1048576, (new BackupSettings())->partSizeBytes());
    }

    public static function badPartSizes(): array
    {
        return ['too small' => [99], 'too big' => [2001], 'text' => ['abc'], 'fraction' => ['150.5']];
    }

    #[DataProvider('badPartSizes')]
    public function testPartSizeOutOfRangeRefused($size): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new BackupSettings())->save(['partSizeMb' => $size, 'skipPatterns' => []]);
    }

    public function testSavedValuesAreReadBack(): void
    {
        (new BackupSettings())->save(['partSizeMb' => '150', 'skipPatterns' => []]);

        $this->assertSame(['partSizeMb' => 150, 'skipPatterns' => [], 'encrypt' => false], (new BackupSettings())->get());
    }

    public function testPatternsTrimmedAndEmptyDropped(): void
    {
        $saved = (new BackupSettings())->save(['partSizeMb' => 500, 'skipPatterns' => ['  *.log ', '', '   ', 'wp-content/uploads/videos/*']]);

        $this->assertSame(['*.log', 'wp-content/uploads/videos/*'], $saved['skipPatterns']);
    }

    public static function badPatterns(): array
    {
        return [
            'too many'   => [array_fill(0, 51, '*.log')],
            'too long'   => [[str_repeat('a', 201)]],
            'nul byte'   => [["a\0b"]],
            'not a list' => ['*.log'],
            'not text'   => [[['x']]],
        ];
    }

    #[DataProvider('badPatterns')]
    public function testBadPatternsRefused($patterns): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new BackupSettings())->save(['partSizeMb' => 500, 'skipPatterns' => $patterns]);
    }

    public function testBrokenStoredValueFallsBackToDefaults(): void
    {
        $this->stored[BackupSettings::OPTION] = ['partSizeMb' => 5, 'skipPatterns' => 'x'];

        $this->assertSame(['partSizeMb' => 500, 'skipPatterns' => [], 'encrypt' => false], (new BackupSettings())->get());
    }

    public function testNothingChosenIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupOptions::fromInput(['driveId' => 3, 'database' => false, 'files' => false], new BackupSettings());
    }

    public function testDriveIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupOptions::fromInput(['driveId' => 0, 'database' => true], new BackupSettings());
    }

    #[DataProvider('retiredInputs')]
    public function testCoreAndConfigInputsAreRefused(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A backup holds only the database and wp-content.');
        BackupOptions::fromInput(['driveId' => 3, 'database' => true, $key => false], new BackupSettings());
    }

    public static function retiredInputs(): array
    {
        return ['core' => ['core'], 'wp-config' => ['wpConfig']];
    }

    public function testPartSizeAndPatternsComeFromSettings(): void
    {
        $this->stored[BackupSettings::OPTION] = ['partSizeMb' => 120, 'skipPatterns' => ['*.log']];

        $options = BackupOptions::fromInput(['driveId' => '3', 'database' => 'true', 'files' => true, 'partSize' => 1, 'skipPatterns' => ['*']], new BackupSettings());

        $this->assertSame(3, $options->driveId());
        $this->assertTrue($options->database());
        $this->assertSame(120 * 1048576, $options->partSize());
        $this->assertSame(['*.log'], $options->skipPatterns());
    }

    public function testArrayRoundTrip(): void
    {
        $options = new BackupOptions(3, true, true, true, ['*.log'], 1048576);

        $this->assertEquals($options, BackupOptions::fromArray($options->toArray()));
    }

    public function testEncryptDefaultsToOffAndIsSaved(): void
    {
        $this->assertFalse((new BackupSettings())->get()['encrypt']);

        (new BackupSettings())->save(['partSizeMb' => 500, 'skipPatterns' => [], 'encrypt' => true]);

        $this->assertTrue((new BackupSettings())->get()['encrypt']);
    }

    public function testOptionsTakeEncryptFromTheSettingsOnly(): void
    {
        (new BackupSettings())->save(['encrypt' => true]);

        $this->assertTrue(BackupOptions::fromInput(['driveId' => 1, 'database' => true, 'encrypt' => false], new BackupSettings())->encrypt());
    }
}
