<?php

declare(strict_types=1);

namespace App\Service\Api;

/**
 * The field rules of POST /v1/chat/completions. Unknown keys are ignored
 * (decision D7); a known key with a value OpenAI would refuse is refused
 * here too, as 400 invalid_request_error naming the parameter.
 */
final class OpenAiChatRequestRules
{
    public const MAX_MESSAGES = 2048;

    /** A request may not ask for more than this; the model's own ceiling applies after. */
    public const MAX_OUTPUT_TOKENS = 10_000_000;

    private const ROLES = ['system', 'developer', 'user', 'assistant', 'tool'];

    private const RESPONSE_FORMATS = ['text', 'json_object', 'json_schema'];

    private function __construct()
    {
    }

    /**
     * @param array<int|string, mixed> $messages
     *
     * @return list<array<string, mixed>>
     */
    public static function messages(array $messages): array
    {
        if (\count($messages) > self::MAX_MESSAGES) {
            throw new InvalidRequestField('messages', sprintf('messages may hold at most %d entries.', self::MAX_MESSAGES));
        }

        $checked = [];
        foreach (array_values($messages) as $i => $message) {
            $param = sprintf('messages[%d]', $i);
            if (!\is_array($message)) {
                throw new InvalidRequestField($param, sprintf('%s must be an object.', $param));
            }
            $role = $message['role'] ?? null;
            if (!\is_string($role) || !\in_array($role, self::ROLES, true)) {
                throw new InvalidRequestField($param.'.role', sprintf('%s.role must be one of %s.', $param, implode(', ', self::ROLES)));
            }
            $content = $message['content'] ?? null;
            if (null === $content ? 'assistant' !== $role : !self::isContent($content)) {
                throw new InvalidRequestField($param.'.content', sprintf('%s.content must be a string or an array of content parts.', $param));
            }
            $checked[] = $message;
        }

        return $checked;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{temperature: ?float, maxTokens: ?int, topP: ?float, topK: ?int, stream: bool, includeUsage: bool}
     */
    public static function sampling(array $body): array
    {
        $streamOptions = $body['stream_options'] ?? null;
        if (null !== $streamOptions && !\is_array($streamOptions)) {
            throw new InvalidRequestField('stream_options', 'stream_options must be an object.');
        }

        // max_completion_tokens is the current name; it wins when both are sent.
        // Both are read first, so a bad value in either one is refused.
        $maxCompletionTokens = RequestFields::integer($body, 'max_completion_tokens', 1, self::MAX_OUTPUT_TOKENS);
        $legacyMaxTokens = RequestFields::integer($body, 'max_tokens', 1, self::MAX_OUTPUT_TOKENS);
        $maxTokens = $maxCompletionTokens ?? $legacyMaxTokens;

        return [
            'temperature' => RequestFields::number($body, 'temperature', 0, 2),
            'maxTokens' => $maxTokens,
            'topP' => RequestFields::number($body, 'top_p', 0, 1),
            'topK' => RequestFields::integer($body, 'top_k', 1, 100_000),
            'stream' => RequestFields::boolean($body, 'stream') ?? false,
            'includeUsage' => null !== $streamOptions
                && (RequestFields::nested('stream_options', static fn (): ?bool => RequestFields::boolean($streamOptions, 'include_usage')) ?? false),
        ];
    }

    /**
     * Type checks of the remaining known fields: `model`, `reasoning_effort`
     * and `incognito`, which Synaplan reads; `stop`, `seed`, the penalties,
     * `response_format` and `user`, which {@see OpenAiChatPassThrough} hands
     * on; and the fields OpenAI defines that Synaplan accepts but does not use.
     * A typo fails loudly.
     *
     * @param array<string, mixed> $body
     */
    public static function acceptedFields(array $body): void
    {
        RequestFields::string($body, 'model', 256);
        RequestFields::string($body, 'reasoning_effort', 32);
        RequestFields::boolean($body, 'incognito');
        if (1 < (RequestFields::integer($body, 'n', 1, 1_000) ?? 1)) {
            throw new InvalidRequestField('n', 'n must be 1: Synaplan returns one choice per request.');
        }
        RequestFields::number($body, 'presence_penalty', -2, 2);
        RequestFields::number($body, 'frequency_penalty', -2, 2);
        RequestFields::integer($body, 'seed', PHP_INT_MIN, PHP_INT_MAX);
        RequestFields::string($body, 'user', 256);
        RequestFields::boolean($body, 'logprobs');
        RequestFields::integer($body, 'top_logprobs', 0, 20);
        self::stop($body['stop'] ?? null);
        self::responseFormat($body['response_format'] ?? null);
        if (null !== ($body['logit_bias'] ?? null) && !\is_array($body['logit_bias'])) {
            throw new InvalidRequestField('logit_bias', 'logit_bias must be an object.');
        }
    }

    private static function isContent(mixed $content): bool
    {
        if (\is_string($content)) {
            return true;
        }
        if (!\is_array($content) || !array_is_list($content)) {
            return false;
        }
        foreach ($content as $part) {
            if (!\is_array($part) || !\is_string($part['type'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private static function stop(mixed $stop): void
    {
        if (null === $stop || \is_string($stop)) {
            return;
        }
        if (!\is_array($stop) || !array_is_list($stop) || \count($stop) > 4 || [] !== array_filter($stop, static fn (mixed $s): bool => !\is_string($s))) {
            throw new InvalidRequestField('stop', 'stop must be a string or an array of at most 4 strings.');
        }
    }

    private static function responseFormat(mixed $format): void
    {
        if (null === $format) {
            return;
        }
        if (!\is_array($format) || !\in_array($format['type'] ?? null, self::RESPONSE_FORMATS, true)) {
            throw new InvalidRequestField('response_format', sprintf('response_format.type must be one of %s.', implode(', ', self::RESPONSE_FORMATS)));
        }
        if ('json_schema' !== $format['type']) {
            return;
        }
        $spec = $format['json_schema'] ?? null;
        if (!\is_array($spec) || array_is_list($spec)) {
            throw new InvalidRequestField('response_format.json_schema', 'response_format.json_schema must be an object.');
        }
        $name = $spec['name'] ?? null;
        if (!\is_string($name) || 1 !== preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $name)) {
            throw new InvalidRequestField('response_format.json_schema.name', 'response_format.json_schema.name must be 1 to 64 letters, digits, underscores or dashes.');
        }
        $schema = $spec['schema'] ?? null;
        if (null !== $schema && (!\is_array($schema) || (array_is_list($schema) && [] !== $schema))) {
            throw new InvalidRequestField('response_format.json_schema.schema', 'response_format.json_schema.schema must be a JSON Schema object.');
        }
        if (null !== ($spec['strict'] ?? null) && !\is_bool($spec['strict'])) {
            throw new InvalidRequestField('response_format.json_schema.strict', 'response_format.json_schema.strict must be a boolean.');
        }
    }
}
