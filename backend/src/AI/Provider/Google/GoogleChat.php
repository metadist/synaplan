<?php

declare(strict_types=1);

namespace App\AI\Provider\Google;

use App\AI\Exception\ProviderException;
use App\AI\Exception\ProviderFailureFactory;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Provider\ChatSamplingFields;
use App\AI\Provider\ChatStopReason;
use App\AI\Stream\GeminiStreamDecoder;
use App\AI\Stream\UsageAtStop;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use App\AI\Tool\ToolCallAccumulator;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Gemini chat for GoogleProvider: buffered and streamed generateContent
 * with tool calling, structured output and the reasoning budget, one retry
 * on a transient 503, and the stream's chunks mapped to the provider
 * callback (text, reasoning, tool-call deltas, finish).
 */
final class GoogleChat
{
    /**
     * Smallest non-zero thinking budget for a chosen "low" level.
     * Zero disables thinking on Flash, so low has to stay above it and
     * below the medium budget (1024).
     */
    private const LOW_THINKING_BUDGET = 512;

    private const DEFAULT_CHAT_TIMEOUT_SECONDS = 60;

    private const DEFAULT_STREAM_TIMEOUT_SECONDS = 120;

    public function __construct(
        private readonly GoogleApiClient $api,
        private readonly LoggerInterface $logger,
        private readonly StructuredOutputTranslator $structuredOutputTranslator,
    ) {
    }

    public function chat(array $messages, array $options = []): array
    {
        if (!isset($options['model'])) {
            throw new ProviderException('Model must be specified in options', 'google');
        }

        $key = $this->api->requireKey();

        try {
            $model = $options['model'];
            $contents = GoogleMessageFormat::contents($messages);

            $url = $this->api->modelUrl($model, 'generateContent');

            $payload = [
                'contents' => $contents,
                'generationConfig' => $this->generationConfig($options, $model, $this->usesThinkingLevel($model)),
            ];
            $payload = GoogleMessageFormat::withTools($payload, $options);

            $payload = $this->applyStructuredOutput($payload, $options, $model, false);

            $this->logger->info('Google: Generating chat completion', [
                'model' => $model,
                'message_count' => count($messages),
            ]);

            $timeout = $this->requestTimeout($model, self::DEFAULT_CHAT_TIMEOUT_SECONDS, $options);
            $response = $this->api->postJson(
                $url,
                $payload,
                $key,
                $timeout,
                $this->durationLimit($options, $timeout),
            );

            $data = $response->toArray();

            $this->api->checkFinishReason($data);

            $usage = GoogleUsage::fromMetadata(\is_array($data['usageMetadata'] ?? null) ? $data['usageMetadata'] : [], (string) $model);

            $textContent = '';
            $toolCalls = [];
            $candidate = \is_array($data['candidates'][0] ?? null) ? $data['candidates'][0] : [];
            $candidateSig = GoogleThoughtSignature::fromPart($candidate);
            $pendingSig = null;
            foreach ($candidate['content']['parts'] ?? [] as $part) {
                if (!\is_array($part)) {
                    continue;
                }
                $fc = \is_array($part['functionCall'] ?? null) ? $part['functionCall'] : [];
                $ownSig = GoogleThoughtSignature::fromPart($part, $fc);
                if ([] !== $fc) {
                    $sig = $ownSig ?? $pendingSig ?? $candidateSig;
                    $pendingSig = null;
                    $candidateSig = null;
                    $toolCalls[] = GoogleMessageFormat::toolCall($fc, $sig);
                    continue;
                }
                if (null !== $ownSig) {
                    $pendingSig = $ownSig;
                }
                if (isset($part['text']) && \is_string($part['text']) && empty($part['thought'])) {
                    $textContent .= $part['text'];
                }
            }

            $result = [
                'content' => $textContent,
                'usage' => $usage,
            ];
            $result = ChatStopReason::apply($result, $toolCalls, $data['candidates'][0]['finishReason'] ?? null);

            return $result;
        } catch (ProviderException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw (new ProviderFailureFactory())->fromThrowable($e, 'google', 'chat');
        }
    }

