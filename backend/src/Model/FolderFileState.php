<?php

declare(strict_types=1);

namespace App\Model;

/** How far a file of a knowledge folder is, and why it could not be read. */
final readonly class FolderFileState
{
    public function __construct(
        public string $status,
        public string $vectorState,
        public ?string $failure = null,
    ) {
    }
}
