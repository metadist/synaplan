<?php

declare(strict_types=1);

namespace App\Service\File\Index;

/**
 * One text to be indexed for a file, and what is to happen once all of it is
 * in the index. The rest of a large text is indexed later by a worker, so
 * everything a caller wants done at the end is named here.
 */
final readonly class IndexRequest
{
    /**
     * @param int         $userId       who the index entries belong to and who pays for the embedding
     * @param string|null $markdown     chunked instead of the text when an extractor returned it
     * @param float|null  $until        when the request stops indexing itself; null for the usual time from now
     * @param bool        $retainSource false deletes the stored binary once the text is in the index
     * @param string|null $usageSource  counts the file as read by `$readerId` under this source; null when the caller counts it
     */
    public function __construct(
        public string $text,
        public int $userId,
        public string $groupKey,
        public int $fileType,
        public ?string $markdown = null,
        public ?int $modelId = null,
        public ?float $until = null,
        public bool $retainSource = true,
        public ?string $usageSource = null,
        public ?int $readerId = null,
    ) {
    }
}
