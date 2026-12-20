<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\EndpointGuard;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\WpHttpTransport;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\Storage\Storage;

/**
 * Builds the storage of a drive from its record, or from form input before the drive is saved.
 */
final class StorageFactory
{
    private SecretBox $secrets;

    /**
     * @var callable(bool): HttpTransport
     */
    private $transportFor;

    private ServiceRegistry $services;

    /**
     * Uses the secret box, a transport maker that takes the "allow insecure endpoint" flag, and the drive services.
     */
    public function __construct(SecretBox $secrets, callable $transportFor, ?ServiceRegistry $services = null)
    {
        $this->secrets      = $secrets;
        $this->transportFor = $transportFor;
        $this->services     = $services ?? ServiceRegistry::forSite();
    }

    /**
     * Returns the factory for this site: its own secret key, WordPress HTTP behind the endpoint guard.
     */
    public static function forSite(): self
    {
        return new self(SecretBox::forSite(), static function (bool $allowInsecure): HttpTransport {
            return new WpHttpTransport(new EndpointGuard($allowInsecure));
        });
    }

    /**
     * Returns the storage of a saved drive; throws SecretUnreadable when its secrets cannot be opened.
     */
    public function forDrive(DriveRecord $drive): Storage
    {
        return $this->forSettings($drive->service(), $drive->settings(), $this->secrets->open($drive->secrets()));
    }

    /**
     * Returns a storage for a service, its settings and plain secrets; throws InvalidArgumentException on bad input.
     */
    public function forSettings(string $service, array $settings, array $secrets): Storage
    {
        $definition = $this->services->get($service);
        $settings   = $definition->cleanSettings($settings);

        return $definition->storage(new DriveContext($settings, $secrets, ($this->transportFor)(!empty($settings['allowInsecure']))));
    }

    /**
     * Returns the settings of a service in their clean form (known keys only); throws InvalidArgumentException on bad input.
     */
    public function cleanSettings(string $service, array $settings): array
    {
        return $this->services->get($service)->cleanSettings($settings);
    }

    /**
     * Returns the names of a service's secret fields; throws InvalidArgumentException for an unknown service.
     *
     * @return string[]
     */
    public function secretKeys(string $service): array
    {
        return $this->services->get($service)->secretKeys();
    }

    /**
     * Returns the drive services.
     */
    public function services(): ServiceRegistry
    {
        return $this->services;
    }
}
