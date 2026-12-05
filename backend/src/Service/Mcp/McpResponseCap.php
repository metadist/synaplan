<?php

declare(strict_types=1);

namespace App\Service\Mcp;

/**
 * The largest response body {@see McpClient} reads, by operation.
 *
 * A tool result keeps room for the result a view gets and for audio, image
 * and file blocks; `resources/read` for a view, a resource a view reads, or
 * such a block. Each payload is counted as JSON may write it at worst: text
 * at six bytes a byte (`\u00XX`), base64 at 8/3 (four characters for three
 * bytes, each written as at most two, `\/`), plus 64 KiB of envelope. So no
 * setting permits a payload the transport then refuses. Every other
 * operation keeps 512 KiB.
 *
 * Only long strings may use that room. The JSON around them (everything
 * outside string literals, and their quotes) stays within
 * {@see structureBytesFor()}: 512 KiB as before, and for a tool result the
 * result a view gets. A million tiny values would otherwise decode into
 * more PHP arrays than a worker has memory for. And of a decoded tool
 * result only media may be large: everything else stays within
 * {@see resultBytes()} ({@see resultTextBytes()}), because callers decode
 * a result's text as JSON once more.
 */
final readonly class McpResponseCap
{
    public const DEFAULT_BYTES = 524_288;

    public const DEFAULT_MAX_HTML_KB = 2048;
    public const DEFAULT_MAX_RESOURCE_KB = 8192;
    public const DEFAULT_MAX_RESULT_KB = 1024;
    public const DEFAULT_MAX_MEDIA_MB = 25;

    private const ENVELOPE_BYTES = 65_536;

    /** JSON's longest escape of one byte of text. */
    private const TEXT_WIRE_FACTOR = 6;

    public function __construct(
        private int $maxHtmlKb = self::DEFAULT_MAX_HTML_KB,
        private int $maxResourceKb = self::DEFAULT_MAX_RESOURCE_KB,
        private int $maxResultKb = self::DEFAULT_MAX_RESULT_KB,
        private int $maxMediaMb = self::DEFAULT_MAX_MEDIA_MB,
    ) {
    }

    public function bytesFor(string $method): int
    {
        $wire = match ($method) {
            'tools/call' => self::text($this->maxResultKb) + self::base64($this->maxMediaMb * 1024),
            'resources/read' => max(self::text($this->maxHtmlKb), self::text($this->maxResourceKb), self::base64($this->maxMediaMb * 1024)),
            default => null,
        };

        return null === $wire ? self::DEFAULT_BYTES : $wire + self::ENVELOPE_BYTES;
    }

    /** The most JSON outside string literals a response of $method may have. */
    public function structureBytesFor(string $method): int
    {
        return 'tools/call' === $method
            ? max(self::DEFAULT_BYTES, $this->maxResultKb * 1024 + self::ENVELOPE_BYTES)
            : self::DEFAULT_BYTES;
    }

    /**
     * True when $json has at most $limit bytes outside its string literals,
     * counting each literal's quotes. Jumps over string contents, so a few
     * long strings cost little.
     */
    public static function structureWithin(string $json, int $limit): bool
    {
        $length = strlen($json);
        if ($length <= $limit) {
            return true;
        }
        $structure = 0;
        $at = 0;
        while ($at < $length) {
            $plain = strcspn($json, '"', $at);
            $structure += $plain + ($at + $plain < $length ? 2 : 0);
            if ($structure > $limit) {
                return false;
            }
            $at += $plain + 1;
            while ($at < $length) {
                $at += strcspn($json, '"\\', $at);
                if ($at >= $length || '"' === $json[$at]) {
                    break;
                }
                $at += 2;
            }
            ++$at;
        }

        return true;
    }

    /** The most a decoded tool result may hold besides media. */
    public function resultBytes(): int
    {
        return $this->maxResultKb * 1024;
    }

    /**
     * The bytes of the strings in a decoded `tools/call` result, property
     * names included, without the base64 of image and audio blocks and of
     * embedded resource blobs.
     *
     * @param array<string, mixed> $result
     */
    public static function resultTextBytes(array $result): int
    {
        $bytes = self::stringBytes($result);
        foreach ((array) ($result['content'] ?? []) as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? null;
            if (in_array($type, ['image', 'audio'], true) && is_string($block['data'] ?? null)) {
                $bytes -= strlen($block['data']);
            }
            $resource = $block['resource'] ?? null;
            if ('resource' === $type && is_array($resource) && is_string($resource['blob'] ?? null)) {
                $bytes -= strlen($resource['blob']);
            }
        }

        return $bytes;
    }

    /**
     * Every string in $value, keys at every level included. JSON nests at
     * most 512 levels deep, so the recursion is bounded.
     */
    private static function stringBytes(mixed $value): int
    {
        if (is_string($value)) {
            return strlen($value);
        }
        if (!is_array($value)) {
            return 0;
        }
        $bytes = 0;
        foreach ($value as $key => $item) {
            $bytes += (is_string($key) ? strlen($key) : 0) + self::stringBytes($item);
        }

        return $bytes;
    }

    /** The largest view HTML, decoded. */
    public function htmlBytes(): int
    {
        return $this->maxHtmlKb * 1024;
    }

    /** Text of $kb KiB as JSON may write it. */
    private static function text(int $kb): int
    {
        return $kb * 1024 * self::TEXT_WIRE_FACTOR;
    }

    /** Bytes of $kb KiB as a base64 string in JSON. */
    private static function base64(int $kb): int
    {
        return 2 * 4 * (int) ceil($kb * 1024 / 3);
    }
}
