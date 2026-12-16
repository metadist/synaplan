<?php

declare(strict_types=1);

namespace App\AI\Stream;

/**
 * One answer of Claude, block by block, with a link after each text block to
 * the pages it cites.
 *
 * Each block links one page per site, the first of that site it cites. A
 * page the block already links to is not linked again, nor one linked right
 * before it with no word in between, as when Claude cites one sentence in two
 * blocks. When Claude writes the same link itself right after the one added
 * here, its copy is left out: the text that follows is held back only until
 * it can no longer be that link. Only a web address becomes a link.
 */
final class AnthropicCitedText
{
    /** Characters that would end or break a Markdown link, written as their percent codes. */
    private const LINK_SAFE = ['(' => '%28', ')' => '%29', '[' => '%5B', ']' => '%5D', '<' => '%3C', '>' => '%3E', '"' => '%22', '`' => '%60', '\\' => '%5C', ' ' => '%20'];

    /** A link of the model's own that repeats one just added: its text, its address. */
    private const COPY = '/\A\s*\[[^\]\n]{1,200}\]\(([^()\s]+)\)/u';

    /** The start of a link of the model's own, cut off where the text so far ends. */
    private const COPY_START = '/\A\s*(?:\[[^\]\n]{0,200}\]?|\[[^\]\n]{1,200}\]\(([^()\s]*))?\z/u';

    /** @var list<string> the pages linked since the last word of the answer */
    private array $linked = [];

    /** The answer's text since the last links. */
    private string $since = '';

    /** The text of the block being read, as shown. */
    private string $block = '';

    /** @var list<string> the addresses just linked, as written, that the model may repeat */
    private array $repeatable = [];

    /** Text held back while it may still be a repeated link. */
    private string $held = '';

    /** The part of a text block's text to show now. */
    public function text(string $text): string
    {
        if ([] === $this->repeatable) {
            $this->block .= $text;
            $this->since .= $text;

            return $text;
        }
        $this->held .= $text;
        while (1 === preg_match(self::COPY, $this->held, $m) && \in_array($m[1], $this->repeatable, true)) {
            $this->held = substr($this->held, \strlen($m[0]));
        }
        if (1 === preg_match(self::COPY_START, $this->held, $m) && $this->mayBecomeCopy($m[1] ?? '')) {
            return '';
        }

        return $this->release();
    }

    /**
     * The end of a text block: what was held back, then the links to the
     * pages the block cites.
     *
     * @param mixed $citations the block's `citations`, or the ones streamed for it
     */
    public function blockEnd(mixed $citations): string
    {
        $out = $this->release();
        $text = $this->block;
        $this->block = '';
        $adjacent = 1 !== preg_match('/[\p{L}\p{N}]/u', $this->since);
        $links = [];
        foreach (\is_array($citations) ? $citations : [] as $citation) {
            if (!\is_array($citation) || 'search_result_location' !== ($citation['type'] ?? null)) {
                continue;
            }
            $url = \is_string($citation['source'] ?? null) ? trim($citation['source']) : '';
            $site = self::host($url);
            if (null === $site || isset($links[$site]) || str_contains($text, $url)
                || ($adjacent && \in_array($url, $this->linked, true))) {
                continue;
            }
            $links[$site] = $url;
        }
        if ([] === $links) {
            return $out;
        }
        $this->linked = $adjacent ? [...$this->linked, ...array_values($links)] : array_values($links);
        $this->since = '';
        foreach ($links as $site => $url) {
            $link = self::link($site, $url);
            $out .= ' '.$link;
            $this->repeatable[] = substr($link, \strlen($site) + 3, -1);
            $this->repeatable[] = $url;
        }

        return $out;
    }

    private function mayBecomeCopy(string $address): bool
    {
        if ('' === $address) {
            return true;
        }
        foreach ($this->repeatable as $url) {
            if (str_starts_with($url, $address)) {
                return true;
            }
        }

        return false;
    }

    private function release(): string
    {
        $out = $this->held;
        $this->held = '';
        if ('' !== trim($out)) {
            $this->repeatable = [];
        }
        $this->block .= $out;
        $this->since .= $out;

        return $out;
    }

    /** A Markdown link to a page, with a text the address cannot break out of. */
    private static function link(string $site, string $url): string
    {
        return '['.$site.']('.strtr($url, self::LINK_SAFE).')';
    }

    /** The site of a web address, without `www.`; null for anything that is not a plain web address. */
    private static function host(string $url): ?string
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
