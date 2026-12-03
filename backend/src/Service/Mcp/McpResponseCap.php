<?php

declare(strict_types=1);

namespace App\Service\Mcp;

/**
 * The largest response body {@see McpClient} reads, by operation.
 *
 * A tool result keeps room for the result a view gets and for audio, image
 * and file blocks; `resources/read` for a view, a resource a view reads, or
 * such a block. Both allow for base64 and JSON (4/3) and 64 KiB of
 * envelope, so no setting permits a payload the transport then refuses.
 * Every other operation keeps 512 KiB.
 */
final readonly class McpResponseCap
{
    public const DEFAULT_BYTES = 524_288;

    public const DEFAULT_MAX_HTML_KB = 2048;
    public const DEFAULT_MAX_RESOURCE_KB = 8192;
    public const DEFAULT_MAX_RESULT_KB = 1024;
    public const DEFAULT_MAX_MEDIA_MB = 25;

    private const ENVELOPE_BYTES = 65_536;

    public function __construct(
        private int $maxHtmlKb = self::DEFAULT_MAX_HTML_KB,
        private int $maxResourceKb = self::DEFAULT_MAX_RESOURCE_KB,
        private int $maxResultKb = self::DEFAULT_MAX_RESULT_KB,
        private int $maxMediaMb = self::DEFAULT_MAX_MEDIA_MB,
    ) {
    }

    public function bytesFor(string $method): int
    {
        $payloadKb = match ($method) {
            'tools/call' => $this->maxResultKb + $this->maxMediaMb * 1024,
            'resources/read' => max($this->maxHtmlKb, $this->maxResourceKb, $this->maxMediaMb * 1024),
            default => null,
        };

        return null === $payloadKb ? self::DEFAULT_BYTES : (int) ceil($payloadKb * 1024 * 4 / 3) + self::ENVELOPE_BYTES;
    }

    /** The largest view HTML, decoded. */
    public function htmlBytes(): int
    {
        return $this->maxHtmlKb * 1024;
    }
}
