<?php

if (!\defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Http\ConnectorActions;
use BitApps\FM\Http\Controllers\BackupController;
use BitApps\FM\Http\Controllers\BackupRunController;
use BitApps\FM\Http\Controllers\FileManagerController;
use BitApps\FM\Http\Controllers\ZipJobController;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Router\Route;

Route::match(['get', 'post'], 'connector', [FileManagerController::class, 'connector'])
    ->middleware('nonce:admin', 'frontend_access');

Route::noAuth()
    ->match(['get', 'post'], 'connector_front', [FileManagerController::class, 'connector'])
    ->middleware('nonce:public', 'frontend_access');

// Zip job routes come in the connector's two twins, so their hashes resolve against the same volumes.
$zipJobRoutes = static function (bool $frontend) {
    Route::post(ConnectorActions::route(ConnectorActions::ZIP_JOB_START, $frontend), [ZipJobController::class, 'start']);
    Route::post(ConnectorActions::route(ConnectorActions::ZIP_JOB_STEP, $frontend), [ZipJobController::class, 'step']);
    Route::get(ConnectorActions::route(ConnectorActions::ZIP_JOB_STATUS, $frontend), [ZipJobController::class, 'status']);
    Route::post(ConnectorActions::route(ConnectorActions::ZIP_JOB_CANCEL, $frontend), [ZipJobController::class, 'cancel']);
    Route::get(ConnectorActions::route(ConnectorActions::ZIP_JOB_DOWNLOAD, $frontend), [ZipJobController::class, 'download']);
};

Route::middleware('nonce:admin', 'frontend_access')
    ->group(static fn () => $zipJobRoutes(false));

// Guests reach the shortcode twin only to get a clear NOT_SUPPORTED answer (they keep elFinder's zipdl).
Route::noAuth()
    ->middleware('nonce:public', 'frontend_access')
    ->group(static fn () => $zipJobRoutes(true));

Route::noAuth()->post(BackupBackgroundRunner::LOOPBACK_ROUTE, [BackupRunController::class, 'run']);

Route::middleware('nonce:admin')->get('backups/download', [BackupController::class, 'download']);
Route::middleware('nonce:admin')->get('backups/decrypt-tool', [BackupController::class, 'decryptTool']);
