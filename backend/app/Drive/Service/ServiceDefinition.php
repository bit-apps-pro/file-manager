<?php

namespace BitApps\FM\Drive\Service;

use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\Storage\Storage;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * One drive service: its fields, limits and setup guide as data, and how it builds a drive's storage.
 */
abstract class ServiceDefinition
{
    public const KEYS = 'keys';

    public const OAUTH = 'oauth';

    /**
     * Returns the service's key, stored in drive records.
     */
    abstract public function key(): string;

    /**
     * Returns the service's display name.
     */
    abstract public function label(): string;

    /**
     * Returns how a drive connects: KEYS (the admin types keys) or OAUTH (sign-in).
     */
    abstract public function kind(): string;

    /**
     * Returns the fields the Drives screen shows, in order.
     *
     * @return ServiceField[]
     */
    abstract public function fields(): array;

    /**
     * Returns the names of the secret fields; they match the fields whose type is secret.
     *
     * @return string[]
     */
    abstract public function secretKeys(): array;

    /**
     * Returns the setting and secret names that a sign-in depends on; changing one drops the saved tokens.
     *
     * @return string[]
     */
    public function signInKeys(): array
    {
        return [];
    }

    /**
     * Returns the settings in their clean form (known keys only), or throws InvalidArgumentException with a message for the admin.
     */
    abstract public function cleanSettings(array $settings): array;

    /**
     * Returns the storage of a drive from its clean settings and plain secrets.
     *
     * @throws InvalidArgumentException when a required secret is missing or not valid
     */
    abstract public function storage(DriveContext $context): Storage;

    /**
     * Returns how the service signs in, or null for a service that uses keys.
     */
    public function oauth(): ?OAuthDefinition
    {
        return null;
    }

    /**
     * Returns what the service can take within short requests.
     */
    public function limits(): ServiceLimits
    {
        return new ServiceLimits();
    }

    /**
     * Returns the setup steps the Drives screen shows next to the form.
     *
     * @return string[]
     */
    public function guide(): array
    {
        return [];
    }

    /**
     * Returns the service as the Drives screen gets it: no secret values.
     */
    public function toPublicArray(): array
    {
        return [
            'id'     => $this->key(),
            'label'  => $this->label(),
            'kind'   => $this->kind(),
            'fields' => array_map(static fn (ServiceField $field): array => $field->toArray(), $this->fields()),
            'limits' => $this->limits()->toArray(),
            'guide'  => $this->guide(),
        ];
    }
}
