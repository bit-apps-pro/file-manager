<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Http\ConnectorActions;
use BitApps\FM\Http\Controllers\ZipJobController;
use BitApps\FM\Http\Requests\ZipJob\ZipJobIdRequest;
use BitApps\FM\Http\Requests\ZipJob\ZipJobStartRequest;
use BitApps\FM\Providers\PermissionsProvider;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use Closure;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_Mock;

/**
 * B3e: zip job routes resolve hashes in the same context as the connector twin, and guests are told "not supported".
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
final class ZipJobRoutesTest extends TestCase
{
    private const ZIP_ROUTES = [
        ConnectorActions::ZIP_JOB_START,
        ConnectorActions::ZIP_JOB_STEP,
        ConnectorActions::ZIP_JOB_STATUS,
        ConnectorActions::ZIP_JOB_CANCEL,
        ConnectorActions::ZIP_JOB_DOWNLOAD,
    ];

    /**
     * Sets up WP_Mock with a logged-in user who holds the admin File Manager capability.
     */
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        WP_Mock::userFunction('wp_unslash', ['return_arg' => 0]);
        WP_Mock::userFunction('sanitize_text_field', ['return_arg' => 0]);
        WP_Mock::userFunction('apply_filters', ['return' => static fn ($tag, $value) => $value]);
        WP_Mock::userFunction('is_user_logged_in', ['return' => true]);
        WP_Mock::userFunction('current_user_can', ['return' => true]);
    }

    /**
     * Clears the request and resets WP_Mock.
     */
    protected function tearDown(): void
    {
        unset($_REQUEST['action']);
        Response::reset();
        WP_Mock::tearDown();
    }

    public function testZipJobRoutesLiveUnderZipJobAndTheirTwinUnderFront(): void
    {
        $this->assertSame('zip-job/start', ConnectorActions::route(ConnectorActions::ZIP_JOB_START, false));
        $this->assertSame('zip-job/front/start', ConnectorActions::route(ConnectorActions::ZIP_JOB_START, true));
        $this->assertSame('connector', ConnectorActions::route(ConnectorActions::CONNECTOR, false));
        $this->assertSame('connector_front', ConnectorActions::route(ConnectorActions::CONNECTOR, true));
    }

    /**
     * Every admin-area zip action and its shortcode twin.
     */
    public static function zipActions(): array
    {
        $actions = [];
        foreach (self::ZIP_ROUTES as $route) {
            $actions[$route] = ['bitapps_fm_' . $route, 'bitapps_fm_' . ConnectorActions::route($route, true)];
        }

        return $actions;
    }

    #[DataProvider('zipActions')]
    public function testAdminZipActionSeesTheAdminVolumes(string $adminAction, string $frontAction): void
    {
        $_REQUEST['action'] = $adminAction;

        $this->assertTrue($this->permissions()->isRequestForAdminArea());
        $this->assertFalse($this->permissions()->isRequestForShortcode());
    }

    #[DataProvider('zipActions')]
    public function testShortcodeZipActionSeesTheShortcodeVolumes(string $adminAction, string $frontAction): void
    {
        $_REQUEST['action'] = $frontAction;

        $this->assertFalse($this->permissions()->isRequestForAdminArea());
        $this->assertTrue($this->permissions()->isRequestForShortcode());
    }

    public function testConnectorActionsKeepTheirContext(): void
    {
        $_REQUEST['action'] = 'bitapps_fm_connector';
        $this->assertTrue($this->permissions()->isRequestForAdminArea());

        $_REQUEST['action'] = 'bitapps_fm_connector_front';
        $this->assertTrue($this->permissions()->isRequestForShortcode());
        $this->assertFalse($this->permissions()->isRequestForAdminArea());
    }

    public function testUnknownActionHasNoConnectorContext(): void
    {
        $_REQUEST['action'] = 'bitapps_fm_zip-job/starts';

        $this->assertFalse($this->permissions()->isRequestForAdminArea());
        $this->assertFalse($this->permissions()->isRequestForShortcode());
    }

    /**
     * Every controller route, called with a request that passed validation.
     */
    public static function controllerCalls(): array
    {
        $id = str_repeat('a', 32);

        return [
            'start'    => [static fn (ZipJobController $c) => $c->start(self::request(ZipJobStartRequest::class, ['targets' => ['l1_Lw']]))],
            'step'     => [static fn (ZipJobController $c) => $c->step(self::request(ZipJobIdRequest::class, ['id' => $id]))],
            'status'   => [static fn (ZipJobController $c) => $c->status(self::request(ZipJobIdRequest::class, ['id' => $id]))],
            'cancel'   => [static fn (ZipJobController $c) => $c->cancel(self::request(ZipJobIdRequest::class, ['id' => $id]))],
            'download' => [static fn (ZipJobController $c) => $c->download(self::request(ZipJobIdRequest::class, ['id' => $id]))],
        ];
    }

    #[DataProvider('controllerCalls')]
    public function testGuestsGetNotSupported(Closure $call): void
    {
        WP_Mock::userFunction('get_current_user_id', ['return' => 0]);

        $response = $call(new ZipJobController());

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame('NOT_SUPPORTED', Response::getCode());
        $this->assertSame(Response::ERROR, Response::getStatus());
    }

    /**
     * Returns a permissions provider with its real request checks and no stored settings.
     */
    private function permissions(): PermissionsProvider
    {
        return $this->getMockBuilder(PermissionsProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
    }

    /**
     * Builds a request of the given class with the given fields, as the router hands it to the controller.
     *
     * @template T of Request
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function request(string $class, array $fields)
    {
        $request = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach ($fields as $name => $value) {
            $request->{$name} = $value;
        }

        return $request;
    }
}
