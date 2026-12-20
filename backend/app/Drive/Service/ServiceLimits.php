<?php

namespace BitApps\FM\Drive\Service;

\defined('ABSPATH') || exit();

/**
 * What a drive service can take within short requests: the largest backup part and file, and whether delete goes to its trash.
 */
final class ServiceLimits
{
    private ?int $maxPartBytes;

    private ?int $maxFileBytes;

    private bool $trash;

    /**
     * Keeps the limits; null means no limit beyond the admin's settings.
     */
    public function __construct(?int $maxPartBytes = null, ?int $maxFileBytes = null, bool $trash = false)
    {
        $this->maxPartBytes = $maxPartBytes;
        $this->maxFileBytes = $maxFileBytes;
        $this->trash        = $trash;
    }

    /**
     * Returns the largest backup zip part in bytes, or null.
     */
    public function maxPartBytes(): ?int
    {
        return $this->maxPartBytes;
    }

    /**
     * Returns the largest file the file manager may upload in bytes, or null.
     */
    public function maxFileBytes(): ?int
    {
        return $this->maxFileBytes;
    }

    /**
     * Tells whether the file manager's delete moves items to the service's trash.
     */
    public function trash(): bool
    {
        return $this->trash;
    }

    /**
     * Returns the limits as the Drives screen gets them.
     */
    public function toArray(): array
    {
        return ['maxPartBytes' => $this->maxPartBytes, 'maxFileBytes' => $this->maxFileBytes, 'trash' => $this->trash];
    }
}
