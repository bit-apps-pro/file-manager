<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use JsonException;

\defined('ABSPATH') || exit();

/**
 * A private JSON file signed with HMAC-SHA256; reading refuses a file with a missing or wrong signature.
 */
final class SignedJsonFile
{
    private const MAC_ALGORITHM = 'sha256';

    private const SEPARATOR = "\n";

    private string $path;

    private string $key;

    /**
     * Binds the file path to the signing key.
     */
    public function __construct(string $path, string $key)
    {
        if ($key === '') {
            throw new ZipWriterException('A signing key is required.');
        }

        $this->path = $path;
        $this->key  = $key;
    }

    /**
     * Tells whether the file exists.
     */
    public function exists(): bool
    {
        return is_file($this->path);
    }

    /**
     * Signs and saves the data in one step (temp file + rename).
     */
    public function write(array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        FileOps::putPrivateFile($this->path, $this->sign($json) . self::SEPARATOR . $json);
    }

    /**
     * Loads the data after checking its signature; the JSON is never parsed before the check passes.
     */
    public function read(): array
    {
        $raw = is_file($this->path) ? file_get_contents($this->path) : false;
        if ($raw === false) {
            throw new ZipWriterException('The zip job state is missing.');
        }

        $parts = explode(self::SEPARATOR, $raw, 2);
        if (\count($parts) !== 2 || !hash_equals($this->sign($parts[1]), $parts[0])) {
            throw new ZipWriterException('The zip job state has a missing or wrong signature.');
        }

        return $this->decode($parts[1]);
    }

    /**
     * Returns the hex HMAC of a payload.
     */
    private function sign(string $payload): string
    {
        return hash_hmac(self::MAC_ALGORITHM, $payload, $this->key);
    }

    /**
     * Decodes signed JSON into an array.
     */
    private function decode(string $json): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ZipWriterException('The zip job state is damaged.', 0, $e);
        }

        if (!\is_array($data)) {
            throw new ZipWriterException('The zip job state is damaged.');
        }

        return $data;
    }
}
