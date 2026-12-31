<?php

declare(strict_types=1);

namespace App\Service\Research;

/**
 * The part of a web page that holds its content, found by the marks a page
 * puts on it. The end of that part is counted, tag by tag, so it is not cut at
 * the first closing tag of a box inside it. The page is walked once and never
 * built up as a tree: a small page can be written so that its tree fills the
 * memory.
 */
final class HtmlLandmark
{
    /**
     * A tag that can hold the content, or the start of something that is not
     * markup. A ">" inside a quoted value does not end the tag, but a quote
     * the page forgot to close does not swallow the tags behind it.
     */
    private const TOKEN = '~<!--(?!-?>)|<(/?)(main|article|div|section|script)(?=[\s/>])((?:[^>=]++|=\s*+(?:"[^"<]*+"|\'[^\'<]*+\')?+)*+)~i';
    private const ATTRIBUTE = '~([^\s=/"\'>]+)\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~';
    /** A landmark is named early in its tag. The rest can be megabytes of data. */
    private const ATTRIBUTES_READ = 4096;
    private const COMMENT_END = '~--!?>~';
    private const SCRIPT_END = '~</script~i';
    private const IDS = ['content', 'main', 'primary'];
    private const CLASSES = ['entry-content', 'post-content', 'page-content', 'site-content', 'main-content', 'article-content', 'wp-block-post-content'];

    private const KIND_MAIN = 0;
    private const KIND_ARTICLE = 1;
    private const KIND_ID = 2;
    private const KIND_CLASS = 3;

    private function __construct()
    {
    }

    /**
     * The HTML inside the page's clearest landmark, or an empty string. Several
     * of one kind side by side, such as a row of teaser cards, do not say which
     * one is the content, so that kind does not count.
     */
    public static function inner(string $html): string
    {
        $length = strlen($html);
        $open = [];
        $found = [];
        $endless = [];
        $offset = 0;
        while (1 === preg_match(self::TOKEN, $html, $tag, \PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $tag[0][1] + strlen($tag[0][0]);
            $name = strtolower($tag[2][0] ?? '');
            $end = self::endOfNonMarkup($name, $tag);
            if (null !== $end) {
                // Looked for once: a page can open thousands and close none.
                if (!isset($endless[$end]) && 1 === preg_match($end, $html, $match, \PREG_OFFSET_CAPTURE, $offset)) {
                    $offset = $match[0][1] + strlen($match[0][0]);
                } else {
                    $endless[$end] = true;
                }
                continue;
            }
            if ('script' === $name) {
                continue;
            }
            $closes = '/' === $tag[1][0];
            foreach ($open as $kind => $region) {
                if ($region['tag'] !== $name) {
                    continue;
                }
                $open[$kind]['depth'] += $closes ? -1 : 1;
                if (0 === $open[$kind]['depth']) {
                    $found[$kind]['end'] ??= $tag[0][1];
                    unset($open[$kind]);
                }
            }
            if ($closes) {
                continue;
            }
            foreach (self::kinds($name, $tag[3][0]) as $kind) {
                if (isset($open[$kind])) {
                    continue;
                }
                $open[$kind] = ['tag' => $name, 'depth' => 1];
                $found[$kind] = isset($found[$kind])
                    ? ['several' => true] + $found[$kind]
                    : ['several' => false, 'start' => $offset + 1];
            }
        }
        ksort($found);
        foreach ($found as $region) {
            if (!$region['several']) {
                return substr($html, $region['start'], ($region['end'] ?? $length) - $region['start']);
            }
        }

        return '';
    }

    /**
     * The pattern that ends a script or a comment, or null when the tag is
     * markup. "<script src=…/>" is closed the way XHTML closes it.
     *
     * @param array<int, array{0: string, 1: int}> $tag
     */
    private static function endOfNonMarkup(string $name, array $tag): ?string
    {
        if ('' === $name) {
            return self::COMMENT_END;
        }

        return 'script' === $name && '' === $tag[1][0] && !str_ends_with($tag[3][0], '/') ? self::SCRIPT_END : null;
    }

    /**
     * @return list<int>
     */
    private static function kinds(string $name, string $attributes): array
    {
        preg_match_all(self::ATTRIBUTE, substr($attributes, 0, self::ATTRIBUTES_READ), $match);
        $values = array_change_key_case(array_combine($match[1], $match[2]));
        $kinds = [];
        if ('main' === $name || 'main' === strtolower(trim($values['role'] ?? ''))) {
            $kinds[] = self::KIND_MAIN;
        }
        if ('article' === $name) {
            $kinds[] = self::KIND_ARTICLE;
        }
        if (in_array($name, ['div', 'section'], true)) {
            if (in_array(strtolower(trim($values['id'] ?? '')), self::IDS, true)) {
                $kinds[] = self::KIND_ID;
            }
            // Whole class names: page builders call every column `h-column__content`.
            if ([] !== array_intersect(preg_split('/\s+/', strtolower($values['class'] ?? '')) ?: [], self::CLASSES)) {
                $kinds[] = self::KIND_CLASS;
            }
        }

        return $kinds;
    }
}
