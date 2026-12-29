<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Provider\PromptCacheKey;
use App\AI\Service\AiFacade;
use App\AI\Stream\StreamChunk;
use App\AI\Tool\TextToolProtocol;
use App\AI\ToolCalling\ToolCallParser;
use App\Service\Exception\StreamCancelledException;
use App\Service\Http\ConnectionHeartbeat;
use App\Service\ModelConfigService;
use Psr\Log\LoggerInterface;

/**
 * The model call of a chat run through {@see AiFacade}, on the provider and
 * model the turn chose, so usage is recorded and billed per call. A model
 * without native tool calls gets the tools as text.
 *
 * With a listener or a thinking level the call streams, and the listener
 * gets only the answer's visible text. Such a call ends when its person stops
 * the run, whether the model writes or thinks in silence, and what it cost
 * until then is billed. A call without a stream is short and runs to its end:
 * nobody knows what a part of it costs.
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
        private ConnectionHeartbeat $connections,
        private ChatRunStore $store,
    ) {
    }

    public function call(ChatRunState $state, array $messages, array $tools, ?string $toolChoice, ?callable $onText = null, ?int $maxTokens = null): ChatRunReply
    {
        $provider = $state->provider ?? $this->models->getDefaultProvider($state->userId, 'chat');
        $options = [...ChatRunThinkingLevel::onCall($state, $maxTokens), 'provider' => $provider, 'usage_turn_id' => 'chat-run-'.$state->runId];
        // The chat's key: each step resends the transcript and appends to it.
        if ($state->chatId > 0) {
            $options[PromptCacheKey::OPTION] = PromptCacheKey::forChat($state->chatId);
        }
        // A call that names no limit of its own writes up to the run's: the
        // model's ceiling, as in a turn without the loop. The provider's small
        // default would cut a long answer, and thinking alone can use it up.
        $limit = self::limit($state, $maxTokens);
        if (null !== $limit) {
            $options['max_tokens'] = $limit;
        }
        if (null !== $state->model) {
            $options['model'] = $state->model;
        }
        // Without native tool calls the tools go as text, which the streamed call reads.
        $asText = !$this->loopModels->sendsTools($provider, $state->model);
        // At the run's level a call nobody listens to may think for minutes. Unstreamed, that silence ends it at the client's idle limit.
        $stream = null !== $onText || $asText || isset($options['reasoning']);
        $onText ??= static function (string $text): void {
        };
        if ($asText) {
            $options[TextToolProtocol::OPTION] = true;
        }
        // Claude reads the pages as search results and cites them in a text answer; the transcript keeps the text.
        // Every other model reads them numbered and writes [n], which becomes the link.
        $pages = [];
        $flush = null;
        $citation = ChatRunCitationNote::for($provider, $asText);
        $offersWeb = ChatRunSearchResults::offersWeb($tools);
        if ($citation->claude && $offersWeb) {
            $messages = ChatRunSearchResults::forClaude($messages);
        } elseif ($offersWeb) {
            $numbered = ChatRunNumberedSources::number($messages);
            $messages = $numbered->messages;
            $pages = $numbered->pages;
            if ([] !== $pages) {
                $cited = new ChatRunCitedNumbers($pages);
                $shown = $onText;
                $onText = static function (string $text) use ($cited, $shown): void {
                    $shown($cited->text($text));
                };
                $flush = static function () use ($cited, $shown): void {
                    $shown($cited->end());
                };
            }
        }
        // The note stands there from the turn's first call on.
        if ($offersWeb) {
            $messages = $citation->onto($messages);
        }
        if ([] !== $tools) {
            $options['tools'] = $tools;
            $options['tool_choice'] = $toolChoice ?? 'auto';
        }
        $thinking = new ChatRunThinking();
        try {
            $response = $stream
                ? $this->stream($state, $messages, $options, $onText, $thinking)
                : $this->ai->chat($messages, $state->userId, $options);
        } catch (StreamCancelledException $stop) {
            // The person keeps what was written, also a source number that was still held back.
            if (null !== $flush) {
                $flush();
            }

            $billed = $stop->carriedBill();

            throw new ChatRunStopped(self::micro($billed?->chargedCost), $billed->totalTokens ?? 0, $stop);
        } catch (\Throwable $e) {
            $this->logger->warning('The model call of a chat run failed', ['run_id' => $state->runId, 'provider' => $provider, 'model' => $state->model, 'exception' => $e]);

            throw new ChatRunModelFailed('The model call of a chat run failed.', 0, $e);
        }
        if ($stream && null !== $flush) {
            $flush();
        }
        $content = \is_string($response['content'] ?? null) ? $response['content'] : '';
        $calls = $this->calls($response['tool_calls'] ?? null);

        return new ChatRunReply(
            [] === $pages ? $content : ChatRunCitedNumbers::resolve($content, $pages),
            $calls,
            self::micro($response['facade_charged_cost'] ?? null),
            $thinking->text(),
            $thinking->ms(),
            self::tokens($response['usage'] ?? null),
        );
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     * @param callable(string): void     $onText
     *
     * @return array<string, mixed>
     *
     * @throws StreamCancelledException when the person stopped the run
     */
    private function stream(ChatRunState $state, array $messages, array $options, callable $onText, ChatRunThinking $thinking): array
    {
        return $this->connections->stoppable(
            fn (): bool => $this->store->runs()->cancelRequested($state->runId),
            fn (): array => $this->ai->chatStream($messages, function (mixed $chunk) use ($onText, $thinking): void {
                if (\is_string($chunk) || \is_array($chunk) || $chunk instanceof StreamChunk) {
                    $thinking->saw(StreamChunk::fromProviderChunk($chunk));
                    $onText(StreamChunk::visibleText($chunk));
                }
                // Not every provider reports on its open request.
                $this->connections->endIfStopped();
            }, $state->userId, $options),
        );
    }

    /** What a call may write: the limit it names, never above the run's own; else the run's. */
    public static function limit(ChatRunState $state, ?int $named): ?int
    {
        if (null === $named) {
            return $state->maxOutput;
        }

        return null === $state->maxOutput ? $named : min($named, $state->maxOutput);
    }

    /** The tokens a call's usage names: its total, else prompt and completion together. */
    public static function tokens(mixed $usage): int
    {
        if (!\is_array($usage)) {
            return 0;
        }
        $total = $usage['total_tokens'] ?? null;
        if (is_numeric($total)) {
            return max(0, (int) $total);
        }

        return max(0, (int) ($usage['prompt_tokens'] ?? 0)) + max(0, (int) ($usage['completion_tokens'] ?? 0));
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
