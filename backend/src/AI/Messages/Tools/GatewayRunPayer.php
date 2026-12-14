<?php

declare(strict_types=1);

namespace App\AI\Messages\Tools;

/**
 * Who pays the rounds of one gateway tool loop: the model they are priced
 * at, and whether the install's key spends the person's Synaplan budget or
 * the person's own provider key does.
 */
final readonly class GatewayRunPayer
{
    public function __construct(
        public int $modelId,
        public bool $operatorPays,
    ) {
    }

    /**
     * @param 'user'|'operator' $keySource
     */
    public static function of(int $modelId, string $keySource): self
    {
        return new self($modelId, 'user' !== $keySource);
    }
}
