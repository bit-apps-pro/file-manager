<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Drive\DriveManager;
use BitApps\FM\Drive\DriveNotFound;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveService;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Http\Requests\Drives\DriveDeleteRequest;
use BitApps\FM\Http\Requests\Drives\DriveListRequest;
use BitApps\FM\Http\Requests\Drives\DriveSaveRequest;
use BitApps\FM\Http\Requests\Drives\DriveTestRequest;
use BitApps\FM\Http\Requests\Drives\DriveToggleRequest;
use BitApps\FM\Plugin;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use InvalidArgumentException;

/**
 * REST routes of the drives screen; answers never hold secrets, errors carry only safe messages.
 */
final class DriveController
{
    private const HTTP_BAD_INPUT = 422;

    private const HTTP_FAILED_TEST = 400;

    private const HTTP_NOT_FOUND = 404;

    private DriveManager $drives;

    /**
     * Uses the given drive manager, or the one for this site.
     */
    public function __construct(?DriveManager $drives = null)
    {
        $this->drives = $drives ?? DriveManager::forSite();
    }

    /**
     * Returns every drive with the services, roles and commands the screen offers.
     */
    public function get(DriveListRequest $request)
    {
        $permissions = Plugin::instance()->permissions();

        return Response::success([
            'drives'   => array_map(static fn (DriveRecord $drive): array => $drive->toPublicArray(), $this->drives->all()),
            'services' => array_map(static fn (string $id): array => ['id' => $id, 'label' => DriveService::label($id)], DriveService::all()),
            'roles'    => array_values($permissions->allRoles()),
            'commands' => array_values($permissions->allCommands()),
        ]);
    }

    /**
     * Tests a connection without saving anything.
     */
    public function test(DriveTestRequest $request)
    {
        return $this->respond(function () use ($request): array {
            $this->drives->test(self::id($request), (string) $request->input('service'), (array) $request->input('settings', []), (array) $request->input('secrets', []));

            return ['ok' => true];
        });
    }

    /**
     * Creates or changes a drive after a passing connection test.
     */
    public function save(DriveSaveRequest $request)
    {
        return $this->respond(fn (): array => $this->drives->save(
            self::id($request),
            (string) $request->input('name'),
            (string) $request->input('service'),
            (array) $request->input('settings', []),
            (array) $request->input('secrets', []),
            self::cleanAccess((array) $request->input('access', []))
        )->toPublicArray());
    }

    /**
     * Turns a drive on (after a new test) or off.
     */
    public function toggle(DriveToggleRequest $request)
    {
        $enabled = filter_var($request->input('enabled'), FILTER_VALIDATE_BOOLEAN);

        return $this->respond(fn (): array => $this->drives->toggle((int) self::id($request), $enabled)->toPublicArray());
    }

    /**
     * Removes a drive record; cloud files are kept.
     */
    public function delete(DriveDeleteRequest $request)
    {
        return $this->respond(function () use ($request): array {
            $id = (int) self::id($request);
            $this->drives->remove($id);

            return ['id' => $id];
        });
    }

    /**
     * Runs the action and turns its result into a success, or a known failure into an error with a safe message.
     */
    private function respond(callable $action)
    {
        try {
            return Response::success($action());
        } catch (DriveNotFound $e) {
            return Response::error([], self::HTTP_NOT_FOUND)->message($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return Response::error([], self::HTTP_BAD_INPUT)->message($e->getMessage());
        } catch (StorageException|SecretUnreadable $e) {
            return Response::error([], self::HTTP_FAILED_TEST)->message($e->getMessage());
        }
    }

    /**
     * Returns the drive id from the request, or null for a new drive.
     */
    private static function id(Request $request): ?int
    {
        $id = $request->input('id');

        return $id === null || $id === '' ? null : (int) $id;
    }

    /**
     * Keeps only known roles, real user ids and plugin commands in access rules from the form.
     */
    private static function cleanAccess(array $access): array
    {
        $permissions = Plugin::instance()->permissions();

        return (new DriveAccess($permissions->allCommands(), false))->normalize($access, $permissions->allRoles());
    }
}
