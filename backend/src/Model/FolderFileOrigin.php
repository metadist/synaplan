<?php

declare(strict_types=1);

namespace App\Model;

/** Where a file of a knowledge folder came from. */
final readonly class FolderFileOrigin
{
    public function __construct(
        public string $source,
        public ?string $sourceId = null,
        public ?string $kind = null,
    ) {
    }
}
