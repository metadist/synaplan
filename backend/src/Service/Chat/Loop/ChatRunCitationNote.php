<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * How the model of a chat turn reads and cites the web pages its tools
 * return, and the note in the system prompt that tells it so.
 *
 * Claude with native tool calls reads them as search results and cites
 * passages ({@see ChatRunSearchResults}). Every other model reads them
 * numbered and writes `[n]` ({@see ChatRunNumberedSources}).
 *
 * Both calls that need the note ask here: the turn's first call
 * ({@see ChatLoopTurn::prepare()}) and every call of its run
 * ({@see FacadeChatRunModel}). They have to send the same system prompt, or
 * the provider reads nothing of the run's first call from its prompt cache.
 */
final readonly class ChatRunCitationNote
{
    private const ANTHROPIC = 'anthropic';

    private function __construct(
        /** Claude with native tool calls: the pages go as search results; else they are numbered. */
        public bool $claude,
    ) {
    }

    /**
     * @param bool $toolsAsText the model has no native tool calls and gets the tools as text
     */
    public static function for(?string $provider, bool $toolsAsText): self
    {
        return new self(!$toolsAsText && self::ANTHROPIC === strtolower((string) $provider));
    }

    /**
     * The call with the note at the end of its system prompt.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array<string, mixed>>
     */
    public function onto(array $messages): array
    {
        if ('system' === ($messages[0]['role'] ?? null) && \is_string($messages[0]['content'] ?? null)) {
            $messages[0]['content'] = rtrim($messages[0]['content'])."\n\n".($this->claude ? ChatRunSearchResults::NOTE : ChatRunNumberedSources::NOTE);
        }

        return $messages;
    }
}
