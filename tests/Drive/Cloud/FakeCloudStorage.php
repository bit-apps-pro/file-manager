<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud;

use BitApps\FM\Drive\Cloud\CloudItem;
use BitApps\FM\Drive\Cloud\CloudStorage;
use BitApps\FM\Drive\Http\HttpResponse;

/**
 * A cloud storage whose service lives in arrays, to test the shared base; records every hook call.
 */
final class FakeCloudStorage extends CloudStorage
{
    public const PARTIAL = 'partial';

    public const WHOLE = 'whole';

    public const WRONG_RANGE = 'wrong';

    public const FAILED = 'failed';

    public string $rangeMode = self::PARTIAL;

    /**
     * @var string[]
     */
    public array $calls = [];

    /**
     * @var array<string, array{item: CloudItem, parent: string, content: string}>
     */
    private array $items = [];

    /**
     * @var array<string, array{parent: string, name: string, size: int, bytes: string, replace: ?string}>
     */
    private array $sessions = [];

    private int $nextId = 0;

    /**
     * Adds a folder or file (content null = folder) under a parent ID and returns its ID.
     */
    public function add(string $parent, string $name, ?string $content, bool $locked = false): string
    {
        $id               = 'id' . (++$this->nextId);
        $this->items[$id] = ['item' => new CloudItem($id, $name, $content === null, \strlen((string) $content), 100, '', $locked, $this->nextId), 'parent' => $parent, 'content' => (string) $content];

        return $id;
    }

    /**
     * Returns the content of the file with this name under a parent, or null.
     */
    public function contentOf(string $parent, string $name): ?string
    {
        foreach ($this->items as $entry) {
            if ($entry['parent'] === $parent && $entry['item']->name() === $name) {
                return $entry['content'];
            }
        }

        return null;
    }

    /**
     * Returns how many items with this name live under a parent.
     */
    public function countOf(string $parent, string $name): int
    {
        return \count(array_filter($this->items, static fn (array $entry): bool => $entry['parent'] === $parent && $entry['item']->name() === $name));
    }

    /**
     * Renames an item as another program would, without the plugin.
     */
    public function renameElsewhere(string $parent, string $name, string $newName): void
    {
        foreach ($this->items as $id => $entry) {
            if ($entry['parent'] === $parent && $entry['item']->name() === $name) {
                $this->items[$id]['item'] = new CloudItem($id, $newName, $entry['item']->isFolder(), $entry['item']->size(), 100, '', false, $entry['item']->created());
            }
        }
    }

    protected function rootId(): string
    {
        return 'root';
    }

    protected function chunkSize(): int
    {
        return 4;
    }

    protected function listChildren(string $folderId): array
    {
        $this->calls[] = 'list:' . $folderId;
        $children      = [];
        foreach ($this->items as $entry) {
            if ($entry['parent'] === $folderId) {
                $children[] = $entry['item'];
            }
        }

        return $children;
    }

    protected function downloadTo(string $id, ?array $range, string $localFile): HttpResponse
    {
        $content = $this->items[$id]['content'];
        if ($range === null || $this->rangeMode === self::WHOLE) {
            file_put_contents($localFile, $content);

            return new HttpResponse(200, [], '');
        }

        if ($this->rangeMode === self::FAILED) {
            return new HttpResponse(500, [], '');
        }

        [$offset, $length] = $range;
        $start             = $this->rangeMode === self::WRONG_RANGE ? 0 : $offset;
        $part              = substr($content, $start, $length);
        file_put_contents($localFile, $part);
        $header = 'bytes ' . $start . '-' . ($start + \strlen($part) - 1) . '/' . \strlen($content);

        return new HttpResponse(206, ['Content-Range' => $header], '');
    }

    protected function createFolder(string $parentId, string $name): CloudItem
    {
        $this->calls[] = 'createFolder:' . $name;

        return $this->items[$this->add($parentId, $name, null)]['item'];
    }

    protected function trashItem(string $id): void
    {
        $this->calls[] = 'trash:' . $id;
        unset($this->items[$id]);
    }

    protected function deleteItem(string $id): void
    {
        $this->calls[] = 'delete:' . $id;
        unset($this->items[$id]);
    }

    protected function moveItem(string $id, string $newParentId, string $newName): CloudItem
    {
        $this->calls[]              = 'move:' . $id;
        $old                        = $this->items[$id]['item'];
        $this->items[$id]['item']   = new CloudItem($id, $newName, $old->isFolder(), $old->size());
        $this->items[$id]['parent'] = $newParentId;

        return $this->items[$id]['item'];
    }

    protected function copyItem(CloudItem $item, string $newParentId, string $newName): CloudItem
    {
        $this->calls[] = 'copy:' . $item->id();

        return $this->items[$this->add($newParentId, $newName, $this->items[$item->id()]['content'])]['item'];
    }

    protected function simpleUpload(string $parentId, string $name, string $localFile, ?string $replaceId): CloudItem
    {
        $this->calls[] = 'simpleUpload:' . $name . ':' . ($replaceId ?? '-');

        return $this->store($parentId, $name, (string) file_get_contents($localFile), $replaceId);
    }

    protected function openSession(string $parentId, string $name, int $size, ?string $replaceId): string
    {
        $this->calls[]         = 'openSession:' . $name . ':' . $size;
        $id                    = 'session-' . \count($this->sessions);
        $this->sessions[$id]   = ['parent' => $parentId, 'name' => $name, 'size' => $size, 'bytes' => '', 'replace' => $replaceId];

        return $id;
    }

    protected function sendChunk(string $sessionId, string $bytes, int $offset, int $total): ?CloudItem
    {
        $this->calls[] = 'sendChunk:' . $offset . ':' . $total;
        $this->sessions[$sessionId]['bytes'] .= $bytes;
        $session = $this->sessions[$sessionId];
        if (\strlen($session['bytes']) < $total) {
            return null;
        }

        return $this->store($session['parent'], $session['name'], $session['bytes'], $session['replace']);
    }

    protected function closeSession(string $sessionId): void
    {
        $this->calls[] = 'closeSession:' . $sessionId;
        unset($this->sessions[$sessionId]);
    }

    protected function rootChoices(): array
    {
        return [['id' => 'root', 'name' => 'My files']];
    }

    /**
     * Saves uploaded content as a new file, or into the file being replaced.
     */
    private function store(string $parentId, string $name, string $content, ?string $replaceId): CloudItem
    {
        if ($replaceId !== null) {
            unset($this->items[$replaceId]);
        }

        return $this->items[$this->add($parentId, $name, $content)]['item'];
    }
}
