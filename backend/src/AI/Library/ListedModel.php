<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * One model as a source lists it, normalized (02 §2.1). `providerId` is what
 * a row would send as the model: the slug for OpenRouter and TensorX, the
 * `<model>:<host>` pin for Hugging Face.
 */
final readonly class ListedModel
{
    /**
     * @param list<ListedHost> $hosts the hosts the listing names: OpenRouter's
     *                                zero-retention endpoints of this model, the
     *                                one pinned Hugging Face host, none for TensorX
     */
    public function __construct(
        public string $source,
        public string $providerId,
        public string $name,
        /** The lab behind the model (`alibaba`, `zhipu`), as `meta.family` spells it. */
        public string $lab,
        /** The same model across sources: a Hugging Face id, lower case. */
        public string $groupKey,
        public ListedCapabilities $capabilities,
        public ListedPrices $prices,
        public ListedFacts $facts,
        public ?string $description = null,
        public array $hosts = [],
    ) {
    }

    /** A `:free` variant, or a model listed at a price of 0. */
    public function isFree(): bool
    {
        return $this->prices->isFree() || str_ends_with($this->providerId, ':free');
    }
}
