<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Model\ImageFrame;

/**
 * Parsed POST /v1/images/generations body (OpenAI shape).
 */
final readonly class OpenAiImageGenerationRequest
{
    public const MAX_PROMPT_CHARS = 32_000;
    public const MAX_IMAGES = 4;
    public const DEFAULT_SIZE = '1024x1024';

    private const QUALITIES = ['auto', 'standard', 'hd', 'low', 'medium', 'high'];

    public function __construct(
        public string $prompt,
        public ?string $model,
        public int $n,
        public string $size,
        public ?string $quality,
        public string $responseFormat,
        /** The size the caller asked for; null when the body named none. */
        public ?ImageFrame $frame = null,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @param bool                 $fromEditor the office editor asks: it names no format and reads only the bytes
     */
    public static function fromBody(array $body, bool $fromEditor = false): self
    {
        $prompt = $body['prompt'] ?? null;
        if (!\is_string($prompt) || '' === trim($prompt)) {
            throw OpenAiGatewayException::invalid('prompt is required and must be a non-empty string', 'invalid_prompt');
        }
        if (mb_strlen($prompt) > self::MAX_PROMPT_CHARS) {
            throw OpenAiGatewayException::invalid(sprintf('prompt is longer than %d characters', self::MAX_PROMPT_CHARS), 'invalid_prompt');
        }

        $n = $body['n'] ?? 1;
        if (!\is_int($n) || $n < 1 || $n > self::MAX_IMAGES) {
            throw OpenAiGatewayException::invalid(sprintf('n must be an integer between 1 and %d', self::MAX_IMAGES), 'invalid_n');
        }

        try {
            $frame = null !== ($body['size'] ?? null) ? ImageFrame::ofSize($body['size']) : null;
        } catch (\InvalidArgumentException $e) {
            throw OpenAiGatewayException::invalid($e->getMessage(), 'invalid_size');
        }
        $size = $frame?->size() ?? self::DEFAULT_SIZE;

        $quality = $body['quality'] ?? null;
        if (null !== $quality && (!\is_string($quality) || !\in_array($quality, self::QUALITIES, true))) {
            throw OpenAiGatewayException::invalid('quality must be one of: '.implode(', ', self::QUALITIES), 'invalid_quality');
        }

        $format = $body['response_format'] ?? ($fromEditor ? 'b64_json' : 'url');
        if ('url' !== $format && 'b64_json' !== $format) {
            throw OpenAiGatewayException::invalid('response_format must be "url" or "b64_json"', 'invalid_response_format');
        }

        return new self($prompt, OpenAiGatewayModels::modelField($body), $n, $size, $quality, $format, $frame);
    }
}
