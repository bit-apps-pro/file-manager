<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Config;
use BitApps\FM\Exception\PreCommandException;

use function BitApps\FM\Functions\fileSystemAdapter;

use BitApps\FM\Plugin;
use BitApps\FM\Providers\FileManager\DownloadNotifyCookie;
use BitApps\FM\Providers\FileManager\FileManagerProvider;
use BitApps\FM\Providers\FileManager\FileRoot;
use BitApps\FM\Providers\FileManager\FinderSessionFactory;
use BitApps\FM\Providers\FileManager\Options;
use BitApps\FM\Providers\FileManager\Zip\ZipDownloadJobs;
use BitApps\FM\Vendor\BitApps\WPKit\Utils\Capabilities;

use Exception;

final class FileManagerController
{
    /**
     * File Manager connector function
     *
     * @throws Exception
     */
    public function connector()
    {
        try {
            $command = isset($_REQUEST['cmd']) && \is_scalar($_REQUEST['cmd'])
                ? sanitize_key((string) $_REQUEST['cmd'])
                : '';

            $accessControl = Plugin::instance()->accessControl();
            if ($accessControl->isConnectorEnforceable($command)) {
                $permissionResult = $accessControl->checkPermission($command);
                if (\is_array($permissionResult) && !empty($permissionResult['preventexec'])) {
                    echo wp_json_encode($permissionResult['results']);
                    wp_die();
                }
            }

            $finderProvider = new FileManagerProvider($this->getFinderOptions());
            $finderProvider->getFinder()->run();
        } catch (Exception $th) {
            // phpcs:ignore
            echo wp_json_encode(['error' => $th->getMessage()]);
        }

        wp_die();
    }

    public function getFinderOptions()
    {
        $finderOptions = new Options(Config::isDev() ?? false);
        $finderOptions->setSession(FinderSessionFactory::create());
        $finderOptions->setMaxArcFilesSize(ZipDownloadJobs::maxZipBytes());

        $finderOptions->setBind(
            'put.pre',
            [
                Plugin::instance()->fileEditValidator(),
                'validate',
            ]
        );

        // Bind the gate to the `*.pre` wildcard, not an explicit command list: elFinder
        // registers a `<cmd>.pre` handler only when the command arrives via $_POST, yet it
        // dispatches from the merged $_GET+$_POST (plus a php://input re-parse past
        // max_input_vars). A command sent only via query string / oversized body would skip
        // registration but still execute, bypassing the gate. `*.pre` registers unconditionally.
        $finderOptions->setBind(
            '*.pre',
            [
                Plugin::instance()->accessControl(),
                'checkPermission',
            ]
        );

        $finderOptions->setBind(
            'upload',
            [Plugin::instance()->mediaSyncs(), 'onFileUpload']
        );

        $finderOptions->setBind(
            'zipdl.pre file.pre rename.pre put.pre rm.pre chmod.pre mkdir.pre mkfile.pre extract.pre',
            [Plugin::instance()->logger(), 'log']
        );

        $finderOptions->setBind(
            'upload',
            [Plugin::instance()->logger(), 'logUpload']
        );

        $finderOptions->setBind('file.pre', [new DownloadNotifyCookie(), 'onFilePre']);

        $tempPath = Config::uploadBaseDir() . '/.tmp/';
        if (!is_dir($tempPath)) {
            bitapps_fm_prepare_upload_dirs();
        }

        if (fileSystemAdapter()->is_writable($tempPath)) {
            $finderOptions->setCommonTempPath($tempPath);
        }

        $allVolumes         = $this->getFileRoots();
        $volumeCount        = \count($allVolumes);
        $invalidVolumeCount = 0;

        $isTrashAllowed = Plugin::instance()->preferences()->isTrashAllowed();
        $trashVolumes   = [];

        foreach ($allVolumes as $root) {
            if (!$root->isReadable()) {
                $invalidVolumeCount++;

                continue;
            }

            if ($isTrashAllowed && !$root->isRemote()) {
                // Each volume gets its own trash folder so deletions are isolated.
                // Trash driver uses id 't'; Nth trash volume root hash = "t{N}_Lw"
                // (base64('/') = 'Lw', the encoded root-relative path '/').
                $trashSeq  = \count($trashVolumes) + 1;
                $trashHash = 't' . $trashSeq . '_Lw';
                $trashDir  = Config::getTrashDir() . DIRECTORY_SEPARATOR . $trashSeq;

                $root->setTrashHash($trashHash);
                $trashVolumes[] = $trashDir;
            }

            $finderOptions->setRoot($root);
        }

        if ($volumeCount === $invalidVolumeCount) {
            throw new PreCommandException(esc_html__('There is no readable volume. Please select an readable folder from settings', 'file-manager'));
        }

        $accessControlProvider = Plugin::instance()->accessControl();

        foreach ($trashVolumes as $trashSeq => $trashDir) {
            if (!is_dir($trashDir)) {
                wp_mkdir_p($trashDir);
                if (\function_exists('bitapps_fm_harden_dir')) {
                    bitapps_fm_harden_dir($trashDir);
                }
            }

            if (is_dir($trashDir)) {
                $trashRoot = new FileRoot($trashDir, '', 'Trash', 'Trash');
                // Explicitly set id so the volume hash is predictable: t{trashSeq}_Lw
                $trashRoot->setOption('id', $trashSeq + 1);
                // Trash lives under wp-content/uploads (web-served). Block the commands that
                // author new file *content* so a write-granted user cannot plant a .php here
                // (RCE), while keeping `paste`/`rm`/`mkdir`/`rename`: elFinder implements
                // move-to-trash and restore as a cross-volume `paste`, which calls the trash
                // volume's `mkdir` (for folders) and `rename` (name-collision resolution) — so
                // disabling those would break trashing folders. `mkdir`/`rename` write no file
                // content; the residual rename-to-.php is covered by the dir .htaccess (E-1).
                // Do NOT add an upload MIME deny-list — it would block trashing an existing
                // .php/.js/.css file.
                $trashRoot->setAccessControl([$accessControlProvider, 'control']);
                $trashRoot->setAcceptedName([$accessControlProvider, 'validateName']);
                $trashRoot->setDisabled(['upload', 'put', 'mkfile', 'duplicate', 'archive', 'extract']);
                $finderOptions->setRoot($trashRoot);
            }
        }

        return $finderOptions;
    }

