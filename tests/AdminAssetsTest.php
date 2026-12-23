<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Config;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\PreferenceProvider;
use BitApps\FM\Views\Admin;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use WP_Mock;

/**
 * Checks how the admin page loads the built app.
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
class AdminAssetsTest extends TestCase
{
    private ReflectionProperty $pluginInstance;

    protected function setUp(): void
    {
        if (!\defined('BITAPPS_FM_MAIN_FILE')) {
            \define('BITAPPS_FM_MAIN_FILE', \dirname(__DIR__) . '/file-manager.php');
        }

        WP_Mock::setUp();
        $this->pluginInstance = new ReflectionProperty(Plugin::class, '_instance');
        $this->pluginInstance->setValue(null, $this->pluginWithPreferences());
    }

    protected function tearDown(): void
    {
        $this->pluginInstance->setValue(null, null);
        WP_Mock::tearDown();
    }

    /**
     * The built chunks import the main script by its bare URL; a ?ver= query would load and mount the app twice.
     */
    public function testMainScriptIsLoadedWithoutAVersionQuery(): void
    {
        $versions = [];
        WP_Mock::userFunction('plugins_url', ['return' => 'https://example.test/plugin']);
        WP_Mock::userFunction('plugin_dir_path', ['return' => '/no-such-folder/']);
        WP_Mock::userFunction('wp_enqueue_style');
        WP_Mock::userFunction('wp_enqueue_script', [
            'return' => static function ($handle, $src = '', $deps = [], $version = false) use (&$versions) {
                $versions[$handle] = $version;
            },
        ]);

        $this->admin()->enqueueAssets();

        $this->assertArrayHasKey(Config::SLUG . '-MODULE-main', $versions);
        $this->assertNull($versions[Config::SLUG . '-MODULE-main']);
    }

    /**
     * Builds the admin page without its hooks.
     */
    private function admin(): Admin
    {
        return $this->getMockBuilder(Admin::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
    }

    /**
     * Builds a plugin whose preferences only know the language file.
     */
    private function pluginWithPreferences(): Plugin
    {
        $preferences = $this->createMock(PreferenceProvider::class);
        $preferences->method('getLangUrl')->willReturn('lang.js');
        $plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Plugin::class, '_container'))->setValue($plugin, ['preferences' => $preferences]);

        return $plugin;
    }
}
