<?php

namespace BitApps\FM\Http\Services;

use Throwable;

\defined('ABSPATH') || exit();

/**
 * Writes drive and backup events to the Logs screen; a log that cannot be written never stops the work it describes.
 */
final class ActivityLog
{
    /**
     * @var callable(string, array, null|int): mixed
     */
    private $save;

    /**
     * Uses the function that saves one row: command, details and user ID (null = the current user).
     *
     * @param callable(string, array, null|int): mixed $save
     */
    public function __construct(callable $save)
    {
        $this->save = $save;
    }

    /**
     * Returns the log of this site.
     */
    public static function forSite(): self
    {
        return new self([new LogService(), 'save']);
    }

    /**
     * Saves an event about a drive, with short plain-text notes; never pass secrets in the notes.
     *
     * @param string[] $notes
     */
    public function record(string $command, string $service, string $driveName, array $notes = [], ?int $userId = null): void
    {
        try {
            ($this->save)($command, ['service' => $service, 'drive' => $driveName, 'notes' => $notes], $userId);
        } catch (Throwable $e) {
            return;
        }
    }
}
