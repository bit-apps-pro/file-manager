<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Exception\PreCommandException;
use BitApps\FM\Http\Requests\ZipJob\ZipJobIdRequest;
use BitApps\FM\Http\Requests\ZipJob\ZipJobStartRequest;
use BitApps\FM\Http\Services\ZipJob\PhpDownloadOutput;
use BitApps\FM\Http\Services\ZipJob\ZipFileSender;
use BitApps\FM\Http\Services\ZipJob\ZipJobError;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\FileManager\FileManagerProvider;
use BitApps\FM\Providers\FileManager\Zip\ZipDownloadJobs;
use BitApps\FM\Providers\FileManager\Zip\ZipJobCleanupSchedule;
use BitApps\FM\Providers\FileManager\Zip\ZipJobException;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecord;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceScanner;
use BitApps\FM\Providers\FileManager\Zip\ZipTargetScanner;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;

/**
 * Routes of background zip downloads: start, step, status, cancel and download; the nonce and frontend access
 * middleware run first, exactly as for the elFinder connector.
 */
final class ZipJobController
{
    /**
     * Cleans up old jobs (throttled), starts a zip job for the selected elFinder hashes and answers its status.
     */
    public function start(ZipJobStartRequest $request)
    {
        return $this->answer(static function (ZipDownloadJobs $jobs) use ($request) {
            (new ZipJobCleanupSchedule())->runIfDue();

            return self::view($jobs->start($request->targets));
        });
    }

    /**
     * Runs one step of the job and answers its status.
     */
    public function step(ZipJobIdRequest $request)
    {
        return $this->answer(static fn (ZipDownloadJobs $jobs) => self::view($jobs->step((string) $request->id)));
    }

    /**
     * Answers the stored status of the job.
     */
    public function status(ZipJobIdRequest $request)
    {
        return $this->answer(static fn (ZipDownloadJobs $jobs) => self::view($jobs->status((string) $request->id)));
    }

    /**
     * Deletes the job and its files.
     */
    public function cancel(ZipJobIdRequest $request)
    {
        return $this->answer(static function (ZipDownloadJobs $jobs) use ($request) {
            $jobs->cancel((string) $request->id);

            return ['id' => (string) $request->id, 'status' => ZipJobRecord::CANCELLED];
        });
    }

    /**
     * Streams the finished zip (whole or one Range) and ends the request; errors before the first byte are JSON.
     */
    public function download(ZipJobIdRequest $request)
    {
        try {
            $zip = $this->jobs()->openDownload((string) $request->id);
        } catch (ZipSourceException|ZipJobException|ZipWriterException $e) {
            return self::error($e);
        }

        try {
            (new ZipFileSender(new PhpDownloadOutput()))->send($zip, (string) $request->header('range', ''), (string) $request->header('if_range', ''));
        } catch (ZipWriterException $e) {
            return self::error($e);
        } finally {
            $zip->close();
        }

        // Not wp_die(): its ajax handler resets the status of a body-less answer (416) to 200.
        exit;
    }

    /**
     * Runs an action on the user's jobs and turns its result or typed failure into a response.
     */
    private function answer(callable $action): Response
    {
        try {
            return Response::success($action($this->jobs()));
        } catch (ZipSourceException|ZipJobException|ZipWriterException $e) {
            return self::error($e);
        }
    }

    /**
     * Returns the current user's zip jobs; the scanner (and elFinder) is built only when a call needs it.
     */
    private function jobs(): ZipDownloadJobs
    {
        return ZipDownloadJobs::forCurrentUser(static fn () => self::scanner());
    }

    /**
     * Builds the scanner over the same volumes and rules as this request's connector; closes the session elFinder opened, so a long step or download does not block the user's other requests.
     *
     * @throws ZipSourceException NO_PERMISSION when the user has no readable volume
     */
    private static function scanner(): ZipTargetScanner
    {
        try {
            $finder = (new FileManagerProvider((new FileManagerController())->getFinderOptions()))->createFinder();
        } catch (PreCommandException $e) {
            throw new ZipSourceException(ZipSourceException::NO_PERMISSION, $e->getMessage());
        }

        $finder->getSession()->close();

        return new ZipSourceScanner($finder, Plugin::instance()->accessControl());
    }

    /**
     * Returns the job fields the browser may see (no owner, no server path).
     */
    private static function view(ZipJobRecord $record): array
    {
        return [
            'id'       => $record->id(),
            'status'   => $record->status(),
            'zipName'  => $record->zipName(),
            'progress' => $record->progress()->toArray(),
        ];
    }

    /**
     * Returns the error response for a typed zip failure.
     */
    private static function error(ZipSourceException|ZipJobException|ZipWriterException $exception): Response
    {
        $error = ZipJobError::fromException($exception);

        return Response::error(null, $error->httpStatus())->code($error->code())->message($error->message());
    }
}
