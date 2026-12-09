<?php

declare(strict_types=1);

namespace App\Service\Message\Chat;

/**
 * The assembled prompt of a chat turn, in two parts.
 *
 * `prompt` is the system prompt: the same from turn to turn, so a provider
 * cache can hold it and the thread behind it. It is null when the model
 * rejects the system role; the text then travels as `userTurnFallback` in
 * front of the first user turn.
 *
 * `turnContext` is what the system looked up for this one message (clock,
 * knowledge, memories, web results, a quoted excerpt …) as a
 * {@see \App\Service\Prompt\TurnContextBlock}. It goes at the start of the
 * current user turn and is never stored. Parts the block took over are gone
 * from `options`, so the user turn does not repeat them.
 */
final readonly class ChatSystemPrompt
{
    /**
     * @param list<array{slug: string, title: string, url: string}> $docs    platform documentation the prompt cites
     * @param array<string, mixed>                                  $options the turn options without the parts the prompt took over
     */
    public function __construct(
        public ?string $prompt,
        public ?string $userTurnFallback,
        public array $docs,
        public array $options,
        public string $turnContext = '',
    ) {
    }
}