    /**
     * Volumes for the current request: the admin dashboard root, or filtered guest/user volumes.
     */
    public function getFileRoots()
    {
        $permissions = Plugin::instance()->permissions();
        if ($permissions->isDashboardRequest()) {
            return $this->getDashboardVolumes();
        }

        $roots = $permissions->applyListFilter(
            'file_roots',
            is_user_logged_in() ? $this->getUserVolumes() : $this->guestVolume(),
            static function ($root) {
                return $root instanceof FileRoot;
            },
            FileRoot::class
        );
        foreach ($roots as $root) {
            $this->setAllowedFileType($root);
            $this->applySecurityPolicy($root);
        }

        return $roots;
    }

    public function getUrlByPath($path)
    {
        return set_url_scheme(home_url(str_replace(ABSPATH, '', trailingslashit($path))), is_ssl() ? 'https' : 'http');
    }

    /**
     * Sets allowed mimetype for a volume/root
     *
     * @return void
     */
    public function setAllowedFileType(FileRoot $volume)
    {
        $permissions           = Plugin::instance()->permissions();
        $mimes                 = $permissions->getEnabledFileType();
        $maxUploadSize         = $permissions->getMaximumUploadSize();
        $volume->setUploadMaxSize($maxUploadSize == 0 ? 0 : $maxUploadSize . 'M');
        $denyUploadType     = array_diff(Plugin::instance()->mimes()->getTypes(), $mimes);
        $isTextLikeEnabled  = false; // is text like php,javascript, css is enabled or exists in $mimes then true else false

        if (!\in_array('php', $mimes)) {
            $denyUploadType[] = 'text/x-php';
        } else {
            $mimes[]           = 'text/x-php';
            $isTextLikeEnabled = true;
        }

        if (!\in_array('javascript', $mimes)) {
            $denyUploadType[] = 'text/javascript';
        } else {
            $mimes[]           = 'text/javascript';
            $isTextLikeEnabled = true;
        }

        if (!\in_array('css', $mimes)) {
            $denyUploadType[] = 'text/css';
        } else {
            $mimes[]           = 'text/css';
            $isTextLikeEnabled = true;
        }

        $allowedMimes = array_diff($mimes, $denyUploadType);

        if ($isTextLikeEnabled && !\in_array('text', $allowedMimes)) {
            $allowedMimes[] = 'text';
            $denyUploadType = array_diff($denyUploadType, ['text']);
        }

        $volume->setUploadOrder(['allow', 'deny']);
        $volume->setOption('uploadDeny', $denyUploadType);

        $volume->setUploadAllow($allowedMimes);
    }

