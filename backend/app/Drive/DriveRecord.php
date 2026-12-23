<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use InvalidArgumentException;

/**
 * One connected cloud drive: its settings, its encrypted secrets and its access rules.
 */
final class DriveRecord
{
    private ?int $id;

    private string $name;

    private string $service;

    private string $status;

    private array $settings;

    private string $secrets;

    private array $access;

    private int $createdBy;

    private string $createdAt;

    private string $updatedAt;

    /**
     * Holds the drive values; $secrets is the sealed (encrypted) text, never plain secrets.
     */
    public function __construct(?int $id, string $name, string $service, string $status, array $settings, string $secrets, array $access, int $createdBy, string $createdAt = '', string $updatedAt = '')
    {
        $this->id        = $id;
        $this->name      = $name;
        $this->service   = $service;
        $this->status    = self::validStatus($status);
        $this->settings  = $settings;
        $this->secrets   = $secrets;
        $this->access    = $access;
        $this->createdBy = $createdBy;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    /**
     * Returns the drive id, or null before the drive is saved.
     */
    public function id(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the name shown in the file manager.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Returns the service key, one of ServiceRegistry's keys.
     */
    public function service(): string
    {
        return $this->service;
    }

    /**
     * Returns the status, one of DriveStatus.
     */
    public function status(): string
    {
        return $this->status;
    }

    /**
     * Returns the settings that are not secret (endpoint, bucket, ...).
     */
    public function settings(): array
    {
        return $this->settings;
    }

    /**
     * Returns the sealed secrets text.
     */
    public function secrets(): string
    {
        return $this->secrets;
    }

    /**
     * Returns the access rules.
     */
    public function access(): array
    {
        return $this->access;
    }

    /**
     * Returns the id of the user who added the drive.
     */
    public function createdBy(): int
    {
        return $this->createdBy;
    }

    /**
     * Returns the time the drive was added (MySQL datetime, UTC).
     */
    public function createdAt(): string
    {
        return $this->createdAt;
    }

    /**
     * Returns the time the drive last changed (MySQL datetime, UTC).
     */
    public function updatedAt(): string
    {
        return $this->updatedAt;
    }

    /**
     * Returns a copy with another id.
     */
    public function withId(int $id): self
    {
        return $this->copy(['id' => $id]);
    }

    /**
     * Returns a copy with another name.
     */
    public function withName(string $name): self
    {
        return $this->copy(['name' => $name]);
    }

    /**
     * Returns a copy with another status.
     */
    public function withStatus(string $status): self
    {
        return $this->copy(['status' => self::validStatus($status)]);
    }

    /**
     * Returns a copy with other settings.
     */
    public function withSettings(array $settings): self
    {
        return $this->copy(['settings' => $settings]);
    }

    /**
     * Returns a copy with other sealed secrets.
     */
    public function withSecrets(string $secrets): self
    {
        return $this->copy(['secrets' => $secrets]);
    }

    /**
     * Returns a copy with other access rules.
     */
    public function withAccess(array $access): self
    {
        return $this->copy(['access' => $access]);
    }

    /**
     * Returns a copy with other stored times.
     */
    public function withTimes(string $createdAt, string $updatedAt): self
    {
        return $this->copy(['createdAt' => $createdAt, 'updatedAt' => $updatedAt]);
    }

    /**
     * Returns the drive as an array that is safe to send to the browser: no secrets, only whether they are saved.
     */
    public function toPublicArray(): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'service'      => $this->service,
            'status'       => $this->status,
            'settings'     => $this->settings,
            'access'       => $this->access,
            'secretsSaved' => $this->secrets !== '',
            'createdBy'    => $this->createdBy,
            'createdAt'    => $this->createdAt,
            'updatedAt'    => $this->updatedAt,
        ];
    }

    /**
     * Returns a new record with the given fields changed.
     */
    private function copy(array $changes): self
    {
        $copy = clone $this;
        foreach ($changes as $field => $value) {
            $copy->{$field} = $value;
        }

        return $copy;
    }

    /**
     * Returns the status when it is known, or throws.
     */
    private static function validStatus(string $status): string
    {
        if (!\in_array($status, DriveStatus::all(), true)) {
            throw new InvalidArgumentException('Unknown drive status.');
        }

        return $status;
    }
}
