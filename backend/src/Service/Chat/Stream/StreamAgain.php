<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

/**
 * An "Again with …" turn: the person asks the same question once more, as a
 * rule with another model, and the new answer stands next to the old one.
 */
final readonly class StreamAgain
{
    /**
     * @param int|null $replaces the answer this turn replaces, so its history leaves it out; null in incognito, where nothing is stored
     */
    public function __construct(
        public ?int $replaces = null,
    ) {
    }
}
