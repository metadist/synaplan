<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\AI\Service\AiFacade;
use App\Service\Http\ConnectionHeartbeat;
use App\Service\Usage\AiPipelineMeter;

/**
 * Sends a chat completion to the model, through Synaplan's own tool loop when
 * the caller asked for Synaplan tools, and notes the tool calls the client is
 * given, so that it can return their results ({@see IssuedToolCalls}).
 */
final readonly class OpenAiChatRunner
{
    /** How long one provider request may stay open. A long answer of a slow model takes about half of it. */
    private const MAX_REQUEST_SECONDS = 3600;

    public function __construct(
        private AiFacade $facade,
        private OpenAiGatewayToolLoop $toolLoop,
        private ConnectionHeartbeat $connections,
        private IssuedToolCalls $issuedToolCalls,
        private ?AiPipelineMeter $meter = null,
    ) {
    }

    /**
     * @return array<string, mixed> the answer and what the provider reported about it
     */
    public function complete(OpenAiChatTurn $turn): array
    {
        $this->noteStep($turn);

        $result = !empty($turn->options['server_tool_loop'])
            ? $this->toolLoop->complete($turn->user, $turn->messages, $turn->options)
            : $this->facade->chat($turn->messages, $turn->user->getId(), $turn->options);
        $this->issuedToolCalls->issued((int) $turn->user->getId(), $turn->caller->conversation, self::toolCallIds($result['tool_calls'] ?? null));

        return $result;
    }

    /**
     * The client acts on a tool call once the stream ends, which is for the
     * caller to do afterwards ({@see OpenAiChatStream::finish()}).
     *
     * @return array<string, mixed> what the provider reported about the answer
     */
    public function stream(OpenAiChatTurn $turn, OpenAiChatStream $stream): array
    {
        $this->noteStep($turn);

        $result = $this->connections->during(
            $stream->keepAlive(...),
            OpenAiChatStream::KEEP_ALIVE_SECONDS,
            self::MAX_REQUEST_SECONDS,
            fn (): array => !empty($turn->options['server_tool_loop'])
                ? $this->toolLoop->stream($turn->user, $turn->messages, $stream->chunk(...), $turn->options)
                : $this->facade->chatStream($turn->messages, $stream->chunk(...), $turn->user->getId(), $turn->options),
        );
        $this->issuedToolCalls->issued((int) $turn->user->getId(), $turn->caller->conversation, $stream->toolCallIds());

        return $result;
    }

    /** @return list<string> */
    private static function toolCallIds(mixed $calls): array
    {
        $ids = array_map(static fn (mixed $call): mixed => \is_array($call) ? $call['id'] ?? null : null, \is_array($calls) ? $calls : []);

        return array_values(array_filter($ids, static fn (mixed $id): bool => \is_string($id) && '' !== $id));
    }

    /** A step was admitted without the message limit, so the meter must not check it again. */
    private function noteStep(OpenAiChatTurn $turn): void
    {
        if ($turn->isStep) {
            $this->meter?->markAdmitted((int) $turn->user->getId(), 'MESSAGES');
        }
    }
}
