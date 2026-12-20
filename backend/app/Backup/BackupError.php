<?php

namespace BitApps\FM\Backup;

use BitApps\FM\Backup\Job\BackupBusy;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use InvalidArgumentException;
use Throwable;

\defined('ABSPATH') || exit();

/**
 * Turns a backup failure into a code, an HTTP status and a message that is safe to show: never a server path or a secret.
 */
final class BackupError
{
    public const BUSY = 'backup_busy';

    public const REFUSED = 'backup_refused';

    public const FAILED = 'backup_failed';

    private const FAILED_MESSAGE = 'The backup action failed. Try again.';

    private string $code;

    private int $status;

    private string $message;

    /**
     * Keeps the answer parts.
     */
    private function __construct(string $code, int $status, string $message)
    {
        $this->code    = $code;
        $this->status  = $status;
        $this->message = $message;
    }

    /**
     * Classifies a failure: known failures keep their safe message, anything else gets the fixed text.
     */
    public static function of(Throwable $e): self
    {
        if ($e instanceof BackupBusy) {
            return new self(self::BUSY, 409, $e->getMessage());
        }

        if ($e instanceof BackupRefused || $e instanceof InvalidArgumentException) {
            return new self(self::REFUSED, 422, $e->getMessage());
        }

        if ($e instanceof StorageException || $e instanceof SecretUnreadable) {
            return new self(self::FAILED, 400, $e->getMessage());
        }

        return new self(self::FAILED, 500, self::FAILED_MESSAGE);
    }

    /**
     * Returns the error code.
     */
    public function code(): string
    {
        return $this->code;
    }

    /**
     * Returns the HTTP status.
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * Returns the safe message.
     */
    public function message(): string
    {
        return $this->message;
    }
}
