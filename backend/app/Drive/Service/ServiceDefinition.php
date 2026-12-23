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

    private const CLOUD_ID = '/^[A-Za-z0-9!:._-]{1,256}$/';

    private const MAX_NAME_LENGTH = 255;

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
     * Returns the names of the secret fields.
     *
     * @return string[]
     */
    final public function secretKeys(): array
    {
        $secrets = array_filter($this->fields(), static fn (ServiceField $field): bool => $field->secret());

        return array_values(array_map(static fn (ServiceField $field): string => $field->name(), $secrets));
    }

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
     * Returns the setting names the sign-in saves (such as API hosts); an edit keeps them while it keeps the tokens.
     *
     * @return string[]
     */
    public function signInSettingKeys(): array
    {
        return [];
    }

    /**
     * Returns only the settings a sign-in saved, from a saved drive's settings.
     */
    final public function signInSettings(array $settings): array
    {
        return array_intersect_key($settings, array_flip($this->signInSettingKeys()));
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

    /**
     * Returns the start folder of a sign-in drive in clean form (id, name, and driveId when given), or [] when none is set.
     */
    protected static function cleanStartFolder(array $settings): array
    {
        $folder = $settings['startFolder'] ?? null;
        if (!\is_array($folder) || ($folder['id'] ?? '') === '') {
            return [];
        }

        $clean = ['id' => (string) $folder['id'], 'name' => self::plainName((string) ($folder['name'] ?? ''))];
        if (($folder['driveId'] ?? '') !== '') {
            $clean['driveId'] = (string) $folder['driveId'];
        }

        foreach (['id', 'driveId'] as $key) {
            if (isset($clean[$key]) && !preg_match(self::CLOUD_ID, $clean[$key])) {
                throw new InvalidArgumentException('The start folder is not valid. Pick it again.');
            }
        }

        return ['startFolder' => $clean];
    }

    /**
     * Returns the trimmed text of a required setting, or throws with the given message when it is empty.
     */
    protected static function requiredText(array $settings, string $key, string $message): string
    {
        $value = trim((string) ($settings[$key] ?? ''));
        if ($value === '') {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /**
     * Returns a folder name without control characters, at most 255 characters long.
     */
    private static function plainName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name)), 0, self::MAX_NAME_LENGTH);
    }
}
