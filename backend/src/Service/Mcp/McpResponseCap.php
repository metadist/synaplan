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
