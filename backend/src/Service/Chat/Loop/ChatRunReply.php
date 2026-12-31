<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * One model answer inside a chat run: its text, the tool calls it asked
 * for, what the call cost in micro units and how many tokens it used (all of
 * them, and its prompt alone), and what the model thought first when the
 * provider passes that on.
 *
 * `inProject` says of a first answer, made before the run existed, that the
 * model read a project for it: its calls can hold what stands there
 * ({@see ChatRunState::$filesFirst}).
 */
final readonly class ChatRunReply
{
    /**
     * @param list<array{id: string, name: string, args: array<string, mixed>, signature?: string}> $toolCalls
     */
    public function __construct(
        public string $content,
        public array $toolCalls = [],
        public int $costMicro = 0,
        public string $thought = '',
        public int $thoughtMs = 0,
        public int $tokens = 0,
        public int $promptTokens = 0,
        public bool $inProject = false,
    ) {
    }
}
