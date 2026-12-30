<?php

declare(strict_types=1);

namespace App\Service\File\Index;

/**
 * A worker has put the last part of a file into the index. Not sent for a
 * file that was indexed inside its request: there the caller goes on itself.
 */
final readonly class FileIndexed
{
    public function __construct(
        public int $fileId,
        public int $userId,
        public string $groupKey,
    ) {
    }
}
