<?php

namespace BitApps\FM\Backup;

\defined('ABSPATH') || exit();

/**
 * Signs a backup manifest with a key from the site's auth salt, so a restore can tell a backup this site made from one changed on the drive.
 *
 * The key lives in wp-config.php, never in the database, so the database inside a backup does not reveal it.
 */
final class ManifestSignature
{
    public const KEY_CONTEXT = 'bit-file-manager/backup-manifest/v1';

    private const ALGORITHM = 'sha256';

    private const SALT_SCHEME = 'auth';

    private string $salt;

    /**
     * Keeps the salt the key comes from.
     */
    public function __construct(string $salt)
    {
        $this->salt = $salt;
    }

    /**
     * Returns the signer of the running site.
     */
    public static function forSite(): self
    {
        return new self(wp_salt(self::SALT_SCHEME));
    }

    /**
     * Returns the hex HMAC of manifest fields; the signature field itself and the key order do not count.
     */
    public function sign(array $fields): string
    {
        unset($fields['signature']);

        return hash_hmac(self::ALGORITHM, self::canonicalJson($fields), $this->key());
    }

    /**
     * Tells whether a manifest carries the signature this site would give it.
     */
    public function verify(Manifest $manifest): bool
    {
        return $manifest->signature() !== '' && hash_equals($this->sign($manifest->toArray()), $manifest->signature());
    }

    /**
     * Returns the signing key.
     */
    private function key(): string
    {
        return hash_hmac(self::ALGORITHM, self::KEY_CONTEXT, $this->salt, true);
    }

    /**
     * Returns JSON with every object's keys sorted, so the same fields always give the same text.
     */
    private static function canonicalJson(array $fields): string
    {
        return json_encode(self::sorted($fields), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Sorts the keys of an array and of every array inside it.
     */
    private static function sorted(array $value): array
    {
        ksort($value, SORT_STRING);

        return array_map(static fn ($item) => \is_array($item) ? self::sorted($item) : $item, $value);
    }
}
