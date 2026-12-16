<?php

declare(strict_types=1);

namespace App\AI\Provider\Anthropic;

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
    /** Characters that would end or break a Markdown link, written as their percent codes. */
    private const LINK_SAFE = ['(' => '%28', ')' => '%29', '[' => '%5B', ']' => '%5D', '<' => '%3C', '>' => '%3E', '"' => '%22', '`' => '%60', '\\' => '%5C', ' ' => '%20'];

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

    /** A Markdown link to a page, with a text the address cannot break out of. */
    public static function link(string $site, string $url): string
    {
        return '['.$site.']('.strtr($url, self::LINK_SAFE).')';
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

    /** The site of a web address, without `www.`; null for anything that is not a plain web address. */
    public static function host(string $url): ?string
    {
        if (1 !== preg_match('~^https?://~i', $url) || 1 === preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return null;
        }
        $host = parse_url($url, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            return null;
        }
        $host = strtolower($host);
        // The host becomes the link's text: only a plain host name, nothing that Markdown reads.
        if (1 !== preg_match('/^[\p{L}\p{N}](?:[\p{L}\p{N}.\-]*[\p{L}\p{N}])?$/u', $host)) {
            return null;
        }

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
