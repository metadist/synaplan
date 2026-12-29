<?php

declare(strict_types=1);

namespace App\Model;

/**
 * A file of a knowledge folder as a list needs it. Of its text it carries
 * only what a list shows: the whole text can be megabytes, and a folder
 * holds any number of files.
 */
final readonly class FolderFile
{
    /**
     * @param string $text why the file could not be read, or the head of a mail; empty for every other file
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $type,
        public FolderFileState $state,
        public FolderFileOrigin $origin,
        public int $size,
        public int $createdAt,
        public int $updatedAt,
        public bool $hasThumb,
        public string $text = '',
    ) {
    }

    public function isMedia(): bool
    {
        return FileTypes::isMediaFile($this->type, $this->origin->source, $this->origin->kind);
    }
}
