<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
class BootstrapIncludePathTest extends TestCase
{
    private const DECOY_BOOTSTRAP = "<?php\ndefine('BITAPPS_FM_TEST_DECOY_LOADED', true);\n";

    private const LOADER = <<<'PHP'
        <?php
        define('ABSPATH', '/');
        function plugin_dir_path($file) { return dirname($file) . '/'; }
        function register_activation_hook($file, $callback) { $GLOBALS['hooks'][] = $callback; }
        function register_deactivation_hook($file, $callback) { $GLOBALS['hooks'][] = $callback; }
        function register_uninstall_hook($file, $callback) { $GLOBALS['hooks'][] = $callback; }
        function add_action($hook, $callback) { $GLOBALS['hooks'][] = $callback; }
        require $argv[1];
        echo json_encode([
            'decoyLoaded'      => defined('BITAPPS_FM_TEST_DECOY_LOADED'),
            'activateDefined'  => function_exists('bitapps_fm_activate'),
            'activationHooked' => in_array('bitapps_fm_activate', $GLOBALS['hooks'], true),
        ]);
        PHP;

    private string $workDir;

    /**
     * Create a working folder that holds a decoy backend/bootstrap.php, like another plugin's folder.
     */
    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/bitapps-fm-include-' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/backend', 0o700, true);
        file_put_contents($this->workDir . '/backend/bootstrap.php', self::DECOY_BOOTSTRAP);
        file_put_contents($this->workDir . '/loader.php', self::LOADER);
    }

    /**
     * Remove the temporary working folder.
     */
    protected function tearDown(): void
    {
        unlink($this->workDir . '/backend/bootstrap.php');
        unlink($this->workDir . '/loader.php');
        rmdir($this->workDir . '/backend');
        rmdir($this->workDir);
    }

    /**
     * The plugin loads its own bootstrap even when the working folder has a file at the same relative path.
     */
    public function testPluginLoadsOwnBootstrapFromAnyWorkingDirectory(): void
    {
        $result = $this->loadPluginFrom($this->workDir);

        $this->assertFalse($result['decoyLoaded']);
        $this->assertTrue($result['activateDefined']);
        $this->assertTrue($result['activationHooked']);
    }

    /**
     * Load the plugin main file in a separate PHP process started in the given folder and return its report.
     */
    private function loadPluginFrom(string $workingDirectory): array
    {
        $command = [PHP_BINARY, $workingDirectory . '/loader.php', \dirname(__DIR__) . '/file-manager.php'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory);
        $output  = stream_get_contents($pipes[1]);
        $errors  = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(0, $exitCode, $errors . $output);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}
