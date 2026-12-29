<?php

declare(strict_types=1);

namespace App\Service\Message\Chat;

use App\AI\Exception\ChatFailureClassifier;
use App\AI\Exception\ProviderException;
use App\AI\Service\AiFacade;
use App\AI\Stream\StreamChunk;
use App\AI\Stream\VisibleAnswer;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\Entity\Message;
use App\Service\Chat\Loop\ChatRunThinking;
use App\Service\Chat\ProviderTranscriptCapture;
use App\Service\Document\ChatDocumentOutput;
use App\Service\Infrastructure\DatabaseConnectionRelease;
use App\Service\Message\ProgressCallback;
use App\Service\Usage\FacadeMeteredChat;
use Psr\Log\LoggerInterface;

/**
 * Calls the model for a chat turn and checks that a usable answer came back.
 *
 * A turn that edits an existing document runs the document tool loop
 * instead of a plain completion. Everything else is one chat call: read in
 * full for buffered channels (through a stream when the channel needs a
 * live signal while the model works), or forwarded token by token to the
 * web chat.
 */
final readonly class ChatReplyGenerator
{
    /**
     * Models copy the old "[YmdHis]: " history prefix into their answer.
     * One leading stamp is removed so it never reaches the person.
     */
    private const ECHOED_HISTORY_STAMP = '/^\[\d{14}\]:\s*/';

    /**
     * Turn option: a callable that receives the visible answer text piece by
     * piece while a buffered turn is still being written. Live voice speaks
     * the first sentence before the last one exists.
     */
    public const ANSWER_LISTENER = 'answer_listener';

    public function __construct(
        private AiFacade $aiFacade,
        private ChatDocumentOutput $documents,
        private LoggerInterface $logger,
        private ProviderTranscriptCapture $transcripts,
        private DatabaseConnectionRelease $connections,
        private StructuredOutputCapability $structuredOutput = new StructuredOutputCapability(),
    ) {
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $aiOptions
     * @param array<string, mixed>       $options   the turn options (`heartbeat`, `answer_listener`, `incognito`)
     */
    public function complete(ChatTurn $turn, ChatModelChoice $model, array $messages, array $aiOptions, array $options, ?callable $progressCallback): ChatReply
    {
        $userId = Message::personOf($turn->message);
        $this->transcripts->reset();
        $capture = !empty($options['capture_transcript'])
            && empty($turn->classification['is_widget_mode'])
            && empty($turn->options['is_widget_mode'])
            && empty($turn->options['is_guest_mode']);
        if ($capture) {
            $this->transcripts->enable();
        }
        $heartbeat = is_callable($options['heartbeat'] ?? null) ? $options['heartbeat'] : null;
        $documentEdit = $this->documents->tryToolsEdit($turn->topic(), $model->modelId, $messages, $turn->message, $this->withDocumentBody($aiOptions, $turn), $progressCallback, !empty($options['incognito']), $heartbeat);
        if (null !== $documentEdit) {
            $this->transcripts->seal();

            return new ChatReply(
                content: $documentEdit->content,
                metadata: self::chosenModelMetadata($model, $documentEdit->usage, $documentEdit->facadeMetered, $documentEdit->facadeChargedCost, $documentEdit->facadePriceKnown),
                documentEdit: $documentEdit,
            );
        }

        $messages = ChatDocumentOutput::withoutToolsHint($messages);
        if ($capture) {
            $this->transcripts->record($messages);
        }

        $listener = self::answerListener($turn, $aiOptions, $options);
        if (null !== $heartbeat || null !== $listener) {
            $reply = $this->collectFromStream($messages, $userId, $aiOptions, $heartbeat, $listener, $model);
            $this->transcripts->seal();

            return $reply;
        }

        $response = $this->aiFacade->chat($messages, $userId, $aiOptions);
        $this->transcripts->seal();

        return new ChatReply(
            content: $response['content'] ?? null,
            metadata: FacadeMeteredChat::stamp([
                'provider' => $response['provider'] ?? 'unknown',
                'model' => $response['model'] ?? 'unknown',
                'usage' => $response['usage'] ?? [],
                'response_id' => $response['response_id'] ?? null,
            ], $response),
            toolCalls: $response['tool_calls'] ?? [],
            finishReason: is_string($response['finish_reason'] ?? null) ? $response['finish_reason'] : null,
        );
    }

    /**
     * Applies a document edit, refuses an answer the model cut off, and
     * removes an echoed history stamp.
     *
     * @return array{0: mixed, 1: array<string, mixed>} the answer and its metadata
     */
    public function settle(ChatReply $reply, ChatTurn $turn): array
    {
        $content = $reply->content;
        $metadata = $reply->metadata;
        if (null !== $reply->documentEdit) {
            $content = $this->documents->applyEditResult($reply->documentEdit, $turn->message, $metadata);
        }

        if (!is_string($content)) {
            return [$content, $metadata];
        }

        $this->rejectCutOffAnswer($content, $reply->finishReason, (string) ($metadata['provider'] ?? 'unknown'), (string) ($metadata['model'] ?? 'unknown'));

        $unstamped = preg_replace(self::ECHOED_HISTORY_STAMP, '', $content, 1);

        return [is_string($unstamped) ? $unstamped : $content, $metadata];
    }

    /**
     * Streams the answer to the web chat. The turn's PerfTimer records the
     * first visible token and the provider's total time.
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $aiOptions
     */
    public function stream(ChatTurn $turn, ChatModelChoice $model, array $messages, array $aiOptions, callable $streamCallback, bool $incognito, ?callable $progressCallback): ChatReply
    {
        $message = $turn->message;
        $this->logger->info('ChatHandler: Calling AiFacade chatStream', [
            'provider' => $model->provider,
            'model' => $model->modelName,
            'user_id' => Message::personOf($message),
            'reasoning' => $aiOptions['reasoning'] ?? false,
        ]);

        // Announced here, not when the turn starts: the knowledge base,
        // memories and prompt assembly report their own steps, and claiming
        // "generating" before them would make the timeline go backwards.
        // It names the model actually called, so the timeline can say
        // "Sending your request to X".
        ProgressCallback::notify($progressCallback, 'generating', 'Generating response...', [
            'provider' => $model->provider,
            'model_name' => $model->modelName,
            'model_id' => $model->modelId,
            'stage' => 'request_sent',
        ]);

        // The first characters wait until they are known to be an answer and
        // not the model's request for a web search (FreshInfoRequest).
        $guard = !empty($turn->options[FreshInfoRequest::OPTION]) ? new FreshInfoGuard($streamCallback) : null;
        $answer = new StreamedAnswer($guard ?? $streamCallback, $turn->perfTimer);
        $turn->perfTimer->start('provider_total');
        $this->transcripts->reset();
        $capture = empty($turn->classification['is_widget_mode'])
            && empty($turn->options['is_widget_mode'])
            && empty($turn->options['is_guest_mode']);
        if ($capture) {
            $this->transcripts->enable();
        }
        $documentEdit = $this->documents->tryToolsEdit($turn->topic(), $model->modelId, $messages, $message, $this->withDocumentBody($aiOptions, $turn), $progressCallback, $incognito);
        $stoppedAs = null;
        $thinking = null;
        if (null !== $documentEdit) {
            $metadata = self::chosenModelMetadata($model, $documentEdit->usage, $documentEdit->facadeMetered, $documentEdit->facadeChargedCost, $documentEdit->facadePriceKnown);
            $this->documents->applyEditResult($documentEdit, $message, $metadata);
            $answer($documentEdit->content);
        } else {
            $messages = ChatDocumentOutput::withoutToolsHint($messages);
            if ($capture) {
                $this->transcripts->record($messages);
            }
            // The worker now waits on the provider for the whole answer; the
            // reply is stored afterwards on a fresh connection.
            $this->connections->release('chat stream');
            $thinking = new ChatRunThinking();
            $watched = static function (string|array $chunk, array $metadata = []) use ($thinking, $answer): void {
                $thinking->saw(StreamChunk::fromProviderChunk($chunk));
                $answer($chunk, $metadata);
            };
            try {
                $metadata = $this->aiFacade->chatStream($messages, $this->blankRunStop($aiOptions, $model, $this->connections->releaseOnFirstCall($watched, 'chat stream')), Message::personOf($message), $aiOptions);
            } catch (ProviderException $e) {
                $stoppedAs = $this->stoppedOnBlankRun($e, $answer->text, $model);
                $metadata = ['provider' => $model->provider, 'model' => $model->modelName];
            }
        }
        $this->transcripts->seal();
        $turn->perfTimer->stop('provider_total');
        $guard?->finish();

        return new ChatReply(
            content: $answer->text,
            metadata: $metadata,
            toolCalls: $metadata['tool_calls'] ?? [],
            finishReason: $stoppedAs ?? self::finishReason($metadata, $answer->finishReason),
            documentEdit: $documentEdit,
            sawVisibleText: $answer->sawVisibleToken,
            webSearchQuery: $guard?->requestedQuery(),
            thought: $thinking?->text() ?? '',
            thoughtMs: $thinking?->ms() ?? 0,
        );
    }

    /**
     * A streamed answer is stored only when it is readable: not cut off by
     * the output limit, and not empty.
     */
    public function assertStreamedAnswer(ChatReply $reply, ChatTurn $turn, ChatModelChoice $model): void
    {
        $provider = $reply->provider($model);
        $modelName = $reply->model($model);
        $this->rejectCutOffAnswer((string) $reply->content, $reply->finishReason, $provider, $modelName);

        if (!$reply->sawVisibleText) {
            $this->logger->warning('ChatHandler: Provider returned no visible streaming content', [
                'provider' => $provider,
                'model' => $modelName,
                'finish_reason' => $reply->finishReason,
                'user_id' => Message::personOf($turn->message),
            ]);

            throw new ProviderException('The AI model returned an empty response. Please try again or select a different model.', $provider, ['model' => $modelName]);
        }

        $this->logger->info('ChatHandler: AiFacade chatStream returned', [
            'response_length' => strlen((string) $reply->content),
        ]);
    }

    /**
     * The listener hears prose only. A reply that is a document as JSON, or
     * that may be the model's request for a web search, is read in full
     * before anything is done with it.
     *
     * @param array<string, mixed> $aiOptions
     * @param array<string, mixed> $options
     */
    private static function answerListener(ChatTurn $turn, array $aiOptions, array $options): ?callable
    {
        $listener = $options[self::ANSWER_LISTENER] ?? null;
        if (!is_callable($listener) || !empty($options[FreshInfoRequest::OPTION])) {
            return null;
        }

        return 'officemaker' === $turn->topic() || isset($aiOptions['structured_output']) ? null : $listener;
    }

    /**
     * A buffered channel still needs a signal while the model works: Telegram
     * a heartbeat, live voice the text itself. The answer is streamed, every
     * chunk beats the heartbeat, the listener gets the visible text, and the
     * same text chat() would return is collected.
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $aiOptions
     */
    private function collectFromStream(array $messages, int $userId, array $aiOptions, ?callable $heartbeat, ?callable $listener, ChatModelChoice $model): ChatReply
    {
        $collected = '';
        $streamFinishReason = null;
        $collect = function (string|array $chunk) use (&$collected, &$streamFinishReason, $heartbeat, $listener): void {
            if (is_array($chunk) && 'finish' === ($chunk['type'] ?? null) && is_string($chunk['finish_reason'] ?? null)) {
                $streamFinishReason = $chunk['finish_reason'];
            }
            $visible = StreamChunk::visibleText($chunk);
            $collected .= $visible;
            if (null !== $heartbeat) {
                $heartbeat();
            }
            if (null !== $listener && '' !== $visible) {
                $listener($visible);
            }
        };
        try {
            $streamMeta = $this->aiFacade->chatStream($messages, $this->blankRunStop($aiOptions, $model, $collect), $userId, $aiOptions);
        } catch (ProviderException $e) {
            $streamFinishReason = $this->stoppedOnBlankRun($e, $collected, $model);
            $streamMeta = [];
            $collected = rtrim($collected);
        }

        return new ChatReply(
            content: $collected,
            metadata: FacadeMeteredChat::stamp([
                'provider' => $streamMeta['provider'] ?? ($model->provider ?? 'unknown'),
                'model' => $streamMeta['model'] ?? ($model->modelName ?? 'unknown'),
                'usage' => $streamMeta['usage'] ?? [],
                'response_id' => $streamMeta['response_id'] ?? null,
            ], $streamMeta),
            toolCalls: $streamMeta['tool_calls'] ?? [],
            finishReason: self::finishReason($streamMeta, $streamFinishReason),
        );
    }

    /**
     * The stream with {@see BlankRunStop} around it, where the provider is
     * sent the schema while streaming. A provider that drops it then never
     * runs on as blank space.
     *
     * @param array<string, mixed> $aiOptions
     */
    private function blankRunStop(array $aiOptions, ChatModelChoice $model, callable $callback): callable
    {
        $provider = (string) ($aiOptions['provider'] ?? $model->provider);
        $model = is_string($aiOptions['model'] ?? null) ? $aiOptions['model'] : $model->modelName;
        if (!isset($aiOptions['structured_output']) || !$this->structuredOutput->supports($provider, $model, true)) {
            return $callback;
        }

        return (new BlankRunStop($provider))->guard($callback);
    }

    /**
     * @return string the finish reason of the answer, when the stop ended the stream
     *
     * @throws ProviderException when the stream failed for another reason
     */
    private function stoppedOnBlankRun(ProviderException $error, string $answer, ChatModelChoice $model): string
    {
        if (!BlankRunStop::stopped($error)) {
            throw $error;
        }
        $finish = BlankRunStop::finishReason($answer);
        $this->logger->warning('ChatHandler: stopped an answer that went on as blank space', [
            'provider' => $model->provider,
            'model' => $model->modelName,
            'chars' => strlen(rtrim($answer)),
            'complete' => 'stop' === $finish,
        ]);

        return $finish;
    }

    /**
     * A thinking model that ran out of room must not be stored as a finished
     * reply. The step would show Done and the chat would say the answer was
     * never saved (#2264). A refused answer is never stored either, however
     * much of it streamed: the person is told the request was declined.
     */
    private function rejectCutOffAnswer(string $content, ?string $finishReason, string $provider, string $model): void
    {
        if (null !== $finishReason && VisibleAnswer::wasRefused($finishReason)) {
            $this->logger->warning('ChatHandler: provider refused the answer', [
                'provider' => $provider,
                'model' => $model,
                'finish_reason' => $finishReason,
            ]);

            throw ProviderException::contentBlocked($provider, $finishReason);
        }

        if (!VisibleAnswer::isUnusable($content, $finishReason)) {
            return;
        }

        if (VisibleAnswer::failedBecauseOutputWasCut($content, $finishReason)) {
            $this->logger->warning('ChatHandler: model output was cut off before a readable answer', [
                'provider' => $provider,
                'model' => $model,
                'finish_reason' => $finishReason,
            ]);

            throw new ProviderException('The model ran out of room before it finished the answer.', $provider, ['error_code' => ChatFailureClassifier::OUTPUT_LIMIT_CODE, 'model' => $model]);
        }

        $this->logger->warning('ChatHandler: Provider returned no visible streaming content', [
            'provider' => $provider,
            'model' => $model,
            'finish_reason' => $finishReason,
        ]);

        throw new ProviderException('The AI model returned an empty response. Please try again or select a different model.', $provider, ['model' => $model]);
    }

    /**
     * The document step stored the plan before format rules and assistant
     * instructions were appended. Recovery reads that string; the provider
     * options stay free of it.
     *
     * @param array<string, mixed> $aiOptions
     *
     * @return array<string, mixed>
     */
    private function withDocumentBody(array $aiOptions, ChatTurn $turn): array
    {
        $body = $turn->options['document_body'] ?? null;
        if (is_string($body) && '' !== trim($body)) {
            $aiOptions['document_body'] = $body;
        }

        return $aiOptions;
    }

    /**
     * The provider's reported finish reason wins over the one the stream
     * carried in its last chunk.
     *
     * @param array<string, mixed> $metadata
     */
    private static function finishReason(array $metadata, ?string $streamed): ?string
    {
        return is_string($metadata['finish_reason'] ?? null) && '' !== $metadata['finish_reason']
            ? $metadata['finish_reason']
            : $streamed;
    }

    /**
     * Metadata for an answer that did not come from a provider response: the
     * document tool loop reports usage only.
     *
     * @param array<string, mixed> $usage
     *
     * @return array<string, mixed>
     */
    private static function chosenModelMetadata(ChatModelChoice $model, array $usage, bool $facadeMetered = false, ?string $facadeChargedCost = null, bool $facadePriceKnown = true): array
    {
        $metadata = [
            'provider' => $model->provider ?? 'unknown',
            'model' => $model->modelName ?? 'unknown',
            'usage' => $usage,
            'response_id' => null,
        ];
        if ($facadeMetered) {
            $metadata['facade_metered'] = true;
            $metadata['facade_charged_cost'] = $facadeChargedCost;
            $metadata['facade_price_known'] = $facadePriceKnown;
        }

        return $metadata;
    }
}
