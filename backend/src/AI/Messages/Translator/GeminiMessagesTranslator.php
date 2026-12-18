<?php

declare(strict_types=1);

namespace App\AI\Messages\Translator;

use App\AI\Messages\MessagesTranslatorInterface;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\AnthropicServerTools;
use App\AI\Provider\Google\Gemini4Models;
use App\AI\Provider\Google\GoogleApiClient;
use App\AI\Provider\Google\GoogleThoughtSignature;
use App\AI\Provider\Google\GoogleUsage;
use App\AI\Tool\OpenAiToolShapes;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Anthropic Messages ↔ Gemini generateContent translator.
 *
 * Uses `parametersJsonSchema` for tool declarations (Gemini 2026 surface) so
 * MCP `input_schema` passes through with light guardrails. Strips Anthropic
 * `thinking` / beta body fields that Claude Code sends to aliases. Image
 * blocks map to `inlineData` / `fileData` so vision survives the alias route.
 */
#[AutoconfigureTag('app.messages.translator')]
final readonly class GeminiMessagesTranslator implements MessagesTranslatorInterface
{
    private const DEFAULT_UPSTREAM = 'https://generativelanguage.googleapis.com';
    private const API_VERSION = 'v1beta';
    private const DEFAULT_TIMEOUT = 600;
    private const MISSING_MODEL_MESSAGE = 'model: Field required';

    private const STRIP_KEYS = [
        'thinking',
        'context_management',
        'output_config',
        'mcp_servers',
        'container',
    ];

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    public function supports(string $providerName): bool
    {
        $p = strtolower($providerName);

        return 'google' === $p || 'gemini' === $p;
    }

    public function complete(array $requestBody, array $context): array
    {
        $modelName = $this->modelName($requestBody);
        if (null === $modelName) {
            return [
                'status' => 400,
                'headers' => [],
                'body' => $this->missingModelError(),
                'usage' => new MessagesUsage(),
            ];
        }

        $payload = $this->toGeminiRequest($requestBody);
        $response = $this->request($payload, $context, $modelName, stream: false);
        $status = $response->getStatusCode();
        $headers = $response->getHeaders(false);
        $raw = $response->getContent(false);
        $decoded = json_decode($raw, true);

        if ($status >= 400) {
            return [
                'status' => $status,
                'headers' => $headers,
                'body' => $this->toAnthropicError(\is_array($decoded) ? $decoded : null, $raw, $status),
                'usage' => new MessagesUsage(),
            ];
        }

        if (!\is_array($decoded)) {
            return [
                'status' => 502,
                'headers' => $headers,
                'body' => $this->toAnthropicError(null, 'Invalid Gemini response', 502),
                'usage' => new MessagesUsage(),
            ];
        }

        $anthropic = $this->fromGeminiResponse($decoded, $requestBody);

        return [
            'status' => 200,
            'headers' => $headers,
            'body' => $anthropic,
            'usage' => MessagesUsage::fromAnthropicUsage(
                $anthropic['usage'] ?? [],
                \is_string($anthropic['stop_reason'] ?? null) ? $anthropic['stop_reason'] : null,
            ),
        ];
    }

    public function stream(array $requestBody, array $context, callable $emit): MessagesUsage
    {
        $modelName = $this->modelName($requestBody);
        if (null === $modelName) {
            $emit(['event' => 'error', 'data' => $this->missingModelError()]);

            return new MessagesUsage();
        }

        $payload = $this->toGeminiRequest($requestBody);
        $response = $this->request($payload, $context, $modelName, stream: true);
        $status = $response->getStatusCode();
        if ($status >= 400) {
            $raw = $response->getContent(false);
            $decoded = json_decode($raw, true);
            $emit([
                'event' => 'error',
                'data' => $this->toAnthropicError(\is_array($decoded) ? $decoded : null, $raw, $status),
            ]);

            return new MessagesUsage();
        }

        return $this->streamGeminiToAnthropic($response, $requestBody, $emit);
    }

    /**
     * @param array<string, mixed> $requestBody
     *
     * @return array<string, mixed>
     */
    public function toGeminiRequest(array $requestBody): array
    {
        $model = \is_string($requestBody['model'] ?? null) ? $requestBody['model'] : '';
        $gemini4 = Gemini4Models::usesThinkingLevel($model);
        $thinkingLevel = $gemini4 ? Gemini4Models::thinkingLevelFromMessagesRequest($requestBody, $model) : null;

        foreach (self::STRIP_KEYS as $key) {
            unset($requestBody[$key]);
        }

        $systemInstruction = null;
        $system = $requestBody['system'] ?? null;
        if (\is_string($system) && '' !== $system) {
            $systemInstruction = ['parts' => [['text' => $system]]];
        } elseif (\is_array($system)) {
            $text = $this->flattenText($system);
            if ('' !== $text) {
                $systemInstruction = ['parts' => [['text' => $text]]];
            }
        }

        $toolNamesById = $this->indexToolUseNames($requestBody['messages'] ?? []);
        $contents = [];
        foreach ($requestBody['messages'] ?? [] as $msg) {
            if (!\is_array($msg)) {
                continue;
            }
            $mapped = $this->mapMessage($msg, $toolNamesById);
            if (null !== $mapped) {
                $contents[] = $mapped;
            }
        }

        $payload = ['contents' => $contents];
        if (null !== $systemInstruction) {
            $payload['systemInstruction'] = $systemInstruction;
        }

        $generationConfig = [];
        if (isset($requestBody['max_tokens'])) {
            $generationConfig['maxOutputTokens'] = (int) $requestBody['max_tokens'];
        }
        // Gemini 4 ignores sampling and warns when it is sent.
        if (!$gemini4 && isset($requestBody['temperature'])) {
            $generationConfig['temperature'] = (float) $requestBody['temperature'];
        }
        if (!$gemini4 && isset($requestBody['top_p'])) {
            $generationConfig['topP'] = (float) $requestBody['top_p'];
        }
        if (null !== $thinkingLevel) {
            $generationConfig['thinkingConfig'] = ['thinkingLevel' => $thinkingLevel];
        }
        if ([] !== $generationConfig) {
            $payload['generationConfig'] = $generationConfig;
        }

        if (isset($requestBody['tools']) && \is_array($requestBody['tools']) && [] !== $requestBody['tools']) {
            $clientTools = [];
            foreach ($requestBody['tools'] as $tool) {
                if (!\is_array($tool) || AnthropicServerTools::isServerToolDeclaration($tool)) {
                    // Server tools (`web_search_*`, `code_execution_*`, …) are
                    // executed by the API side, not by the model, and carry no
                    // input schema. Mapping one to a function declaration would
                    // hand the model a tool nobody can answer.
                    continue;
                }
                $clientTools[] = $tool;
            }
            $declarations = OpenAiToolShapes::toGeminiDeclarations($clientTools);
            if ([] !== $declarations) {
                $payload['tools'] = [['functionDeclarations' => $declarations]];
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $gemini
     * @param array<string, mixed> $originalRequest
     *
     * @return array<string, mixed>
     */
    public function fromGeminiResponse(array $gemini, array $originalRequest): array
    {
        $candidate = $gemini['candidates'][0] ?? [];
        $parts = $candidate['content']['parts'] ?? [];
        $content = [];
        $pendingSig = null;
        $candidateSig = \is_array($candidate) ? GoogleThoughtSignature::fromPart($candidate) : null;
        if (\is_array($parts)) {
            foreach ($parts as $i => $part) {
                if (!\is_array($part)) {
                    continue;
                }
                $fc = \is_array($part['functionCall'] ?? null) ? $part['functionCall'] : [];
                $ownSig = GoogleThoughtSignature::fromPart($part, $fc);
                if ([] !== $fc) {
                    $args = $fc['args'] ?? [];
                    $block = [
                        'type' => 'tool_use',
                        'id' => 'toolu_gemini_'.$i,
                        'name' => (string) ($fc['name'] ?? 'tool'),
                        'input' => \is_array($args) ? $args : [],
                    ];
                    $sig = $ownSig ?? $pendingSig ?? $candidateSig;
                    $pendingSig = null;
                    $candidateSig = null;
                    if (null !== $sig) {
                        $block['thought_signature'] = $sig;
                    }
                    $content[] = $block;
                    continue;
                }
                if (null !== $ownSig) {
                    $pendingSig = $ownSig;
                }
                if (isset($part['text']) && \is_string($part['text']) && empty($part['thought'])) {
                    $content[] = ['type' => 'text', 'text' => $part['text']];
                }
            }
        }

        $finish = (string) ($candidate['finishReason'] ?? 'STOP');
        $hasTools = false;
        foreach ($content as $block) {
            if ('tool_use' === $block['type']) {
                $hasTools = true;
                break;
            }
        }
        $stopReason = match (true) {
            $hasTools => 'tool_use',
            \in_array($finish, ['MAX_TOKENS', 'CONTINUATION'], true) => 'max_tokens',
            default => 'end_turn',
        };

        $usage = GoogleUsage::fromMetadata(\is_array($gemini['usageMetadata'] ?? null) ? $gemini['usageMetadata'] : []);

        return [
            'id' => 'msg_'.bin2hex(random_bytes(8)),
            'type' => 'message',
            'role' => 'assistant',
            'model' => (string) ($originalRequest['model'] ?? ''),
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => [
                'input_tokens' => $usage['prompt_tokens'],
                'output_tokens' => $usage['completion_tokens'],
                'cache_creation_input_tokens' => 0,
                'cache_read_input_tokens' => $usage['cached_tokens'],
            ],
        ];
    }

    /**
     * @param list<mixed> $messages
     *
     * @return array<string, string> tool_use id → name
     */
    private function indexToolUseNames(array $messages): array
    {
        $map = [];
        foreach ($messages as $msg) {
            if (!\is_array($msg) || !\is_array($msg['content'] ?? null)) {
                continue;
            }
            foreach ($msg['content'] as $block) {
                if (\is_array($block) && 'tool_use' === ($block['type'] ?? '') && isset($block['id'], $block['name'])) {
                    $map[(string) $block['id']] = (string) $block['name'];
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed>  $msg
     * @param array<string, string> $toolNamesById
     *
     * @return array{role: string, parts: list<array<string, mixed>>}|null
     */
    private function mapMessage(array $msg, array $toolNamesById = []): ?array
    {
        $role = (string) ($msg['role'] ?? 'user');
        $geminiRole = 'assistant' === $role ? 'model' : 'user';
        $content = $msg['content'] ?? '';
        $parts = [];

        if (\is_string($content)) {
            $parts[] = ['text' => $content];
        } elseif (\is_array($content)) {
            foreach ($content as $block) {
                if (!\is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                if ('text' === $type) {
                    $parts[] = ['text' => (string) ($block['text'] ?? '')];
                } elseif ('image' === $type) {
                    $part = $this->imageBlockToPart($block);
                    if (null !== $part) {
                        $parts[] = $part;
                    }
                } elseif ('tool_use' === $type) {
                    $part = [
                        'functionCall' => [
                            'name' => (string) ($block['name'] ?? 'tool'),
                            // An empty input must stay a JSON object: a list is a 400 at Gemini.
                            'args' => \is_array($block['input'] ?? null) && [] !== $block['input'] ? $block['input'] : new \stdClass(),
                        ],
                    ];
                    $sig = $block['thought_signature'] ?? $block['thoughtSignature'] ?? null;
                    if (\is_string($sig) && '' !== $sig) {
                        // Gemini 3.x requires the signature on the Part, not
                        // inside functionCall (3.5 Flash 400s on the latter).
                        $part['thoughtSignature'] = $sig;
                    }
                    $parts[] = $part;
                    $geminiRole = 'model';
                } elseif ('tool_result' === $type) {
                    $result = $block['content'] ?? '';
                    if (\is_array($result)) {
                        $result = $this->flattenText($result);
                    }
                    $toolUseId = (string) ($block['tool_use_id'] ?? '');
                    $parts[] = [
                        'functionResponse' => [
                            'name' => $toolNamesById[$toolUseId] ?? $toolUseId ?: 'tool',
                            'response' => ['content' => (string) $result],
                        ],
                    ];
                    $geminiRole = 'user';
                }
            }
        }

        if ([] === $parts) {
            return null;
        }

        return ['role' => $geminiRole, 'parts' => $parts];
    }

    /**
     * Anthropic `image` block → Gemini part.
     *
     * Base64 sources become `inlineData`, URL sources `fileData`. Anything the
     * shape does not cover returns null so the turn is still sent without it,
     * rather than failing the whole request.
     *
     * @param array<string, mixed> $block
     *
     * @return array<string, mixed>|null
     */
    private function imageBlockToPart(array $block): ?array
    {
        $source = $block['source'] ?? null;
        if (!\is_array($source)) {
            return null;
        }

        $sourceType = (string) ($source['type'] ?? '');
        $mimeType = \is_string($source['media_type'] ?? null) ? $source['media_type'] : 'image/png';

        if ('base64' === $sourceType) {
            $data = $source['data'] ?? null;
            if (!\is_string($data) || '' === $data) {
                return null;
            }

            return ['inlineData' => ['mimeType' => $mimeType, 'data' => $data]];
        }

        if ('url' === $sourceType && \is_string($source['url'] ?? null) && '' !== $source['url']) {
            return ['fileData' => ['mimeType' => $mimeType, 'fileUri' => $source['url']]];
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>>|array<string, mixed> $blocks
     */
    private function flattenText(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (\is_array($block) && 'text' === ($block['type'] ?? '')) {
                $parts[] = (string) ($block['text'] ?? '');
            }
        }

        return implode("\n", $parts);
    }

    /**
     * The gateway always resolves an alias to a provider model before it calls
     * a translator, so a request without one is malformed. It is refused here
     * instead of being sent to a guessed default model.
     *
     * @param array<string, mixed> $requestBody
     */
    private function modelName(array $requestBody): ?string
    {
        $model = $requestBody['model'] ?? null;

        return \is_string($model) && '' !== trim($model) ? $model : null;
    }

    /**
     * @return array{type: string, error: array{type: string, message: string}}
     */
    private function missingModelError(): array
    {
        return [
            'type' => 'error',
            'error' => ['type' => 'invalid_request_error', 'message' => self::MISSING_MODEL_MESSAGE],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     */
    private function request(array $payload, array $context, string $modelName, bool $stream): ResponseInterface
    {
        $upstream = rtrim((string) ($context['gemini_upstream_url'] ?? self::DEFAULT_UPSTREAM), '/');
        $model = GoogleApiClient::encodeModelId($modelName);
        $timeout = Gemini4Models::usesThinkingLevel($modelName)
            ? Gemini4Models::TIMEOUT_SECONDS
            : self::DEFAULT_TIMEOUT;
        $method = $stream ? 'streamGenerateContent' : 'generateContent';
        $url = sprintf('%s/%s/models/%s:%s', $upstream, self::API_VERSION, $model, $method);
        if ($stream) {
            $url .= '?alt=sse';
        }

        return $this->httpClient->request('POST', $url, [
            'headers' => [
                'content-type' => 'application/json',
                'x-goog-api-key' => $context['api_key'],
            ],
            'json' => $payload,
            'timeout' => $timeout,
            'buffer' => !$stream,
        ]);
    }

    /**
     * @param array<string, mixed>|null $decoded
     *
     * @return array<string, mixed>
     */
    private function toAnthropicError(?array $decoded, string $raw, int $status): array
    {
        $message = 'Gemini upstream error';
        if (\is_array($decoded)) {
            $message = (string) ($decoded['error']['message'] ?? $decoded['message'] ?? $message);
        } elseif ('' !== $raw) {
            $message = $raw;
        }

        $type = match (true) {
            401 === $status, 403 === $status => 'authentication_error',
            404 === $status => 'not_found_error',
            429 === $status => 'rate_limit_error',
            default => 'api_error',
        };

        return [
            'type' => 'error',
            'error' => ['type' => $type, 'message' => $message],
        ];
    }

    /**
     * @param array<string, mixed>                                                    $requestBody
     * @param callable(string|array{event: string, data: array<string, mixed>}): void $emit
     */
    private function streamGeminiToAnthropic(ResponseInterface $response, array $requestBody, callable $emit): MessagesUsage
    {
        $msgId = 'msg_'.bin2hex(random_bytes(8));
        $emit([
            'event' => 'message_start',
            'data' => [
                'type' => 'message_start',
                'message' => [
                    'id' => $msgId,
                    'type' => 'message',
                    'role' => 'assistant',
                    'model' => (string) ($requestBody['model'] ?? ''),
                    'content' => [],
                    'stop_reason' => null,
                    'usage' => ['input_tokens' => 0, 'output_tokens' => 0],
                ],
            ],
        ]);

        $textStarted = false;
        $textIndex = 0;
        $nextIndex = 0;
        $stopReason = 'end_turn';
        $inputTokens = 0;
        $outputTokens = 0;
        $cacheRead = 0;
        $buffer = '';
        $toolIndex = 0;
        $carrySig = null;
        $candidateSig = null;

        foreach ($this->httpClient->stream($response) as $chunk) {
            set_time_limit(0);
            if ($chunk->isTimeout()) {
                continue;
            }
            $buffer .= $chunk->getContent();
            while (false !== ($pos = strpos($buffer, "\n"))) {
                $line = trim(substr($buffer, 0, $pos));
                $buffer = substr($buffer, $pos + 1);
                if ('' === $line || !str_starts_with($line, 'data:')) {
                    continue;
                }
                $payload = trim(substr($line, 5));
                $decoded = json_decode($payload, true);
                if (!\is_array($decoded)) {
                    continue;
                }

                [$inputTokens, $outputTokens, $cacheRead] = GoogleUsage::running($decoded['usageMetadata'] ?? null, $inputTokens, $outputTokens, $cacheRead);

                $candidate = $decoded['candidates'][0] ?? [];
                if (\is_array($candidate)) {
                    $eventCandidateSig = GoogleThoughtSignature::fromPart($candidate);
                    if (null !== $eventCandidateSig) {
                        $candidateSig = $eventCandidateSig;
                    }
                    $parts = $candidate['content']['parts'] ?? [];
                } else {
                    $parts = [];
                }
                if (!\is_array($parts)) {
                    continue;
                }
                foreach ($parts as $part) {
                    if (!\is_array($part)) {
                        continue;
                    }
                    $fc = \is_array($part['functionCall'] ?? null) ? $part['functionCall'] : [];
                    $ownSig = GoogleThoughtSignature::fromPart($part, $fc);
                    if ([] === $fc && null !== $ownSig) {
                        $carrySig = $ownSig;
                    }
                    if (isset($part['text']) && \is_string($part['text']) && '' !== $part['text'] && empty($part['thought'])) {
                        if (!$textStarted) {
                            $textIndex = $nextIndex++;
                            $emit([
                                'event' => 'content_block_start',
                                'data' => [
                                    'type' => 'content_block_start',
                                    'index' => $textIndex,
                                    'content_block' => ['type' => 'text', 'text' => ''],
                                ],
                            ]);
                            $textStarted = true;
                        }
                        $emit([
                            'event' => 'content_block_delta',
                            'data' => [
                                'type' => 'content_block_delta',
                                'index' => $textIndex,
                                'delta' => ['type' => 'text_delta', 'text' => $part['text']],
                            ],
                        ]);
                    }
                    if (isset($part['functionCall']) && \is_array($part['functionCall'])) {
                        $stopReason = 'tool_use';
                        $idx = $nextIndex++;
                        $fc = $part['functionCall'];
                        $args = $fc['args'] ?? [];
                        $json = json_encode(\is_array($args) && [] !== $args ? $args : new \stdClass(), \JSON_THROW_ON_ERROR);
                        $contentBlock = [
                            'type' => 'tool_use',
                            'id' => 'toolu_gemini_'.$toolIndex++,
                            'name' => (string) ($fc['name'] ?? 'tool'),
                            'input' => [],
                        ];
                        $sig = $ownSig ?? $carrySig ?? $candidateSig;
                        $carrySig = null;
                        $candidateSig = null;
                        if (null !== $sig) {
                            $contentBlock['thought_signature'] = $sig;
                        }
                        $emit([
                            'event' => 'content_block_start',
                            'data' => [
                                'type' => 'content_block_start',
                                'index' => $idx,
                                'content_block' => $contentBlock,
                            ],
                        ]);
                        $emit([
                            'event' => 'content_block_delta',
                            'data' => [
                                'type' => 'content_block_delta',
                                'index' => $idx,
                                'delta' => ['type' => 'input_json_delta', 'partial_json' => $json],
                            ],
                        ]);
                        $emit([
                            'event' => 'content_block_stop',
                            'data' => ['type' => 'content_block_stop', 'index' => $idx],
                        ]);
                    }
                }

                $finish = $decoded['candidates'][0]['finishReason'] ?? null;
                if (\in_array($finish, ['MAX_TOKENS', 'CONTINUATION'], true)) {
                    $stopReason = 'max_tokens';
                }
            }
        }

        if ($textStarted) {
            $emit([
                'event' => 'content_block_stop',
                'data' => ['type' => 'content_block_stop', 'index' => $textIndex],
            ]);
        }

        $emit([
            'event' => 'message_delta',
            'data' => [
                'type' => 'message_delta',
                'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null],
                'usage' => ['output_tokens' => $outputTokens],
            ],
        ]);
        $emit([
            'event' => 'message_stop',
            'data' => ['type' => 'message_stop'],
        ]);

        return new MessagesUsage(
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            cacheCreationTokens: 0,
            cacheReadTokens: $cacheRead,
            stopReason: $stopReason,
        );
    }
}
