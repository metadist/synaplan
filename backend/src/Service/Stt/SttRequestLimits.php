<?php

declare(strict_types=1);

namespace App\Service\Stt;

use App\Service\Stt\Exception\SttUploadTooLargeException;

/**
 * App limits on what a transcription request may carry, checked before any
 * audio is stored or a model runs. The upload cap matches OpenAI's 25 MB; the
 * language is a plain code because it is handed to the speech engine as a
 * command-line value. Engines know only the base language (`pt`, not `pt-BR`),
 * so {@see self::normalizeLanguage()} hands them that.
 */
final class SttRequestLimits
{
    public const MAX_UPLOAD_BYTES = 26_214_400;
    /** A base64 body carries 4 bytes per 3 audio bytes, plus room for the JSON or form around it. */
    public const MAX_ENCODED_BODY_BYTES = 34_952_534 + 65_536;
    public const MAX_PROMPT_CHARS = 4_000;

    public const RESPONSE_FORMATS = ['json', 'text', 'verbose_json'];
    private const LANGUAGE_PATTERN = '/^(auto|[a-z]{2,3}(-[a-z0-9]{2,8})?)\z/i';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $options request options with optional `language` and `prompt`
     *
     * @throws \InvalidArgumentException
     */
    public static function checkOptions(array $options): void
    {
        $language = $options['language'] ?? null;
        $prompt = $options['prompt'] ?? null;
        self::checkLanguage(\is_string($language) && '' !== trim($language) ? trim($language) : null);
        self::checkPrompt(\is_string($prompt) ? $prompt : null);
    }

    /**
     * @throws SttUploadTooLargeException
     */
    public static function checkUploadSize(int $bytes): void
    {
        if ($bytes > self::MAX_UPLOAD_BYTES) {
            throw new SttUploadTooLargeException(sprintf('Audio file is too large (%d bytes, max %d). Split it or use a transcription session.', $bytes, self::MAX_UPLOAD_BYTES));
        }
    }

    /**
     * The announced size of a request body that may carry the audio base64-encoded.
     *
     * @throws SttUploadTooLargeException
     */
    public static function checkEncodedBodySize(int $bytes): void
    {
        if ($bytes > self::MAX_ENCODED_BODY_BYTES) {
            throw new SttUploadTooLargeException(sprintf('Request body is too large (%d bytes). Audio may be at most %d bytes; split it or use a transcription session.', $bytes, self::MAX_UPLOAD_BYTES));
        }
    }

    /**
     * The base language an engine understands, lower-case; null means detect.
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizeLanguage(mixed $language): ?string
    {
        if (!\is_string($language) || '' === trim($language)) {
            return null;
        }
        $language = trim($language);
        self::checkLanguage($language);
        $base = strtolower(explode('-', $language)[0]);

        return 'auto' === $base ? null : $base;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function checkLanguage(?string $language): void
    {
        if (null !== $language && 1 !== preg_match(self::LANGUAGE_PATTERN, $language)) {
            throw new \InvalidArgumentException('language must be a language code such as "en", "de" or "pt-BR", or "auto".');
        }
    }

    /**
     * One-shot transcription answers as json, text or verbose_json. srt and
     * vtt are OpenAI formats Synaplan does not produce; refusing them up front
     * beats transcribing and then answering in a format the client did not ask for.
     *
     * @throws \InvalidArgumentException
     */
    public static function checkResponseFormat(mixed $format): void
    {
        if (null === $format || '' === $format) {
            return;
        }
        if (!\is_string($format) || !\in_array(strtolower($format), self::RESPONSE_FORMATS, true)) {
            throw new \InvalidArgumentException(sprintf('response_format must be one of %s.', implode(', ', self::RESPONSE_FORMATS)));
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function checkPrompt(?string $prompt): void
    {
        if (null !== $prompt && mb_strlen($prompt) > self::MAX_PROMPT_CHARS) {
            throw new \InvalidArgumentException(sprintf('prompt is too long (max %d characters).', self::MAX_PROMPT_CHARS));
        }
    }
}
