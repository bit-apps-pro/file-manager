<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\EndpointGuard;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\WpHttpTransport;
use BitApps\FM\Drive\S3\S3Client;
use BitApps\FM\Drive\S3\S3Config;
use BitApps\FM\Drive\S3\S3Storage;
use BitApps\FM\Drive\S3\SigV4Signer;
use BitApps\FM\Drive\Secret\SecretBox;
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

    /**
     * Uses the secret box and a transport maker that takes the "allow insecure endpoint" flag.
     */
    public function __construct(SecretBox $secrets, callable $transportFor)
    {
        $this->secrets      = $secrets;
        $this->transportFor = $transportFor;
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
        if ($service !== DriveService::S3) {
            throw new InvalidArgumentException('This drive service is not supported.');
        }

        $accessKey = (string) ($secrets['accessKey'] ?? '');
        $secretKey = (string) ($secrets['secretKey'] ?? '');
        if ($accessKey === '' || $secretKey === '') {
            throw new InvalidArgumentException('The access key and the secret key are required.');
        }

        $config = S3Config::fromSettings($settings);
        $client = new S3Client($config, new SigV4Signer($accessKey, $secretKey, $config->region()), ($this->transportFor)($config->allowInsecure()));

        return new S3Storage($client, $config);
    }
}
