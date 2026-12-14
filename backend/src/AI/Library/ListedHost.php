<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * One host that serves a listed model: an OpenRouter endpoint or a Hugging
 * Face inference provider. TensorX is its own only host and lists none.
 */
final readonly class ListedHost
{
    /**
     * @param list<string> $features the host's own `tool_use` and
     *                               `structured_output`, where the source
     *                               states them per host
     */
    public function __construct(
        /** OpenRouter's endpoint tag (`io-net/fp8`) or the Hugging Face provider slug (`featherless-ai`). */
        public string $id,
        public string $name,
        public ListedPrices $prices,
        /** `int4`, `fp8`, `bf16`, …; null when the source does not say. */
        public ?string $quantization,
        public ?int $contextWindow,
        public ?int $maxOutput,
        /** Percent over the last day, when the source reports it. */
        public ?float $uptimeDay,
        public bool $live,
        /**
         * True when the source lists this host as keeping no prompt data, abuse
         * checks included; false when it keeps them, even for a while
         * (OpenRouter's Safety Retention); null when the source does not say.
         */
        public ?bool $zeroRetention,
        public array $features = [],
    ) {
    }
}
