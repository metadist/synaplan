<?php

declare(strict_types=1);

namespace App\Service\Tool\Custom;

/**
 * The headers of a custom tool request as a map of names to values.
 *
 * A spec is saved with `headers` as a map. A spec saved over the API before
 * lists were refused may hold lines instead, `["X-Tenant: acme"]`. The HTTP
 * client reads an entry without a name as such a line, so the request has
 * always carried that header. Read here the same way, the preview on the
 * "Try" result and on an approval names the header that is sent, its value is
 * masked by its real name, and the JSON is an object and never a list.
 *
 * The map holds what the HTTP client sent for the same entries, one entry
 * per header, whatever the case of its name. The client's rule
 * (`HttpClientTrait::normalizeHeaders()`): a line adds a value to the lines
 * of the same header before it, and anything else replaces what the header
 * had. So of a line and a named entry for one header, the later one is sent
 * alone. Lines that add up are joined into one value, which means the same
 * as the two field lines: with a comma (RFC 9110, section 5.3), and the
 * pairs of `Cookie` with a semicolon (RFC 9113, section 8.2.3).
 */
final class HeaderMap
{
    /**
     * @param (\Closure(string): string)|null $render fills the templates of a stored spec. A line is filled as a
     *                                                whole before it is read, as the request has always sent it:
     *                                                its name may come from a template. Of a named header only
     *                                                the value is filled.
     *
     * @return array<string, string>
     */
    public static function of(mixed $headers, ?\Closure $render = null): array
    {
        // An approval that was just created still holds the object it was given.
        if ($headers instanceof \stdClass) {
            $headers = get_object_vars($headers);
        }
        if (!is_array($headers)) {
            return [];
        }
        $map = [];
        // By lower-case name: the name a header has in the map, and whether its last entry was a line.
        $known = [];
        foreach ($headers as $name => $value) {
            $isLine = is_int($name);
            if ($isLine) {
                // A line: "Name: value". Without a colon it names no header and cannot be sent.
                $line = is_string($value) ? (null === $render ? $value : $render($value)) : '';
                if (!str_contains($line, ':')) {
                    continue;
                }
                [$name, $text] = explode(':', $line, 2);
                $text = ltrim($text);
            } else {
                $text = is_scalar($value) ? (string) $value : '';
                $text = null === $render ? $text : $render($text);
            }
            $name = trim($name);
            if ('' === $name) {
                continue;
            }
            $lower = strtolower($name);
            [$written, $wasLine] = $known[$lower] ?? [null, false];
            if ($isLine && $wasLine && null !== $written) {
                $map[$written] .= ('cookie' === $lower ? '; ' : ', ').$text;
                continue;
            }
            if (null !== $written) {
                unset($map[$written]);
            }
            $map[$name] = $text;
            $known[$lower] = [$name, $isLine];
        }

        return $map;
    }

    /**
     * Stored header lines as the map a spec is saved with, for a spec that
     * is written again: into a bundle, or from a bundle into another
     * installation. Null when a line cannot be an entry of a map: it has no
     * colon, or a template is part of its name, which only a request fills.
     *
     * @param list<mixed> $lines
     *
     * @return array<string, string>|null
     */
    public static function savable(array $lines): ?array
    {
        foreach ($lines as $line) {
            $name = is_string($line) ? strstr($line, ':', true) : false;
            if (false === $name || '' === trim($name) || str_contains($name, '{{')) {
                return null;
            }
        }

        return self::of($lines);
    }
}
