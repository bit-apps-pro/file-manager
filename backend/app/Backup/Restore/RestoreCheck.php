<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Backup\ManifestSignature;

\defined('ABSPATH') || exit();

/**
 * Refuses a restore that cannot or should not run here: multisite, another site, a newer format, another table prefix, a changed backup, too little disk.
 */
final class RestoreCheck
{
    public const DISK_MARGIN_BYTES = 50 * 1048576;

    private const BYTES_PER_MB = 1048576;

    /**
     * @var callable(): array{multisite: bool, siteUrl: string, tablePrefix: string}
     */
    private $siteFacts;

    private ManifestSignature $signature;

    /**
     * @var callable(): float
     */
    private $freeBytes;

    /**
     * Keeps the site facts, the manifest signer and the free-disk reader.
     *
     * @param callable(): array{multisite: bool, siteUrl: string, tablePrefix: string} $siteFacts
     * @param callable(): float                                                        $freeBytes
     */
    public function __construct(callable $siteFacts, ManifestSignature $signature, callable $freeBytes)
    {
        $this->siteFacts = $siteFacts;
        $this->signature = $signature;
        $this->freeBytes = $freeBytes;
    }

    /**
     * Throws BackupRefused with a message for the admin unless this backup may be restored here with these choices.
     */
    public function assertCanRestore(Manifest $manifest, RestoreOptions $options, string $typedId): void
    {
        $site = ($this->siteFacts)();
        if ($site['multisite']) {
            throw new BackupRefused('Restore is not available on multisite.');
        }

        if ($manifest->format() > Manifest::FORMAT) {
            throw new BackupRefused('This backup was made by a newer version of Bit File Manager. Update the plugin first.');
        }

        if (!$this->isSameSite($manifest)) {
            throw new BackupRefused(\sprintf('This backup is from another site (%s). Restore it only on that site.', self::siteKey($manifest->siteUrl())));
        }

        if ($manifest->tablePrefix() !== $site['tablePrefix']) {
            throw new BackupRefused(\sprintf('This backup uses the table prefix %s, but this site uses %s.', $manifest->tablePrefix(), $site['tablePrefix']));
        }

        if (!$this->isSigned($manifest) && !($options->trustUnsigned() && hash_equals($manifest->id(), $typedId))) {
            throw new BackupRefused('This backup was changed or was made with other site keys. Type the backup ID to restore it anyway.');
        }

        $needed = $this->neededBytes($manifest, $options);
        if ($this->freeBytes() < $needed) {
            throw new BackupRefused(\sprintf('Not enough free disk space. The restore needs about %d MB.', (int) ceil($needed / self::BYTES_PER_MB)));
        }
    }

    /**
     * Tells whether the backup was made on this site: same host and path; the scheme does not count.
     */
    public function isSameSite(Manifest $manifest): bool
    {
        return self::siteKey($manifest->siteUrl()) === self::siteKey(($this->siteFacts)()['siteUrl']);
    }

    /**
     * Tells whether the manifest carries this site's signature.
     */
    public function isSigned(Manifest $manifest): bool
    {
        return $this->signature->verify($manifest);
    }

    /**
     * Returns the free bytes on the disk that holds the restore work folder.
     */
    public function freeBytes(): float
    {
        return ($this->freeBytes)();
    }

    /**
     * Returns the local disk a restore needs: the unpacked size of the chosen parts (or their packed size when unknown), the largest part and a margin.
     */
    public function neededBytes(Manifest $manifest, RestoreOptions $options): int
    {
        $parts   = array_filter($manifest->parts(), static fn (array $part): bool => \in_array($part['source'], $options->partSources(), true));
        $sizes   = array_column($parts, 'size');
        $unpacks = array_map(static fn (array $part): int => $part['rawBytes'] ?? $part['size'], $parts);

        return (int) array_sum($unpacks) + ($sizes === [] ? 0 : max($sizes)) + self::DISK_MARGIN_BYTES;
    }

    /**
     * Returns the host (lower case) and path (no trailing slash) of a URL.
     */
    private static function siteKey(string $url): string
    {
        $parts = parse_url($url);

        return strtolower((string) ($parts['host'] ?? '')) . rtrim((string) ($parts['path'] ?? ''), '/');
    }
}
