<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

/**
 * The cloud services a drive can connect to, with their display names.
 */
final class DriveService
{
    public const S3 = 's3';

    private const LABELS = [self::S3 => 'S3-compatible'];

    /**
     * Returns every service id.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return array_keys(self::LABELS);
    }

    /**
     * Returns the display name of a service, or the id itself when it is unknown.
     */
    public static function label(string $service): string
    {
        return self::LABELS[$service] ?? $service;
    }
}
