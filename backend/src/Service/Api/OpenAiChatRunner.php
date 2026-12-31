<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\OpenAI\OpenAiGatewayToolLoop;
use App\AI\Service\AiFacade;
use App\Service\Http\ConnectionHeartbeat;
use App\Service\Usage\AiPipelineMeter;

/**
 * Sends a chat completion to the model, through Synaplan's own tool loop when
 * the caller asked for Synaplan tools.
 */
final readonly class OpenAiChatRunner
{
    /** How long one provider request may stay open. A long answer of a slow model takes about half of it. */
    private const MAX_REQUEST_SECONDS = 3600;

    public function __construct(
        private AiFacade $facade,
        private OpenAiGatewayToolLoop $toolLoop,
        private ConnectionHeartbeat $connections,
        private ?AiPipelineMeter $meter = null,
    ) {
    }

    /**
     * @return array<string, mixed> the answer and what the provider reported about it
     */
    public function complete(OpenAiChatTurn $turn): array
    {
        $this->noteStep($turn);

        return !empty($turn->options['server_tool_loop'])
            ? $this->toolLoop->complete($turn->user, $turn->messages, $turn->options)
            : $this->facade->chat($turn->messages, $turn->user->getId(), $turn->options);
    }

    /**
     * @return array<string, mixed> what the provider reported about the answer
     */
    public function stream(OpenAiChatTurn $turn, OpenAiChatStream $stream): array
    {
        $this->noteStep($turn);

        return $this->connections->during(
            $stream->keepAlive(...),
            OpenAiChatStream::KEEP_ALIVE_SECONDS,
            self::MAX_REQUEST_SECONDS,
            fn (): array => !empty($turn->options['server_tool_loop'])
                ? $this->toolLoop->stream($turn->user, $turn->messages, $stream->chunk(...), $turn->options)
                : $this->facade->chatStream($turn->messages, $stream->chunk(...), $turn->user->getId(), $turn->options),
        );
    }

    /** A step was admitted without the message limit, so the meter must not check it again. */
    private function noteStep(OpenAiChatTurn $turn): void
    {
        if ($turn->isStep) {
            $this->meter?->markAdmitted((int) $turn->user->getId(), 'MESSAGES');
        }
    }
}
