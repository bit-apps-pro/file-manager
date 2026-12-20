<?php

namespace BitApps\FM\Backup;

\defined('ABSPATH') || exit();

/**
 * What a screen shows about one backup on a drive, and which of its files may be downloaded.
 */
final class BackupSummary
{
    public const COMPLETE = 'complete';

    public const INCOMPLETE = 'incomplete';

    private string $id;

    private string $status;

    private string $createdAt;

    private ?array $contents;

    private int $warningCount;

    /**
     * @var array<int, array{name: string, size: int}>
     */
    private array $files;

    private ?int $format;

    private bool $encrypted;

    /**
     * Keeps checked facts.
     *
     * @param array<int, array{name: string, size: int}> $files
     */
    private function __construct(string $id, string $status, string $createdAt, ?array $contents, int $warningCount, array $files, ?int $format, bool $encrypted)
    {
        $this->id           = $id;
        $this->status       = $status;
        $this->createdAt    = $createdAt;
        $this->contents     = $contents;
        $this->warningCount = $warningCount;
        $this->files        = $files;
        $this->format       = $format;
        $this->encrypted    = $encrypted;
    }

    /**
     * Builds the summary of a complete backup: the manifest and the parts it lists.
     */
    public static function complete(Manifest $manifest, int $manifestSize): self
    {
        $files = [['name' => BackupPaths::MANIFEST, 'size' => $manifestSize]];
        foreach ($manifest->parts() as $part) {
            $files[] = ['name' => $part['file'], 'size' => $part['size']];
        }

        $createdAt = $manifest->createdAt() !== '' ? $manifest->createdAt() : BackupId::isoTime($manifest->id());

        return new self($manifest->id(), self::COMPLETE, $createdAt, $manifest->contents(), $manifest->warningCount(), $files, $manifest->format(), $manifest->isEncrypted());
    }

    /**
     * Builds the summary of a backup without a usable manifest: only the part files found in its folder; encrypted when any part is.
     *
     * @param array<string, int> $listed file name => size
     */
    public static function incomplete(string $id, array $listed): self
    {
        $files = [];
        foreach ($listed as $name => $size) {
            if (BackupPaths::isPartName((string) $name)) {
                $files[] = ['name' => (string) $name, 'size' => $size];
            }
        }

        $encrypted = array_filter($files, static fn (array $file): bool => BackupPaths::isEncryptedPart($file['name'])) !== [];

        return new self($id, self::INCOMPLETE, BackupId::isoTime($id), null, 0, $files, null, $encrypted);
    }

    /**
     * Returns the backup ID.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Tells whether a file name is one of the backup's downloadable files.
     */
    public function hasFile(string $name): bool
    {
        return \in_array($name, array_column($this->files, 'name'), true);
    }

    /**
     * Returns the summary for a screen or ability; size is the sum of the parts.
     */
    public function toPublicArray(): array
    {
        $parts = array_filter($this->files, static fn (array $file): bool => $file['name'] !== BackupPaths::MANIFEST);

        return [
            'id'           => $this->id,
            'createdAt'    => $this->createdAt,
            'status'       => $this->status,
            'size'         => (int) array_sum(array_column($parts, 'size')),
            'contents'     => $this->contents,
            'warningCount' => $this->warningCount,
            'files'        => $this->files,
            'format'       => $this->format,
            'encrypted'    => $this->encrypted,
        ];
    }
}
