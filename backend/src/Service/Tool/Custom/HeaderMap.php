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
 * Two lines may name the same header. The HTTP client sent both, and a map
 * has one entry per name, so their values are joined with a comma: one such
 * field line means the same as the two (RFC 9110, section 5.3).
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
        // The name each line header was first written with, by its lower-case form.
        $fromLines = [];
        foreach ($headers as $name => $value) {
            if (!is_int($name)) {
                $name = trim($name);
                if ('' !== $name) {
                    $text = is_scalar($value) ? (string) $value : '';
                    $map[$name] = null === $render ? $text : $render($text);
                }
                continue;
            }
            // A line: "Name: value". Without a colon it names no header and cannot be sent.
            $line = is_string($value) ? (null === $render ? $value : $render($value)) : '';
            if (!str_contains($line, ':')) {
                continue;
            }
            [$name, $text] = explode(':', $line, 2);
            $name = trim($name);
            if ('' === $name) {
                continue;
            }
            $text = ltrim($text);
            $first = $fromLines[strtolower($name)] ?? null;
            if (null !== $first && isset($map[$first])) {
                $map[$first] .= ', '.$text;
                continue;
            }
            $fromLines[strtolower($name)] = $name;
            $map[$name] = $text;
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
