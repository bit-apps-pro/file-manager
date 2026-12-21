<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudCache;
use BitApps\FM\Drive\Cloud\CloudStorage;
use BitApps\FM\Drive\Http\EndpointGuard;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Http\WpHttpTransport;
use BitApps\FM\Drive\OAuth\DriveTokenSource;
use BitApps\FM\Drive\OAuth\OAuthClient;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\OAuth\TokenSource;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\Storage\Storage;
use InvalidArgumentException;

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

    private ?DriveTokenStore $tokens;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * Uses the secret box, a transport maker that takes the "allow insecure endpoint" flag, the drive services, the
     * token store of sign-in drives (this site's when null) and a clock in Unix seconds.
     */
    public function __construct(SecretBox $secrets, callable $transportFor, ?ServiceRegistry $services = null, ?DriveTokenStore $tokens = null, ?callable $clock = null)
    {
        $this->secrets      = $secrets;
        $this->transportFor = $transportFor;
        $this->services     = $services ?? ServiceRegistry::forSite();
        $this->tokens       = $tokens;
        $this->clock        = $clock ?? 'time';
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
        return $this->forSettings($drive->service(), $drive->settings(), $this->secrets->open($drive->secrets()), $drive->id());
    }

    /**
     * Returns a storage for a service, its settings and plain secrets; a saved sign-in drive ($driveId) gets its token
     * source. Throws InvalidArgumentException on bad input.
     */
    public function forSettings(string $service, array $settings, array $secrets, ?int $driveId = null): Storage
    {
        $definition = $this->services->get($service);
        $settings   = $definition->cleanSettings($settings) + $definition->signInSettings($settings);
        $transport  = ($this->transportFor)(!empty($settings['allowInsecure']));

        $storage    = $definition->storage(new DriveContext($settings, $secrets, $transport, $this->tokenSource($definition, $driveId), $this->secrets));
        if ($driveId !== null && $storage instanceof CloudStorage) {
            $storage->useCache(new CloudCache($driveId . '|' . $service . '|' . json_encode($settings)));
        }

        return $storage;
    }

    /**
     * Returns the status a saved drive gets from a fresh connection test.
     */
    public function statusAfterTest(DriveRecord $drive): string
    {
        try {
            $this->forDrive($drive)->test();

            return DriveStatus::CONNECTED;
        } catch (SecretUnreadable|SignInRequired $e) {
            return DriveStatus::NEEDS_RECONNECT;
        } catch (StorageException|InvalidArgumentException $e) {
            return DriveStatus::ERROR;
        }
    }

    /**
     * Returns the settings of a service in their clean form (known keys only); throws InvalidArgumentException on bad input.
     */
    public function cleanSettings(string $service, array $settings): array
    {
        return $this->services->get($service)->cleanSettings($settings);
    }

    /**
     * Returns the drive services.
     */
    public function services(): ServiceRegistry
    {
        return $this->services;
    }

    /**
     * Returns the token client of a sign-in service, or null for a service that uses keys.
     */
    public function oauthClient(string $service): ?OAuthClient
    {
        $definition = $this->services->get($service);
        $oauth      = $definition->oauth();

        return $oauth === null ? null : new OAuthClient($oauth, ($this->transportFor)(false), $definition->label());
    }

    /**
     * Returns the token source of a saved sign-in drive, or null.
     */
    private function tokenSource(ServiceDefinition $definition, ?int $driveId): ?TokenSource
    {
        $client = $driveId === null ? null : $this->oauthClient($definition->key());
        if ($client === null) {
            return null;
        }

        $this->tokens ??= new DriveTokenStore(new WpDriveRecords(), $this->secrets, new DriveLock());

        return new DriveTokenSource($driveId, $this->tokens, $client, $this->clock);
    }
}
