<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

/**
 * An "Again" turn: the person asks the same question once more, and the new
 * answer stands next to the old one.
 *
 * With a model pick ("Again with …") the turn goes straight to that model.
 * Without one the turn is sorted like any other message, but the answer it
 * replaces still stays out of its history.
 */
final readonly class StreamAgain
{
    /**
     * @param int|null $replaces  the answer this turn replaces, so its history leaves it out; null in incognito, where nothing is stored
     * @param bool     $withModel the person picked the model that answers
     */
    public function __construct(
        public ?int $replaces = null,
        public bool $withModel = true,
    ) {
    }
}
