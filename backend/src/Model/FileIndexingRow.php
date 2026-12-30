<?php

declare(strict_types=1);

namespace App\Model;

/** Where a file stands while its text goes into the index. */
final readonly class FileIndexingRow
{
    public const STATUS = 'vectorizing';

    public function __construct(
        public int $userId,
        public string $path,
        public string $status,
        public ?string $groupKey,
    ) {
    }

    public function isIndexing(): bool
    {
        return self::STATUS === $this->status;
    }
}