    public function chatStream(array $messages, callable $callback, array $options = []): array
    {
        if (!isset($options['model'])) {
            throw new ProviderException('Model must be specified in options', 'google');
        }

        $key = $this->api->requireKey();

        try {
            $model = $options['model'];
            $payload = $this->streamPayload($messages, $options, $model);

            $this->logger->info('Google: Streaming chat completion', [
                'model' => $model,
                'message_count' => count($messages),
            ]);

            // Single auto-retry for transient UNAVAILABLE / 503 — Gemini's
            // edge sometimes blips even when capacity is healthy, and
            // Pro-tier models in particular are prone to short overload
            // windows. We do exactly ONE retry after 1s; further failures
            // surface to the user so they can switch models or wait.
            // Only the request/header phase is retried — once chunks start
            // flowing, we never restart mid-stream.
            $timeout = $this->requestTimeout($model, self::DEFAULT_STREAM_TIMEOUT_SECONDS, $options);
            $response = $this->requestWithSingleRetryOn503(
                $this->api->modelUrl($model, 'streamGenerateContent?alt=sse'),
                $payload,
                $key,
                $model,
                $timeout,
                $this->durationLimit($options, $timeout),
            );

            // The routing hand-off reads the completed calls off this
            // method's return value, so the deltas are folded here as well
            // as forwarded.
            $toolCalls = new ToolCallAccumulator();
            $result = ['usage' => $this->readStream($response, $toolCalls->foldAndForward($callback), (string) $model)];

            return $toolCalls->isEmpty() ? $result : $result + ['tool_calls' => $toolCalls->complete()];
        } catch (ProviderException $e) {
            throw $e;
        } catch (HttpExceptionInterface $e) {
            throw $this->streamFailure($e, (string) $options['model']);
        } catch (\Exception $e) {
            throw (new ProviderFailureFactory())->fromThrowable($e, 'google', 'chat_stream', 'Google streaming error');
        }
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, mixed>             $options
     *
     * @return array<string, mixed>
     */
    private function streamPayload(array $messages, array $options, string $model): array
    {
        $payload = [
            'contents' => GoogleMessageFormat::contents($messages),
            'generationConfig' => $this->generationConfig($options, $model, true),
        ];
        $payload = GoogleMessageFormat::withTools($payload, $options);

        return $this->applyStructuredOutput($payload, $options, $model, true);
    }

    /**
     * Read the SSE stream: text, reasoning and tool-call deltas go to the
     * callback as they arrive and the finish reason after the last chunk;
     * the usage of the final chunk is returned.
     *
     * @return array<string, int>
     */
    private function readStream(ResponseInterface $response, callable $callback, string $model): array
    {
        $usage = GoogleUsage::fromMetadata([]);

        return UsageAtStop::carriedOutOf(function () use ($response, $callback, $model, &$usage): array {
            $this->readChunks($response, $callback, $model, $usage);

            return $usage;
        }, static function () use (&$usage): array {
            return $usage;
        });
    }

    /** @param array<string, int> $usage the counts of the last chunk that named some */
    private function readChunks(ResponseInterface $response, callable $callback, string $model, array &$usage): void
    {
        $finishReason = null;
        $sawFunctionCall = false;
        $toolIndex = 0;
        $carrySig = null;
        $candidateSig = null;

        $decoder = new GeminiStreamDecoder();
        foreach ($this->api->stream($response) as $chunk) {
            if ($chunk->isLast()) {
                break;
            }

            foreach ($decoder->feed($chunk->getContent()) as $piece) {
                $data = $piece->data;
                if (!is_array($data)) {
                    continue;
                }
                $this->api->checkFinishReason($data);

                if (isset($data['usageMetadata']) && \is_array($data['usageMetadata'])) {
                    $usage = GoogleUsage::fromMetadata($data['usageMetadata'], $model);
                }

                $candidate = \is_array($data['candidates'][0] ?? null) ? $data['candidates'][0] : [];
                $eventCandidateSig = GoogleThoughtSignature::fromPart($candidate);
                if (null !== $eventCandidateSig) {
                    $candidateSig = $eventCandidateSig;
                }

                $parts = $candidate['content']['parts'] ?? [];
                foreach ($parts as $part) {
                    if (!\is_array($part)) {
                        continue;
                    }
                    $fc = \is_array($part['functionCall'] ?? null) ? $part['functionCall'] : [];
                    $ownSig = GoogleThoughtSignature::fromPart($part, $fc);
                    if ([] !== $fc) {
                        $sig = $ownSig ?? $carrySig ?? $candidateSig;
                        $carrySig = null;
                        $candidateSig = null;
                        $call = GoogleMessageFormat::toolCall($fc, $sig);
                        $delta = [
                            'type' => 'tool_call_delta',
                            'index' => $toolIndex,
                            'id' => $call['id'],
                            'name' => $call['function']['name'],
                            'arguments' => $call['function']['arguments'],
                        ];
                        if (null !== $sig) {
                            $delta['thought_signature'] = $sig;
                        }
                        $callback($delta);
                        ++$toolIndex;
                        $sawFunctionCall = true;
                        continue;
                    }
                    if (null !== $ownSig) {
                        $carrySig = $ownSig;
                    }

                    if (!isset($part['text']) || !\is_string($part['text']) || '' === $part['text']) {
                        continue;
                    }

                    if (!empty($part['thought'])) {
                        $callback(['type' => 'reasoning', 'content' => $part['text']]);
                    } else {
                        $callback($part['text']);
                    }
                }

                // Finish reason after parts so FUNCTION_CALL / STOP+functionCall
                // in the same chunk map to tool_calls.
                $geminiFinishReason = $data['candidates'][0]['finishReason'] ?? null;
                if (null !== $geminiFinishReason) {
                    $finishReason = match ($geminiFinishReason) {
                        'MAX_TOKENS', 'CONTINUATION' => 'length',
                        'FUNCTION_CALL' => 'tool_calls',
                        'STOP', 'END_TURN' => $sawFunctionCall ? 'tool_calls' : 'stop',
                        default => $geminiFinishReason,
                    };
                }
            }
        }

        if (null !== $finishReason) {
            $callback(['type' => 'finish', 'finish_reason' => $finishReason]);
        }
    }

    private function streamFailure(HttpExceptionInterface $e, string $model): ProviderException
    {
        // Surface the actual Google response body so the user sees the
        // root cause ("API key invalid", "quota exhausted", "model
        // overloaded", etc.) instead of a bare "HTTP/2 503 returned"
        // message that wastes a debug round-trip.
        $body = '';
        $statusCode = 0;
        try {
            $statusCode = $e->getResponse()->getStatusCode();
            $body = $e->getResponse()->getContent(false);
        } catch (\Throwable) {
            // ignore — fall through with empty body
        }
        $body = trim($body);

        $this->logger->error('Google: streamGenerateContent failed', [
            'error' => $e->getMessage(),
            'status_code' => $statusCode,
            'body' => $body,
        ]);

        $factory = new ProviderFailureFactory();

        // Friendlier user-facing message for model-overload (503 /
        // UNAVAILABLE) since that's the most common transient failure
        // and the user can act on it (switch model / retry).
        if (503 === $statusCode || (false !== stripos($body, 'UNAVAILABLE') && false !== stripos($body, 'high demand'))) {
            return $factory->fromParsed(sprintf('Google AI model "%s" is currently overloaded. Please retry in a few seconds, or switch to another model.', $model), 'google', 'chat_stream', $statusCode, previous: $e);
        }

        $detail = '' !== $body ? ' — '.mb_substr($body, 0, 500) : '';

        return $factory->fromParsed('Google streaming error: '.$e->getMessage().$detail, 'google', 'chat_stream', $statusCode, previous: $e);
    }

    /**
     * Merge a {@see StructuredOutputSchema} (if present in `$options`) into
     * an already-built Gemini request payload.
     *
     * The translator returns `{'generationConfig': {responseMimeType,
     * responseJsonSchema}}`, which must be merged INTO the payload's existing
     * `generationConfig` (temperature, topP, thinkingConfig, …) rather than
     * replacing it — a flat array_merge() of the whole payload would drop
     * every generation parameter built above.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function applyStructuredOutput(array $payload, array $options, string $model, bool $stream): array
    {
        $schema = $options['structured_output'] ?? null;
        if (!$schema instanceof StructuredOutputSchema) {
            return $payload;
        }

        $translated = $this->structuredOutputTranslator->translate(GoogleApiClient::PROVIDER, $model, $stream, $schema);
        if (isset($translated['generationConfig']) && is_array($translated['generationConfig'])) {
            $payload['generationConfig'] = array_merge($payload['generationConfig'] ?? [], $translated['generationConfig']);
            unset($translated['generationConfig']);
        }

        return array_merge($payload, $translated);
    }

    /**
     * Issue a Google API request with one transparent retry on 503/UNAVAILABLE.
     *
     * The Symfony HttpClient response is lazy — we trigger the status check
     * via `getStatusCode()` so we can detect the failure before any chunks
     * are consumed. On 503 we wait 1 s then issue the request once more;
     * any further failure (or any non-503 error) propagates so the
     * higher-level catch can surface a friendly message.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $httpOptions
     *
     * @throws HttpExceptionInterface when Google refuses the request
     */
    private function requestWithSingleRetryOn503(string $url, array $payload, string $key, string $model, int $timeout, array $httpOptions = []): ResponseInterface
    {
        $maxAttempts = 2;
        $attempt = 0;

        while (true) {
            ++$attempt;
            $response = $this->api->postJson($url, $payload, $key, $timeout, $httpOptions);

            try {
                $status = $response->getStatusCode();
            } catch (\Throwable $e) {
                // Transport error before headers — return the response and
                // let the streaming loop surface the underlying exception.
                return $response;
            }

            if (503 !== $status || $attempt >= $maxAttempts) {
                // Whoever asks for the status is not told of an error again: the stream would just be empty.
                $response->getHeaders();

                return $response;
            }

            $this->logger->warning('Google: 503 from streamGenerateContent — retrying once', [
                'model' => $model,
                'attempt' => $attempt,
            ]);

            // Free the connection before sleeping so the retry can reuse it.
            try {
                $response->cancel();
            } catch (\Throwable) {
                // ignore — best-effort cleanup
            }

            usleep(1_000_000); // 1 s backoff
        }
    }

    /**
     * Whether the given Gemini model is in the "Pro" tier.
     *
     * Pro models (gemini-2.5-pro, gemini-3.x-pro, …) mandate a non-zero
     * thinking budget — sending `thinkingBudget: 0` returns HTTP 4xx (sometimes
     * surfaced as 5xx by Google's edge). We use this to skip the disable path
     * for Pro models entirely while keeping it for Flash where 0 is allowed.
     *
     * The heuristic matches `pro` only as a hyphen- or slash-delimited token
     * (or at the start/end of the string), so unrelated names that happen to
     * contain the substring (e.g. an internal alias with `prompt`/`promo`/
     * `approve` in it) don't accidentally trip the Pro guard.
     *
     * Examples that match: `gemini-2.5-pro`, `gemini-pro`, `gemini-1.5-pro-002`,
     * `models/gemini-3.0-pro-latest`.
     * Examples that don't match: `gemini-flash-promo`, `gemini-prompt-tuner`.
     */
    private function isProGeminiModel(string $model): bool
    {
        $lower = strtolower($model);

        return 1 === preg_match('/(?:^|[\/-])pro(?:[\/-]|$)/', $lower);
    }

    /**
     * Translate the cross-provider `reasoning_effort` knob into Google's
     * `generationConfig.thinkingConfig` payload.
     *
     * Returns null when no thinking config should be sent (Google falls back
     * to its server-side default). Accepts either `reasoning_effort`
     * (cross-provider) or the Google-native `thinking_budget` key.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, int|bool|string>|null
     */
    private function resolveThinkingConfig(array $options, string $model = ''): ?array
    {
        // Public Gemini 4 ids ignore thinking_budget and sampling.
        // Map the effort onto thinkingLevel so a deprecated budget is never sent.
        if ('' !== $model && $this->usesThinkingLevel($model)) {
            return $this->thinkingLevelConfig($options, $model);
        }

        // Native passthrough — admin/per-prompt override wins over the
        // generic effort knob (and bypasses the Pro-tier guard, since the
        // caller is explicit about the budget).
        if (array_key_exists('thinking_budget', $options)) {
            $budget = (int) $options['thinking_budget'];

            return ['thinkingBudget' => $budget];
        }

        // Cross-provider semantic levels. Thinking off stays a zero budget
        // on Flash (and is omitted on Pro, which rejects 0). A chosen `low`
        // is a real, smaller budget — not off.
        $effort = $this->reasoningEffort($options);

        if (null === $effort) {
            return null;
        }

        // Pro guard: gemini-*-pro models reject `thinkingBudget: 0` with HTTP
        // 4xx (Google sometimes maps this to an opaque 503). For Pro models
        // we OMIT thinkingConfig on the disable path and let Google's
        // server-side default apply — the user picked Pro, they expect
        // reasoning. Flash models accept 0 for max-speed mode.
        $isPro = '' !== $model && $this->isProGeminiModel($model);

        return match ($effort) {
            'off', 'none', 'disabled' => $isPro ? null : ['thinkingBudget' => 0],
            'low' => ['thinkingBudget' => self::LOW_THINKING_BUDGET],
            'medium' => ['thinkingBudget' => 1024],
            'high' => ['thinkingBudget' => 8192],
            'dynamic' => ['thinkingBudget' => -1],
            default => null,
        };
    }

    /**
     * Sampling stays on every Gemini model except the public Gemini 4 ids,
     * which ignore in-range temperature, topP and topK and reject out-of-range
     * values. Those ids never receive sampling parameters.
     *
     * Buffered chat only attaches a thinking config for those ids. Other models
     * keep the previous buffered request, which never sent `thinkingBudget`.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function generationConfig(array $options, string $model, bool $includeThinking): array
    {
        $gemini4 = $this->usesThinkingLevel($model);
        $defaultMaxTokens = $gemini4
            ? Gemini4Models::MAX_OUTPUT_TOKENS
            : ChatProviderInterface::DEFAULT_MAX_COMPLETION_TOKENS;

        $config = [
            'temperature' => $options['temperature'] ?? 0.7,
            'topP' => $options['top_p'] ?? 0.95,
            'topK' => $options['top_k'] ?? 40,
            'maxOutputTokens' => $options['max_tokens'] ?? $defaultMaxTokens,
        ];

        if ($gemini4) {
            unset($config['temperature'], $config['topP'], $config['topK']);
        }
        $sampling = ChatSamplingFields::google($options);
        if ($gemini4) {
            unset($sampling['seed']);
        }
        $config += $sampling;

        if ($includeThinking) {
            $thinking = $this->resolveThinkingConfig($options, $model);
            if (null !== $thinking) {
                $config['thinkingConfig'] = $thinking;
            }
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function requestTimeout(string $model, int $default, array $options = []): int
    {
        $base = $this->usesThinkingLevel($model) ? Gemini4Models::TIMEOUT_SECONDS : $default;
        $requested = self::namedTimeout($options);

        return null === $requested ? $base : min($base, $requested);
    }

    /**
     * A named deadline also bounds the whole request. Idle timeout alone
     * lets a trickle of bytes run past it. No named deadline keeps the
     * previous request, which had no total-duration cap.
     *
     * @param array<string, mixed> $options
     *
     * @return array{max_duration?: int}
     */
    private function durationLimit(array $options, int $timeout): array
    {
        return null === self::namedTimeout($options) ? [] : ['max_duration' => $timeout];
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function namedTimeout(array $options): ?int
    {
        $requested = $options['timeout'] ?? null;

        return is_int($requested) && $requested >= 1 ? $requested : null;
    }

    private function usesThinkingLevel(string $model): bool
    {
        return Gemini4Models::usesThinkingLevel($model);
    }

    /**
     * Gemini 4 has no off switch. The lowest level is `low`; an omitted effort
     * leaves Google's default in place. An explicit thinking_budget is ignored.
     * `minimal` is not a valid level and is not sent. `xhigh` is sent only for
     * Hydrogen and Neon.
     *
     * @param array<string, mixed> $options
     *
     * @return array{thinkingLevel: string}|null
     */
    private function thinkingLevelConfig(array $options, string $model): ?array
    {
        $level = Gemini4Models::thinkingLevel($this->reasoningEffort($options), $model);

        return null === $level ? null : ['thinkingLevel' => $level];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function reasoningEffort(array $options): ?string
    {
        $effort = $options['reasoning_effort'] ?? null;
        if (null === $effort && array_key_exists('reasoning', $options)) {
            $effort = ((bool) $options['reasoning']) ? 'high' : 'off';
        }

        return \is_string($effort) ? $effort : null;
    }
}
