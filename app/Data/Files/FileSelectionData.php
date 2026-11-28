<?php

namespace App\Data\Files;

use Illuminate\Support\Collection;

readonly class FileSelectionData
{
    public const string FILE_PREFIX = 'file_';

    public const string FOLDER_PREFIX = 'folder_';

    /**
     * @param  list<int>  $fileIds
     * @param  list<int>  $folderIds
     */
    public function __construct(
        public array $fileIds = [],
        public array $folderIds = [],
    ) {}

    /**
     * @param  array<int, string>  $selectedIds
     */
    public static function fromIds(array $selectedIds): self
    {
        $items = collect($selectedIds);

        return new self(
            fileIds: self::extractPrefixedIds($items, self::FILE_PREFIX),
            folderIds: self::extractPrefixedIds($items, self::FOLDER_PREFIX),
        );
    }

    public static function forSingleFile(int $fileId): self
    {
        return new self(fileIds: [$fileId]);
    }

    public static function forSingleFolder(int $folderId): self
    {
        return new self(folderIds: [$folderId]);
    }

    public function isEmpty(): bool
    {
        return $this->fileIds === [] && $this->folderIds === [];
    }

    public function isSingleFile(): bool
    {
        return count($this->fileIds) === 1 && $this->folderIds === [];
    }

    public function singleFileId(): ?int
    {
        return $this->isSingleFile() ? $this->fileIds[0] : null;
    }

    /**
     * @param  Collection<int, string>  $items
     * @return list<int>
     */
    private static function extractPrefixedIds(Collection $items, string $prefix): array
    {
        return $items
            ->filter(fn (mixed $item): bool => is_string($item) && str_starts_with($item, $prefix))
            ->map(fn (string $item): int => (int) substr($item, strlen($prefix)))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }
}