    /**
     * Sets access-control, name-validation and owner options; must run after any setAllowedFileType().
     */
    private function applySecurityPolicy(FileRoot $volume)
    {
        $accessControlProvider = Plugin::instance()->accessControl();

        $volume->setAccessControl([$accessControlProvider, 'control']);
        $volume->setAcceptedName([$accessControlProvider, 'validateName']);
        $volume->setWinHashFix(DIRECTORY_SEPARATOR !== '/');

        // Lifts the upload size cap that setAllowedFileType() applies.
        if (Capabilities::filter(Config::VAR_PREFIX . 'user_can_manage_options')) {
            $volume->setAllowChmodReadOnly(true);
            $volume->setStatOwner(true);
            $volume->setUploadMaxSize(0);
        }
    }

    private function getDashboardVolumes()
    {
        $mimes       = Plugin::instance()->mimes()->getTypes();
        $preferences = Plugin::instance()->preferences();
        $permissions = Plugin::instance()->permissions();

        $baseRoot = new FileRoot(
            $preferences->getRootPath(),
            $preferences->getRootUrl(),
            $preferences->getRootVolumeName()
        );

        $baseRoot->setDisabled([]);

        $roots = array_merge([$baseRoot], $this->driveRoots());
        foreach ($roots as $root) {
            $root->setUploadAllow($mimes);

            if ($permissions->currentUserRole() !== 'administrator') {
                $this->setAllowedFileType($root);
            }

            $this->applySecurityPolicy($root);
        }

        return $roots;
    }

    private function getUserVolumes()
    {
        $permissions = Plugin::instance()->permissions();

        $role             = $permissions->currentUserRole();
        $permissionByRole = $permissions->getByRole($role);
        $permissionByUser = $permissions->getByUser($permissions->currentUserID());
        $publicPath       = $permissions->getPathByFolderOption();

        $roots[] = $this->processFileRoot(
            $publicPath,
            'Public',
            $this->getUrlByPath($publicPath),
            $permissions->getPublicVolumeDisabledCommands()
        );

        $roots[] = $this->processFileRoot(
            $permissionByRole['path'],
            $role,
            $this->getUrlByPath($permissionByRole['path']),
            $permissions->getRoleVolumeDisabledCommands()
        );

        $roots[] = $this->processFileRoot(
            $permissionByUser['path'],
            $permissions->currentUser()->display_name,
            $this->getUrlByPath($permissionByUser['path']),
            $permissions->getUserVolumeDisabledCommands()
        );

        return array_merge($roots, $this->driveRoots());
    }

    private function guestVolume()
    {
        $permissions = Plugin::instance()->permissions();

        $guestPermission = $permissions->getGuestPermissions();

        $root = new FileRoot(
            $guestPermission['path'],
            $this->getUrlByPath($guestPermission['path']),
            \array_key_exists('alias', $guestPermission)
                ? $guestPermission['alias'] : basename($guestPermission['path'])
        );

        $root->setDisabled(array_diff($permissions->allCommands(), $guestPermission['commands']));

        return array_merge([$root], $this->driveRoots());
    }

    /**
     * Roots of the cloud drives the current user (or guest) may use.
     *
     * @return FileRoot[]
     */
    private function driveRoots(): array
    {
        $user = Plugin::instance()->permissions()->currentUser();

        return Plugin::instance()->drives()->forUser(
            (int) ($user->ID ?? 0),
            array_values((array) ($user->roles ?? []))
        );
    }

    /**
     * Create Instance of FileRoot
     *
     * @param string     $path
     * @param string     $alias
     * @param string     $url
     * @param array|null $disabledCommands Per-volume disabled-command hint; falls back to global when null.
     *
     * @return FileRoot
     */
    private function processFileRoot($path, $alias, $url, ?array $disabledCommands = null)
    {
        $permissions = Plugin::instance()->permissions();

        // With a URL set, files download directly regardless of the download permission.
        $volume = new FileRoot($path, $permissions->currentUserCanRun('download') ? $url : '', $alias);
        $volume->setDisabled($disabledCommands ?? $permissions->getDisabledCommand());

        return $volume;
    }
}
