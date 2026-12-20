<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * The upload folders are created and hardened by one reusable function.
 *
 * @internal
 *
 * @coversNothing
 */
final class PrepareUploadDirsTest extends TestCase
{
    private string $uploads;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
        require_once __DIR__ . '/../backend/functions/global.php';

        $this->uploads = sys_get_temp_dir() . '/fm-prepare-' . uniqid('', true);
        mkdir($this->uploads);

        WP_Mock::userFunction('wp_upload_dir', ['return' => ['basedir' => $this->uploads]]);
        WP_Mock::userFunction('wp_mkdir_p', [
            'return' => static fn (string $dir): bool => is_dir($dir) || mkdir($dir, 0777, true),
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->uploads);
        WP_Mock::tearDown();
    }

    /**
     * All four folders are created, each with the hardening files.
     */
    public function testCreatesAndHardensAllFolders(): void
    {
        bitapps_fm_prepare_upload_dirs();

        $base = $this->uploads . '/file-manager';
        foreach ([$base, $base . '/.tmb', $base . '/.tmp', $this->uploads . '/.bitapps-fm-trash'] as $dir) {
            $this->assertDirectoryExists($dir);
            $this->assertFileExists($dir . '/index.php');
            $this->assertFileExists($dir . '/.htaccess');
        }
    }

    /**
     * A missing temp folder is created again while other folders stay as they are.
     */
    public function testRecreatesMissingTempFolder(): void
    {
        bitapps_fm_prepare_upload_dirs();
        $tmp = $this->uploads . '/file-manager/.tmp';
        $this->removeTree($tmp);
        $this->assertDirectoryDoesNotExist($tmp);

        bitapps_fm_prepare_upload_dirs();

        $this->assertDirectoryExists($tmp);
        $this->assertFileExists($tmp . '/.htaccess');
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }
        rmdir($path);
    }
}
