<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * Facts about a listed model that the workspace's limits and the Library's
 * chips read. Null means the source does not say.
 */
final readonly class ListedFacts
{
    public function __construct(
        public ?bool $openWeights = null,
        /** The model has at least one host that keeps no prompt data. */
        public ?bool $zeroRetention = null,
        /** `EU` when every call stays in the EU; null when the host varies. */
        public ?string $jurisdiction = null,
        public ?string $quantization = null,
        /** `Y-m-d`: the source retires the model on that day. */
        public ?string $expiresOn = null,
        /** The dated version behind the id (OpenRouter `canonical_slug`). */
        public ?string $canonicalSlug = null,
        public ?string $knowledgeCutoff = null,
    ) {
    }
}
