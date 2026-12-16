<?php

declare(strict_types=1);

namespace App\AI\Stream;

/**
 * The link Synaplan writes for a page an answer cites: the page's site as
 * the text, its address as the target. Only a plain web address becomes a
 * link, and neither part can break out of the Markdown link.
 */
final class CitationLink
{
    /** Characters that would end or break a Markdown link, written as their percent codes. */
    private const LINK_SAFE = ['(' => '%28', ')' => '%29', '[' => '%5B', ']' => '%5D', '<' => '%3C', '>' => '%3E', '"' => '%22', '`' => '%60', '\\' => '%5C', ' ' => '%20'];

    /** A Markdown link to a page, with a text the address cannot break out of. */
    public static function markdown(string $site, string $url): string
    {
        return '['.$site.']('.self::target($url).')';
    }

    /** The address as it stands inside the link's parentheses. */
    public static function target(string $url): string
    {
        return strtr($url, self::LINK_SAFE);
    }

    /** The site of a web address, without `www.`; null for anything that is not a plain web address. */
    public static function site(string $url): ?string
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
