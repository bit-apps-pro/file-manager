<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Drive\DriveManager;
use BitApps\FM\Drive\DriveNotFound;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\OAuth\OAuthFlow;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\StartFolderConfirm;
use BitApps\FM\Http\Requests\Drives\DriveConnectRequest;
use BitApps\FM\Http\Requests\Drives\DriveDeleteRequest;
use BitApps\FM\Http\Requests\Drives\DriveFoldersRequest;
use BitApps\FM\Http\Requests\Drives\DriveListRequest;
use BitApps\FM\Http\Requests\Drives\DriveSaveRequest;
use BitApps\FM\Http\Requests\Drives\DriveTestRequest;
use BitApps\FM\Http\Requests\Drives\DriveToggleRequest;
use BitApps\FM\Http\Requests\Drives\DriveUsersRequest;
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

    private const HTTP_CONFLICT = 409;

    private const USER_FIELDS = ['ID', 'display_name', 'user_login'];

    private const USER_SEARCH_LIMIT = 20;

    private DriveManager $drives;

    private ?OAuthFlow $signIn;

    /**
     * Uses the given drive manager and sign-in flow, or the ones for this site (the flow is built on first use).
     */
    public function __construct(?DriveManager $drives = null, ?OAuthFlow $signIn = null)
    {
        $this->drives = $drives ?? DriveManager::forSite();
        $this->signIn = $signIn;
    }

    /**
     * Returns every drive with the services, roles and commands the screen offers, and the names of users in access rules.
     */
    public function get(DriveListRequest $request)
    {
        $permissions = Plugin::instance()->permissions();
        $drives      = $this->drives->all();

        return Response::success([
            'drives'      => array_map(static fn (DriveRecord $drive): array => $drive->toPublicArray(), $drives),
            'services'    => array_map(static fn (ServiceDefinition $service): array => $service->toPublicArray(), ServiceRegistry::forSite()->all()),
            'roles'       => array_values($permissions->allRoles()),
            'commands'    => array_values($permissions->allCommands()),
            'users'       => self::namedUsers($drives),
            'redirectUrl' => OAuthFlow::redirectUrl(),
        ]);
    }

    /**
     * Finds users by login, name or email for the access screen; at most 20.
     */
    public function users(DriveUsersRequest $request)
    {
        $found = get_users([
            'search'         => '*' . (string) $request->input('search', '') . '*',
            'search_columns' => ['user_login', 'display_name', 'user_email'],
            'number'         => self::USER_SEARCH_LIMIT,
            'fields'         => self::USER_FIELDS,
        ]);

        return Response::success(['users' => self::userSummaries($found)]);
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
     * Creates or changes a drive after a passing connection test; a start folder change that hides backups needs confirmStartFolder.
     */
    public function save(DriveSaveRequest $request)
    {
        return $this->respond(function () use ($request): array {
            $id       = self::id($request);
            $settings = (array) $request->input('settings', []);
            $confirm  = filter_var($request->input('confirmStartFolder'), FILTER_VALIDATE_BOOLEAN);
            if ($id !== null && !$confirm && $this->drives->startFolderChangeHidesBackups($id, $settings)) {
                throw new StartFolderConfirm();
            }

            return $this->drives->save($id, (string) $request->input('name'), (string) $request->input('service'), $settings, (array) $request->input('secrets', []), self::cleanAccess((array) $request->input('access', [])))->toPublicArray();
        });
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
     * Starts a sign-in for a saved drive and returns the service's sign-in URL for the browser.
     */
    public function connect(DriveConnectRequest $request)
    {
        return $this->respond(function () use ($request): array {
            $this->signIn ??= OAuthFlow::forSite();

            return ['url' => $this->signIn->start((int) self::id($request), get_current_user_id())];
        });
    }

    /**
     * Lists a sign-in drive's start folder choices, or the folders inside the given parent, for the start folder picker.
     */
    public function folders(DriveFoldersRequest $request)
    {
        $parent  = (string) $request->input('parent', '');
        $driveId = (string) $request->input('driveId', '');

        return $this->respond(fn (): array => ['folders' => $this->drives->folders((int) self::id($request), $parent === '' ? null : $parent, $driveId === '' ? null : $driveId)]);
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
        } catch (StartFolderConfirm $e) {
            return Response::error(['confirm' => 'startFolder'], self::HTTP_CONFLICT)->message($e->getMessage());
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
     * Returns id, name and login of every user named in the drives' access rules.
     *
     * @param DriveRecord[] $drives
     */
    private static function namedUsers(array $drives): array
    {
        $ids = [];
        foreach ($drives as $drive) {
            $ids = array_merge($ids, array_map('intval', array_keys((array) ($drive->access()['users'] ?? []))));
        }

        $ids = array_values(array_unique($ids));

        return $ids === [] ? [] : self::userSummaries(get_users(['include' => $ids, 'fields' => self::USER_FIELDS]));
    }

    /**
     * Returns the users as plain arrays of id, display name and login.
     *
     * @param object[] $users
     */
    private static function userSummaries(array $users): array
    {
        return array_map(static fn (object $user): array => [
            'ID'           => (int) $user->ID,
            'display_name' => (string) $user->display_name,
            'user_login'   => (string) $user->user_login,
        ], $users);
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
