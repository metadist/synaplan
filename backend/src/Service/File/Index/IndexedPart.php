<?php

declare(strict_types=1);

namespace App\Service\File\Index;

use App\Service\File\VectorizationService;

/**
 * What one run of {@see VectorizationService::indexChunks()} has done so far,
 * and with which model. The counts grow with every stored window.
 */
final class IndexedPart
{
    /** Chunks taken from the file, stored or not. */
    public int $seen = 0;
    public int $stored = 0;
    /** Chunks the model gave no vector for; they are left out of the index. */
    public int $failed = 0;
    public int $promptTokens = 0;
    public int $totalTokens = 0;
    public int $inputBytes = 0;

    public function __construct(
        public readonly int $modelId,
        public readonly string $provider,
        public readonly string $modelName,
        /** The vector store that takes the file: search looks into one store only. */
        public readonly string $store,
    ) {
    }
}
