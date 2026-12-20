<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Drive\Service\ServiceField;
use BitApps\FM\Drive\Service\ServiceLimits;
use BitApps\FM\Drive\Storage\Storage;

require_once __DIR__ . '/InMemoryStorage.php';

/**
 * A sign-in service for tests: client ID and tenant in settings, client secret and tokens in secrets.
 */
final class FakeOAuthService extends ServiceDefinition
{
    public const KEY = 'fakeoauth';

    public ?DriveContext $lastContext = null;

    /**
     * @var null|callable(DriveContext): void
     */
    public $onStorage;

    public bool $pkce = false;

    public ?int $maxPartBytes = null;

    public ?Storage $storage = null;

    /**
     * Returns the backup part cap the test set.
     */
    public function limits(): ServiceLimits
    {
        return new ServiceLimits($this->maxPartBytes);
    }

    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return 'Fake Cloud';
    }

    /**
     * @inheritDoc
     */
    public function kind(): string
    {
        return self::OAUTH;
    }

    /**
     * @inheritDoc
     */
    public function fields(): array
    {
        return [
            new ServiceField('clientId', 'Client ID', ServiceField::TEXT, true),
            new ServiceField('clientSecret', 'Client secret', ServiceField::SECRET, true),
            new ServiceField('tenant', 'Tenant', ServiceField::TEXT),
        ];
    }

    /**
     * @inheritDoc
     */
    public function secretKeys(): array
    {
        return ['clientSecret'];
    }

    /**
     * @inheritDoc
     */
    public function signInKeys(): array
    {
        return ['clientId', 'clientSecret', 'tenant'];
    }

    /**
     * @inheritDoc
     */
    public function signInSettingKeys(): array
    {
        return ['apiHost'];
    }

    /**
     * @inheritDoc
     */
    public function oauth(): OAuthDefinition
    {
        return new OAuthDefinition(
            'https://auth.example.com/{tenant}/authorize',
            'https://auth.example.com/{tenant}/token',
            'https://auth.example.com/revoke',
            ['files', 'offline'],
            ' ',
            $this->pkce,
            ['prompt' => 'consent']
        );
    }

    /**
     * @inheritDoc
     */
    public function cleanSettings(array $settings): array
    {
        return ['clientId' => (string) ($settings['clientId'] ?? ''), 'tenant' => (string) ($settings['tenant'] ?? 'common')] + self::cleanStartFolder($settings);
    }

    /**
     * @inheritDoc
     */
    public function storage(DriveContext $context): Storage
    {
        $this->lastContext = $context;
        if ($this->onStorage !== null) {
            ($this->onStorage)($context);
        }

        return $this->storage ?? new InMemoryStorage();
    }
}
