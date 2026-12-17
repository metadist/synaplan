<?php

declare(strict_types=1);

namespace App\AI\Provider\Anthropic;

use App\AI\Stream\AnthropicCitedText;

/**
 * Claude's citations of `search_result` blocks, as links in the answer.
 *
 * A tool result may carry `search_result` blocks instead of plain text: the
 * loop sends web pages that way to Claude, which then returns the answer's
 * text blocks with the pages each one cites. Every cited page becomes a
 * Markdown link after the text that cites it, in the stream and in the
 * stored answer alike, so the person sees the source next to the claim and
 * the check before delivery finds it like a link the model wrote.
 */
final class AnthropicCitations
{
    /**
     * A tool result's content in the form Claude reads: a list of
     * `search_result` blocks as it is, anything else as text. Claude takes
     * search results in a tool result only with no other block beside them.
     */
    public static function toolResultContent(mixed $content): string|array
    {
        if (\is_string($content)) {
            return $content;
        }
        if (self::isBlockList($content)) {
            return $content;
        }

        return json_encode($content, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: '';
    }

    /**
     * A text block of an answer as Claude returned it whole, followed by the
     * links to the pages it cites ({@see AnthropicCitedText}).
     *
     * @param array<mixed> $block
     *
     * @param-out AnthropicCitedText $answer
     */
    public static function textWithLinks(array $block, ?AnthropicCitedText &$answer): string
    {
        $answer ??= new AnthropicCitedText();
        $text = \is_string($block['text'] ?? null) ? $block['text'] : '';

        return $answer->text($text).$answer->blockEnd($block['citations'] ?? null);
    }

    private static function isBlockList(mixed $content): bool
    {
        if (!\is_array($content) || [] === $content || !array_is_list($content)) {
            return false;
        }
        foreach ($content as $block) {
            if (!\is_array($block) || 'search_result' !== ($block['type'] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
