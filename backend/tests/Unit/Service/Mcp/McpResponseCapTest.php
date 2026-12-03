<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Service\Mcp\Apps\McpUiResourceParser;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpResponseCap;
use PHPUnit\Framework\TestCase;

/**
 * The response cap follows the operation, and no setting permits a payload
 * the transport then refuses.
 */
final class McpResponseCapTest extends TestCase
{
    public function testEveryOtherOperationKeeps512KiB(): void
    {
        $cap = new McpResponseCap();

        self::assertSame(524_288, $cap->bytesFor('tools/list'));
        self::assertSame(524_288, $cap->bytesFor('resources/list'));
        self::assertSame(524_288, $cap->bytesFor('initialize'));
    }

    public function testTheDefaultsAllowForBase64AndTheEnvelope(): void
    {
        $cap = new McpResponseCap();

        self::assertSame((int) ceil((1024 + 25 * 1024) * 1024 * 4 / 3) + 65_536, $cap->bytesFor('tools/call'));
        self::assertSame((int) ceil(25 * 1024 * 1024 * 4 / 3) + 65_536, $cap->bytesFor('resources/read'));
        self::assertSame(2048 * 1024, $cap->htmlBytes());
    }

    public function testA4096KiBViewPassesAsABlobAndOneByteMoreIsRefused(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 4096, maxResourceKb: 256, maxResultKb: 64, maxMediaMb: 1);
        $html = str_repeat('v', 4096 * 1024);

        self::assertLessThanOrEqual($cap->bytesFor('resources/read'), strlen(self::read($html)));
        $view = (new McpUiResourceParser())->parse('ui://a/view', [self::blob($html)], $cap->htmlBytes());
        self::assertSame(hash('sha256', $html), $view->sha256);

        $this->expectException(McpClientException::class);
        (new McpUiResourceParser())->parse('ui://a/view', [self::blob($html.'v')], $cap->htmlBytes());
    }

    public function testA3MiBAudioBlockFitsAToolResult(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 64, maxResourceKb: 256, maxResultKb: 64, maxMediaMb: 3);
        $audio = base64_encode(random_bytes(3 * 1024 * 1024));
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => [
            ['type' => 'text', 'text' => str_repeat('t', 64 * 1024)],
            ['type' => 'audio', 'mimeType' => 'audio/mpeg', 'data' => $audio],
        ]]], \JSON_UNESCAPED_SLASHES);

        self::assertLessThanOrEqual($cap->bytesFor('tools/call'), strlen($body));
    }

    public function testA37MBResourceFitsAResourceRead(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 64, maxResourceKb: (int) ceil(3_700_000 / 1024), maxResultKb: 64, maxMediaMb: 1);
        $script = base64_encode(random_bytes(3_700_000));
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['contents' => [
            ['uri' => 'ui://grafana/viz-renderer.js', 'mimeType' => 'text/javascript', 'blob' => $script],
        ]]], \JSON_UNESCAPED_SLASHES);

        self::assertLessThanOrEqual($cap->bytesFor('resources/read'), strlen($body));
    }

    /**
     * @return array{uri: string, mimeType: string, blob: string}
     */
    private static function blob(string $html): array
    {
        return ['uri' => 'ui://a/view', 'mimeType' => McpUiResourceParser::MIME_TYPE, 'blob' => base64_encode($html)];
    }

    private static function read(string $html): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['contents' => [self::blob($html)]]], \JSON_UNESCAPED_SLASHES);
    }
}
