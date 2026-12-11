<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\OpenAI\OpenAiGatewayToolCatalog;
use App\AI\Tool\OpenAiToolShapes;

/**
 * Parsed POST /v1/chat/completions body.
 *
 * Messages stay intact (assistant tool_calls, role: tool, array content).
 * tools / tool_choice are validated through {@see OpenAiToolShapes}.
 */
final readonly class OpenAiChatCompletionRequest
{
    /**
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     */
    public function __construct(
        public array $messages,
        public ?string $model,
        public ?float $temperature,
        public ?int $maxTokens,
        public bool $stream,
        public array $tools,
        public mixed $toolChoice,
        public ?bool $parallelToolCalls,
        public bool $includeUsage,
        public OpenAiChatCompletionFlags $flags = new OpenAiChatCompletionFlags(),
    ) {
    }

    /**
     * The requested output limit, lowered to the model's own ceiling when it
     * has one: clients such as SDKs send a large default, and the provider
     * would refuse it.
     */
    public function maxTokensWithin(?int $modelCeiling): ?int
    {
        if (null === $this->maxTokens || null === $modelCeiling || $modelCeiling < 1) {
            return $this->maxTokens;
        }

        return min($this->maxTokens, $modelCeiling);
    }

    /**
     * Decode and check a raw request body.
     */
    public static function fromJson(string $raw): self
    {
        if (RequestFields::bodyTooLarge($raw)) {
            throw new OpenAiChatCompletionRequestException(sprintf('The request body may be at most %d MB.', RequestFields::MAX_BODY_BYTES / 1024 / 1024), 'request_too_large');
        }
        $body = json_decode($raw, true);
        if (!is_array($body) || ([] !== $body && array_is_list($body))) {
            throw new OpenAiChatCompletionRequestException('Invalid JSON body', 'invalid_json');
        }

        return self::fromBody($body);
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function fromBody(array $body): self
    {
        $messages = $body['messages'] ?? null;
        if (!is_array($messages) || [] === $messages) {
            throw new OpenAiChatCompletionRequestException('messages is required and must be a non-empty array', 'missing_messages');
        }

        try {
            $normalizedMessages = OpenAiChatRequestRules::messages($messages);
            $sampling = OpenAiChatRequestRules::sampling($body);
            OpenAiChatRequestRules::acceptedFields($body);
        } catch (InvalidRequestField $e) {
            $code = str_starts_with($e->param, 'messages') ? 'invalid_messages' : 'invalid_value';
            throw new OpenAiChatCompletionRequestException($e->getMessage(), $code, $e->param);
        }

        $tools = [];
        if (array_key_exists('tools', $body)) {
            try {
                $tools = OpenAiToolShapes::validateTools($body['tools']);
            } catch (\InvalidArgumentException $e) {
                throw new OpenAiChatCompletionRequestException($e->getMessage(), 'invalid_tools');
            }
        }

        $toolChoice = null;
        if (array_key_exists('tool_choice', $body)) {
            try {
                $toolChoice = OpenAiToolShapes::validateToolChoice($body['tool_choice']);
            } catch (\InvalidArgumentException $e) {
                throw new OpenAiChatCompletionRequestException($e->getMessage(), 'invalid_tool_choice');
            }
        }

        $parallelToolCalls = null;
        if (array_key_exists('parallel_tool_calls', $body)) {
            $rawParallel = $body['parallel_tool_calls'];
            if (!is_bool($rawParallel) && 0 !== $rawParallel && 1 !== $rawParallel) {
                throw new OpenAiChatCompletionRequestException('parallel_tool_calls must be a boolean', 'invalid_parallel_tool_calls');
            }
            $parallelToolCalls = (bool) $rawParallel;
        }

        // Types were checked by OpenAiChatRequestRules::acceptedFields().
        $model = $body['model'] ?? null;
        $reasoningEffort = $body['reasoning_effort'] ?? null;
        $reasoningEffort = is_string($reasoningEffort) && '' !== trim($reasoningEffort) ? trim($reasoningEffort) : null;

        return new self(
            messages: $normalizedMessages,
            model: is_string($model) && '' !== $model ? $model : null,
            temperature: $sampling['temperature'],
            maxTokens: $sampling['maxTokens'],
            stream: $sampling['stream'],
            tools: $tools,
            toolChoice: $toolChoice,
            parallelToolCalls: $parallelToolCalls,
            includeUsage: $sampling['includeUsage'],
            flags: new OpenAiChatCompletionFlags(
                reasoningEffort: $reasoningEffort,
                incognito: true === ($body['incognito'] ?? false),
                topP: $sampling['topP'],
                topK: $sampling['topK'],
                serverTools: self::serverTools($body),
                passThrough: OpenAiChatPassThrough::fromBody($body),
            ),
        );
    }

    /**
     * `synaplan_tools`: the Synaplan tools this call may use. Absent means none.
     *
     * @param array<string, mixed> $body
     *
     * @return list<string>
     */
    private static function serverTools(array $body): array
    {
        if (!array_key_exists('synaplan_tools', $body) || null === $body['synaplan_tools']) {
            return [];
        }
        $raw = $body['synaplan_tools'];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new OpenAiChatCompletionRequestException('synaplan_tools must be an array of tool names', 'invalid_synaplan_tools');
        }
        $names = [];
        foreach ($raw as $name) {
            if (!is_string($name) || !in_array($name, OpenAiGatewayToolCatalog::SERVER_TOOLS, true)) {
                throw new OpenAiChatCompletionRequestException(sprintf('synaplan_tools may only contain %s', implode(', ', OpenAiGatewayToolCatalog::SERVER_TOOLS)), 'invalid_synaplan_tools');
            }
            $names[$name] = $name;
        }

        return array_values($names);
    }

    /**
     * Whether the client asked the model to consider tools.
     *
     * A non-empty tools[] always counts. tool_choice other than none also
     * counts (Decision: tools / tool_choice other than none).
     */
    public function requestsTools(): bool
    {
        if ([] !== $this->tools || ([] !== $this->flags->serverTools && 'none' !== $this->toolChoice)) {
            return true;
        }

        if (null === $this->toolChoice || 'none' === $this->toolChoice) {
            return false;
        }

        return true;
    }

    /**
     * Options forwarded to the chat provider (additive contract).
     *
     * @return array<string, mixed>
     */
    public function providerToolOptions(): array
    {
        $options = [];
        if ([] !== $this->tools) {
            $options['tools'] = $this->tools;
        }
        if (null !== $this->toolChoice) {
            $options['tool_choice'] = $this->toolChoice;
        }
        if (null !== $this->parallelToolCalls) {
            $options['parallel_tool_calls'] = $this->parallelToolCalls;
        }
        if (null !== $this->flags->reasoningEffort) {
            $options['reasoning_effort'] = $this->flags->reasoningEffort;
        }
        if (null !== $this->flags->topP) {
            $options['top_p'] = $this->flags->topP;
        }
        if (null !== $this->flags->topK) {
            $options['top_k'] = $this->flags->topK;
        }

        return $options;
    }
}
