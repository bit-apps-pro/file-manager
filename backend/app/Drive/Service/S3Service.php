<?php

namespace BitApps\FM\Drive\Service;

use BitApps\FM\Drive\S3\S3Client;
use BitApps\FM\Drive\S3\S3Config;
use BitApps\FM\Drive\S3\S3Storage;
use BitApps\FM\Drive\S3\SigV4Signer;
use BitApps\FM\Drive\Storage\Storage;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * S3-compatible storage (AWS, Cloudflare R2, MinIO, …) with an access key and a secret key.
 */
final class S3Service extends ServiceDefinition
{
    public const KEY = 's3';

    public const MAX_SECRET_LENGTH = 256;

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
        return 'S3-compatible';
    }

    /**
     * @inheritDoc
     */
    public function kind(): string
    {
        return self::KEYS;
    }

    /**
     * @inheritDoc
     */
    public function fields(): array
    {
        return [
            new ServiceField('endpoint', __('Endpoint', 'file-manager'), ServiceField::URL, true),
            new ServiceField('region', __('Region', 'file-manager'), ServiceField::TEXT, true),
            new ServiceField('bucket', __('Bucket', 'file-manager'), ServiceField::TEXT, true),
            new ServiceField('pathStyle', __('Use path-style addresses', 'file-manager'), ServiceField::SWITCH),
            new ServiceField('prefix', __('Folder in the bucket', 'file-manager'), ServiceField::TEXT, false, [], __('Optional. The drive shows only this folder.', 'file-manager')),
            new ServiceField('allowInsecure', __('Allow http (not secure)', 'file-manager'), ServiceField::SWITCH, false, [], __('Only for a server in your own private network. Files travel without encryption.', 'file-manager')),
            new ServiceField('accessKey', __('Access key', 'file-manager'), ServiceField::SECRET, true),
            new ServiceField('secretKey', __('Secret key', 'file-manager'), ServiceField::SECRET, true),
        ];
    }

    /**
     * @inheritDoc
     */
    public function secretKeys(): array
    {
        return ['accessKey', 'secretKey'];
    }

    /**
     * @inheritDoc
     */
    public function cleanSettings(array $settings): array
    {
        return S3Config::fromSettings($settings)->toSettings();
    }

    /**
     * @inheritDoc
     */
    public function storage(DriveContext $context): Storage
    {
        $config    = S3Config::fromSettings($context->settings());
        $accessKey = (string) ($context->secrets()['accessKey'] ?? '');
        $secretKey = (string) ($context->secrets()['secretKey'] ?? '');
        if ($accessKey === '' || $secretKey === '') {
            throw new InvalidArgumentException('The access key and the secret key are required.');
        }

        if (\strlen($accessKey) > self::MAX_SECRET_LENGTH || \strlen($secretKey) > self::MAX_SECRET_LENGTH) {
            throw new InvalidArgumentException(\sprintf('The access key and the secret key must be at most %d characters.', self::MAX_SECRET_LENGTH));
        }

        return new S3Storage(new S3Client($config, new SigV4Signer($accessKey, $secretKey, $config->region()), $context->transport()), $config);
    }
}
