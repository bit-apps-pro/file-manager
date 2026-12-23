<?php

namespace BitApps\FM\Http\Services\ZipJob;

use BitApps\FM\Providers\FileManager\Zip\ZipJobException;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;

\defined('ABSPATH') || exit();

/**
 * The answer to a failed zip job request: HTTP status, a stable code for the browser, and a short message with no server path.
 */
final class ZipJobError
{
    public const FAILED = 'FAILED';

    public const JOB_NOT_FOUND = 'JOB_NOT_FOUND';

    private const SOURCE_STATUSES = [
        ZipSourceException::NOT_SUPPORTED => 422,
        ZipSourceException::NO_PERMISSION => 403,
        ZipSourceException::MIXED_VOLUMES => 422,
        ZipSourceException::NOT_FOUND     => 404,
        ZipSourceException::TOO_LARGE     => 422,
    ];

    private const JOB_STATUSES = [
        ZipJobException::INVALID_ID   => 400,
        ZipJobException::NOT_FOUND    => 404,
        ZipJobException::BUSY         => 409,
        ZipJobException::SITE_BUSY    => 429,
        ZipJobException::NO_SPACE     => 507,
        ZipJobException::NOT_FINISHED => 409,
    ];

    private const SERVER_ERROR = 500;

    private int $httpStatus;

    private string $code;

    private string $message;

    /**
     * Holds the answer values.
     */
    private function __construct(int $httpStatus, string $code, string $message)
    {
        $this->httpStatus = $httpStatus;
        $this->code       = $code;
        $this->message    = $message;
    }

    /**
     * Returns the answer for a zip failure; exception texts are never shown, except the connector's own permission message.
     */
    public static function fromException(ZipSourceException|ZipJobException|ZipWriterException $exception): self
    {
        if ($exception instanceof ZipSourceException) {
            return self::forSource($exception);
        }

        if ($exception instanceof ZipJobException) {
            return self::forJob($exception->reason());
        }

        return new self(self::SERVER_ERROR, self::FAILED, self::failedMessage());
    }

    /**
     * Returns the HTTP status code.
     */
    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /**
     * Returns the stable code the browser acts on (for example NOT_SUPPORTED: use the old download).
     */
    public function code(): string
    {
        return $this->code;
    }

    /**
     * Returns the translated message for the user.
     */
    public function message(): string
    {
        return $this->message;
    }

    /**
     * Returns the answer for a zip source reason; a permission message from the connector check is kept.
     */
    private static function forSource(ZipSourceException $exception): self
    {
        $reason  = $exception->reason();
        $message = $exception->getMessage();
        if ($reason === ZipSourceException::TOO_LARGE) {
            $message = self::tooLargeMessage($exception->limitBytes());
        } elseif ($reason !== ZipSourceException::NO_PERMISSION || $message === $reason) {
            $message = self::sourceMessage($reason);
        }

        return new self(self::SOURCE_STATUSES[$reason] ?? self::SERVER_ERROR, strtoupper($reason), $message);
    }

    /**
     * Returns the answer for a job reason.
     */
    private static function forJob(string $reason): self
    {
        $code = $reason === ZipJobException::NOT_FOUND ? self::JOB_NOT_FOUND : strtoupper($reason);

        return new self(self::JOB_STATUSES[$reason] ?? self::SERVER_ERROR, $code, self::jobMessage($reason));
    }

    /**
     * Returns the message for a zip source reason.
     */
    private static function sourceMessage(string $reason): string
    {
        return match ($reason) {
            ZipSourceException::NOT_SUPPORTED => __('This download cannot be prepared in the background. Please use the normal download.', 'file-manager'),
            ZipSourceException::NO_PERMISSION => __("You don't have permission to download these files.", 'file-manager'),
            ZipSourceException::MIXED_VOLUMES => __('Please select files from one storage only.', 'file-manager'),
            ZipSourceException::NOT_FOUND     => __('Some selected files no longer exist or cannot be read.', 'file-manager'),
            default                           => self::failedMessage(),
        };
    }

    /**
     * Returns the message for a selection over the size limit, naming the limit when it is known.
     */
    private static function tooLargeMessage(int $limitBytes): string
    {
        if ($limitBytes <= 0) {
            return __('The selected files are larger than the zip download limit. An administrator can change the limit in Settings.', 'file-manager');
        }

        return \sprintf(
            // translators: %s: size limit, for example "2 GB"
            __('The selected files are larger than the zip download limit (%s). An administrator can change the limit in Settings.', 'file-manager'),
            size_format($limitBytes)
        );
    }

    /**
     * Returns the message for a job reason.
     */
    private static function jobMessage(string $reason): string
    {
        return match ($reason) {
            ZipJobException::BUSY         => __('The zip is busy. Please try again in a moment.', 'file-manager'),
            ZipJobException::SITE_BUSY    => __('Too many zip downloads are running on this site. Please try again later.', 'file-manager'),
            ZipJobException::NO_SPACE     => __('There is not enough disk space to create the zip.', 'file-manager'),
            ZipJobException::NOT_FINISHED => __('The zip is not ready yet.', 'file-manager'),
            default                       => __('This zip download was not found. Please start the download again.', 'file-manager'),
        };
    }

    /**
     * Returns the message for a zip that could not be created.
     */
    private static function failedMessage(): string
    {
        return __('The zip could not be created. Please try again.', 'file-manager');
    }
}
