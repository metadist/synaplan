<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What the model of a new chat run is asked with: the provider and model the
 * turn chose, the answer language, the base system prompt, and the
 * transcript after it, the model's price for the cost estimate, and its
 * context window in tokens for the compaction.
 *
 * `maxOutput` is the most tokens one call may write, thinking included: the
 * smaller of the model's own ceiling and the plan's. Null leaves it to the
 * provider's default.
 *
 * `remembers` is true when the base prompt told the model that memories
 * change after this turn: the run then runs the memory step once it has
 * answered ({@see ChatRunMemory}). A continued run takes the decision over
 * from the run it continues ({@see ChatRunContinuation::carry()}).
 *
 * `incognito` names the incognito session of the tab that sent the turn and
 * its "Use saved memories and knowledge": the run then has no chat and lives
 * in Redis only.
 */
final readonly class ChatRunPrompt
{
    /**
     * @param list<array<string, mixed>> $messages
     */
    public function __construct(
        public ?string $provider,
        public ?string $model,
        public string $locale,
        public string $basePrompt,
        public array $messages,
        public ?ChatRunRates $rates = null,
        public ?int $window = null,
        public bool $remembers = false,
        public ?ChatRunIncognito $incognito = null,
        public ?int $maxOutput = null,
    ) {
    }
}
