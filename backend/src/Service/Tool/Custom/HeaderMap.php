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
 */
final class HeaderMap
{
    /**
     * @return array<string, string>
     */
    public static function of(mixed $headers): array
    {
        // An approval that was just created still holds the object it was given.
        if ($headers instanceof \stdClass) {
            $headers = get_object_vars($headers);
        }
        if (!is_array($headers)) {
            return [];
        }
        $map = [];
        foreach ($headers as $name => $value) {
            if (is_int($name)) {
                // A line: "Name: value". Without a colon it names no header and cannot be sent.
                if (!is_string($value) || !str_contains($value, ':')) {
                    continue;
                }
                [$name, $value] = explode(':', $value, 2);
                $value = ltrim($value);
            }
            $name = trim((string) $name);
            if ('' === $name) {
                continue;
            }
            $map[$name] = is_scalar($value) ? (string) $value : '';
        }

        return $map;
    }
}
