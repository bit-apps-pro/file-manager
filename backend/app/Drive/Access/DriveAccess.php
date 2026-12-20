<?php

namespace BitApps\FM\Drive\Access;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;

/**
 * Decides which commands a user may run on a drive, from the drive's access rules (user rule, else role rules; guests opt-in).
 */
final class DriveAccess
{
    public const BACKUP_FOLDER = 'bit-file-manager-backups';

    public const BROWSE_COMMANDS = ['open', 'ls', 'tree', 'info', 'size', 'search', 'parents', 'subdirs'];

    public const PATH_SCHEME = 'bitfm-drive://';

    public const MANAGE_CAPABILITY = 'bitapps_fm_can_manage_drives';

    public const MANAGE_DEFAULT = 'manage_options';

    private const SEPARATOR = '/';

    /**
     * @var string[]
     */
    private array $allCommands;

    private bool $managerMode;

    /**
     * Uses the plugin's command list; in manager mode (a drive manager on the admin dashboard) every command is granted.
     *
     * @param string[] $allCommands
     */
    public function __construct(array $allCommands, bool $managerMode)
    {
        $this->allCommands = array_values($allCommands);
        $this->managerMode = $managerMode;
    }

    /**
     * Returns the commands a user (id 0 = guest) may run on the drive; none when the drive is not connected.
     *
     * @param string[] $roles
     *
     * @return string[]
     */
    public function commandsFor(DriveRecord $drive, int $userId, array $roles): array
    {
        if ($drive->status() !== DriveStatus::CONNECTED) {
            return [];
        }

        if ($this->managerMode) {
            return $this->allCommands;
        }

        return $this->known($this->grantedBy($drive->access(), $userId, $roles));
    }

    /**
     * Returns the plugin commands that are not in the granted list.
     *
     * @param string[] $granted
     *
     * @return string[]
     */
    public function notGranted(array $granted): array
    {
        return array_values(array_diff($this->allCommands, $granted));
    }

    /**
     * Tells whether the drive is shown to the user at all.
     *
     * @param string[] $roles
     */
    public function canSee(DriveRecord $drive, int $userId, array $roles): bool
    {
        return $this->commandsFor($drive, $userId, $roles) !== [];
    }

    /**
     * Cleans access rules from a form: known roles and commands only, positive user ids, guests off unless turned on.
     *
     * @param string[] $knownRoles
     */
    public function normalize(array $access, array $knownRoles): array
    {
        $roles = [];
        foreach ((array) ($access['roles'] ?? []) as $role => $commands) {
            if (\in_array((string) $role, $knownRoles, true)) {
                $roles[(string) $role] = $this->known((array) $commands);
            }
        }

        $users = [];
        foreach ((array) ($access['users'] ?? []) as $userId => $commands) {
            if (ctype_digit((string) $userId) && (int) $userId > 0) {
                $users[(string) $userId] = $this->known((array) $commands);
            }
        }

        $guest = (array) ($access['guest'] ?? []);

        return [
            'roles' => $roles,
            'users' => $users,
            'guest' => ['enabled' => !empty($guest['enabled']), 'commands' => $this->known((array) ($guest['commands'] ?? []))],
        ];
    }

    /**
     * Tells whether a command may run given the granted commands; browse commands need any grant at all.
     *
     * @param string[] $granted
     */
    public static function permits(array $granted, string $command): bool
    {
        return \in_array($command, $granted, true) || ($granted !== [] && \in_array($command, self::BROWSE_COMMANDS, true));
    }

    /**
     * Tells whether a drive path is the backup folder or inside it.
     */
    public static function isBackupPath(string $drivePath): bool
    {
        $first = explode(self::SEPARATOR, ltrim($drivePath, self::SEPARATOR), 2)[0];

        return $first === self::BACKUP_FOLDER;
    }

    /**
     * Returns the path form that hooks see for a drive item: bitfm-drive://{id}/{path}.
     */
    public static function gatePath(int $driveId, string $drivePath): string
    {
        return self::PATH_SCHEME . $driveId . self::SEPARATOR . ltrim($drivePath, self::SEPARATOR);
    }

    /**
     * Returns the commands granted by the user rule, else the union of the role rules; guests only when enabled.
     *
     * @param string[] $roles
     *
     * @return string[]
     */
    private function grantedBy(array $access, int $userId, array $roles): array
    {
        if ($userId === 0) {
            $guest = (array) ($access['guest'] ?? []);

            return !empty($guest['enabled']) ? (array) ($guest['commands'] ?? []) : [];
        }

        $users = (array) ($access['users'] ?? []);
        if (isset($users[(string) $userId])) {
            return (array) $users[(string) $userId];
        }

        $granted = [];
        foreach ($roles as $role) {
            $granted = array_merge($granted, (array) ($access['roles'][$role] ?? []));
        }

        return $granted;
    }

    /**
     * Keeps only the plugin's own commands, without repeats, in the plugin's order.
     *
     * @param string[] $commands
     *
     * @return string[]
     */
    private function known(array $commands): array
    {
        return array_values(array_intersect($this->allCommands, $commands));
    }
}
