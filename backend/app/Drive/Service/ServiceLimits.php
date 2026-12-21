<?php

namespace BitApps\FM\Drive\Service;

\defined('ABSPATH') || exit();

/**
 * What a drive service can take within short requests: the largest backup part.
 */
final class ServiceLimits
{
    private ?int $maxPartBytes;

    /**
     * Keeps the limit; null means no limit beyond the admin's settings.
     */
    public function __construct(?int $maxPartBytes = null)
    {
        $this->maxPartBytes = $maxPartBytes;
    }

    /**
     * Returns the largest backup zip part in bytes, or null.
     */
    public function maxPartBytes(): ?int
    {
        return $this->maxPartBytes;
    }

    /**
     * Returns the limits as the Drives screen gets them.
     */
    public function toArray(): array
    {
        return ['maxPartBytes' => $this->maxPartBytes];
    }
}
