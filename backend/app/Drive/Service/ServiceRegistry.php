<?php

namespace BitApps\FM\Drive\Service;

use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * Every drive service the plugin offers, by key.
 */
final class ServiceRegistry
{
    /**
     * @var array<string, ServiceDefinition>
     */
    private array $services = [];

    /**
     * Keeps the services, by their keys.
     *
     * @param ServiceDefinition[] $services
     */
    public function __construct(array $services)
    {
        foreach ($services as $service) {
            $this->services[$service->key()] = $service;
        }
    }

    /**
     * Returns the registry of this plugin's services.
     */
    public static function forSite(): self
    {
        return new self([new S3Service(), new GoogleService(), new OneDriveService(), new ZohoService()]);
    }

    /**
     * Returns a service, or throws InvalidArgumentException when it is unknown.
     */
    public function get(string $key): ServiceDefinition
    {
        if (!isset($this->services[$key])) {
            throw new InvalidArgumentException('This drive service is not supported.');
        }

        return $this->services[$key];
    }

    /**
     * Returns the display name of a service, or its key when it is unknown (an old record).
     */
    public function label(string $key): string
    {
        return isset($this->services[$key]) ? $this->services[$key]->label() : $key;
    }

    /**
     * Returns every service.
     *
     * @return ServiceDefinition[]
     */
    public function all(): array
    {
        return array_values($this->services);
    }

    /**
     * Returns every service key.
     *
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys($this->services);
    }
}
