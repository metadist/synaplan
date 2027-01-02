<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Turns what a vision model answered into the text that was on the picture.
 * {@see \App\AI\Service\AiVisionExecutor} cleans every reply, so a caller of
 * `AiFacade::analyzeImage()` gets the text without the reasoning.
 */
final class VisionReplyText
{
    /** A real transcript of a text-bearing image is longer than a one-line refusal. */
    private const MAX_REFUSAL_LENGTH = 300;

    private const NO_TEXT_PATTERNS = [
        '/there\s+is\s+no\s+(visible|readable|legible|discernible)?\s*text/i',
        '/no\s+(visible|readable|legible|discernible)?\s*text\s+(is\s+)?(present|found|visible|detected|in\s+(the|this)\s+image)/i',
        '/does\s+not\s+contain\s+(any\s+)?(visible\s+)?text/i',
        '/return(ing)?\s+an?\s+empty\s+string/i',
        '/empty\s+string\s+as\s+requested/i',
        // The words for an empty string in place of one: `<empty_string>`, `(empty string)`, `""`.
        '/^\W*(an?\s+)?empty[\s_-]*string\W*$/i',
        '/^["\'`]{2,6}$/',
        '/(cannot|could\s+not|unable\s+to)\s+(find|detect|see|identify)\s+any\s+text/i',
    ];

    /**
     * Drop model reasoning wrappers and the test-fixture prefix so the page
     * text is stored, not the model's scratchpad.
     *
     * A block the token limit cut has no closing tag; nothing after it is an
     * answer. That holds only for a block the reply starts with: a lone
     * `<think>` further down is text of the picture.
     */
    public static function clean(string $reply): string
    {
        $reply = preg_replace('/<think(?=[\s>])[^>]*>[\s\S]*?<\/think>/i', '', $reply) ?? $reply;
        $reply = preg_replace('/^\s*<think(?=[\s>]|$)[\s\S]*$/i', '', $reply) ?? $reply;
        $reply = preg_replace('/^test image description:\s*/i', '', $reply) ?? $reply;

        return trim($reply);
    }

    /**
     * Vision models often ignore "return an empty string" for a picture with
     * no text and answer in prose ("There is no visible text in the image").
     * That sentence is not content of the document.
     */
    public static function saysNoText(string $reply): bool
    {
        $normalized = trim($reply);
        if ('' === $normalized || mb_strlen($normalized) > self::MAX_REFUSAL_LENGTH) {
            return false;
        }

        foreach (self::NO_TEXT_PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $normalized)) {
                return true;
            }
        }

        return false;
    }
}
