<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Provider\PromptCacheKey;
use App\AI\Service\AiFacade;
use App\AI\Stream\StreamChunk;
use App\AI\Tool\TextToolProtocol;
use App\AI\ToolCalling\ToolCallParser;
use App\Service\ModelConfigService;
use Psr\Log\LoggerInterface;

/**
 * The model call of a chat run through {@see AiFacade}, on the provider and
 * model the turn chose, so usage is recorded and billed per call. A model
 * without native tool calls gets the tools as text.
 *
 * With a listener the call streams, and the listener gets only the
 * answer's visible text.
 */
final readonly class FacadeChatRunModel implements ChatRunModel
{
    private const MICRO = 1_000_000;

    public function __construct(
        private AiFacade $ai,
        private ModelConfigService $models,
        private ChatLoopModels $loopModels,
        private ToolCallParser $parser,
        private LoggerInterface $logger,
    ) {
    }

    public function call(ChatRunState $state, array $messages, array $tools, ?string $toolChoice, ?callable $onText = null, ?int $maxTokens = null): ChatRunReply
    {
        $provider = $state->provider ?? $this->models->getDefaultProvider($state->userId, 'chat');
        $options = ['provider' => $provider, 'usage_turn_id' => 'chat-run-'.$state->runId];
        // The chat's key: each step resends the transcript and appends to it.
        if ($state->chatId > 0) {
            $options[PromptCacheKey::OPTION] = PromptCacheKey::forChat($state->chatId);
        }
        if (null !== $maxTokens) {
            $options['max_tokens'] = $maxTokens;
        }
        if (null !== $state->model) {
            $options['model'] = $state->model;
        }
        // Without native tool calls the tools go as text, which the streamed call reads.
        $asText = !$this->loopModels->sendsTools($provider, $state->model);
        $stream = null !== $onText || $asText;
        $onText ??= static function (string $text): void {
        };
        if ($asText) {
            $options[TextToolProtocol::OPTION] = true;
        }
        if ([] !== $tools) {
            $options['tools'] = $tools;
            $options['tool_choice'] = $toolChoice ?? 'auto';
        }
        $thinking = new ChatRunThinking();
        try {
            $response = $stream
                ? $this->ai->chatStream($messages, static function (mixed $chunk) use ($onText, $thinking): void {
                    if (\is_string($chunk) || \is_array($chunk) || $chunk instanceof StreamChunk) {
                        $thinking->saw(StreamChunk::fromProviderChunk($chunk));
                        $onText(StreamChunk::visibleText($chunk));
                    }
                }, $state->userId, $options)
                : $this->ai->chat($messages, $state->userId, $options);
        } catch (\Throwable $e) {
            $this->logger->warning('The model call of a chat run failed', ['run_id' => $state->runId, 'provider' => $provider, 'model' => $state->model, 'exception' => $e]);

            throw new ChatRunModelFailed('The model call of a chat run failed.', 0, $e);
        }

        return new ChatRunReply(
            \is_string($response['content'] ?? null) ? $response['content'] : '',
            $this->calls($response['tool_calls'] ?? null),
            self::micro($response['facade_charged_cost'] ?? null),
            $thinking->text(),
            $thinking->ms(),
        );
    }

    /**
     * @return list<array{id: string, name: string, args: array<string, mixed>, signature?: string}>
     */
    private function calls(mixed $wire): array
    {
        return ChatRunCalls::read($this->parser, $wire);
    }

    /** A charged dollar amount in micro units. */
    public static function micro(mixed $charged): int
    {
        return is_numeric($charged) ? max(0, (int) round((float) $charged * self::MICRO)) : 0;
    }
}
