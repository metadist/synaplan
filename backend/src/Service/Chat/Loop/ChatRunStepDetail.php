<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Tool\ApprovalArgsRedactor;

/**
 * What a step of a chat run shows when the person opens it: the arguments a
 * tool was called with, the start of what it gave back, a thought, or a
 * sentence said between steps.
 *
 * Everything here is kept and shown later, so it is cut to a fixed length and
 * loses what looks like a credential. It is text for a reader, never markup.
 */
final readonly class ChatRunStepDetail
{
    public const ARGS_CHARS = 4000;
    public const RESULT_CHARS = 4000;
    public const THOUGHT_CHARS = 8000;
    public const SAID_CHARS = 8000;

    /** An HTTP auth scheme followed by its token, anywhere in a text. */
    private const AUTH_IN_TEXT = '/\b(bearer|basic)\s+[A-Za-z0-9._~+\/=-]{16,}/i';

    /**
     * @param array{id: string, name: string, args: array<string, mixed>} $call
     *
     * @return array<string, mixed>
     */
    public static function tool(array $call, ChatToolResult $result, int $ms): array
    {
        $shown = $result->shown ?? $result->text;
        $text = self::scrub((new ApprovalArgsRedactor())->hideIn($shown, $call['args']));
        $data = [
            'tool' => $call['name'],
            'id' => $call['id'],
            'chars' => mb_strlen($shown),
            'failed' => $result->failed,
            'declined' => $result->declined,
            'ms' => max(0, $ms),
            'args' => self::args($call['args']),
            'result' => mb_substr($text, 0, self::RESULT_CHARS),
            'truncated' => mb_strlen($text) > self::RESULT_CHARS,
        ];
        if ($result->unknown) {
            $data['unknown'] = true;
        }
        if (null !== $result->title) {
            $data['title'] = $result->title;
        }
        if (null !== $result->source) {
            $data['source'] = $result->source;
        }

        return $result->declined ? ChatRunRejectNote::shown($data) : $data;
    }

    /**
     * @return array{step: int, ms: int, text: string, truncated: bool}
     */
    public static function thought(int $step, int $ms, string $text): array
    {
        $text = self::scrub(trim($text));

        return [
            'step' => $step,
            'ms' => max(0, $ms),
            'text' => mb_substr($text, 0, self::THOUGHT_CHARS),
            'truncated' => mb_strlen($text) > self::THOUGHT_CHARS,
        ];
    }

    /**
     * A sentence the run wrote before it called a tool. The text is the start
     * of what was said, unchanged, so a reader can tell it from the answer.
     *
     * @return array{step: int, text: string, truncated: bool}
     */
    public static function said(int $step, string $text): array
    {
        $text = trim($text);

        return [
            'step' => $step,
            'text' => mb_substr($text, 0, self::SAID_CHARS),
            'truncated' => mb_strlen($text) > self::SAID_CHARS,
        ];
    }

    /**
     * @param array<string, mixed> $args
     */
    private static function args(array $args): string
    {
        $json = json_encode(
            (object) (new ApprovalArgsRedactor())->redact($args),
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
        $json = \is_string($json) ? self::scrub($json) : '{}';

        return mb_strlen($json) > self::ARGS_CHARS ? mb_substr($json, 0, self::ARGS_CHARS).'…' : $json;
    }

    private static function scrub(string $text): string
    {
        return (string) preg_replace(self::AUTH_IN_TEXT, '$1 '.ApprovalArgsRedactor::MASK, $text);
    }
}
