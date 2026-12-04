<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Service\Mcp\Apps\McpUiResourceParser;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpResponseCap;
use PHPUnit\Framework\TestCase;

/**
 * The response cap follows the operation, and no setting permits a payload
 * the transport then refuses, however the server escapes its JSON: PHP
 * writes `/` as `\/`, Go writes `<` as `<`.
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

    public function testTheDefaultsCountTheWorstEscaping(): void
    {
        $cap = new McpResponseCap();
        $media = 2 * 4 * (int) ceil(25 * 1024 * 1024 / 3);

        self::assertSame(1024 * 1024 * 6 + $media + 65_536, $cap->bytesFor('tools/call'));
        self::assertSame($media + 65_536, $cap->bytesFor('resources/read'));
        self::assertSame(2048 * 1024, $cap->htmlBytes());
    }

    public function testA25MiBFileWithEveryCharacterEscapedFitsAResourceRead(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 64, maxResourceKb: 256, maxResultKb: 64, maxMediaMb: 25);
        // 0xFF bytes encode as "/" only, which PHP escapes as "\/".
        $body = self::read(['uri' => 'file://a', 'mimeType' => 'application/octet-stream', 'blob' => base64_encode(str_repeat("\xFF", 25 * 1024 * 1024))]);

        self::assertLessThanOrEqual($cap->bytesFor('resources/read'), strlen($body));
    }

    public function testA4096KiBTextViewWrittenByGoFitsAndOneByteMoreIsRefused(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 4096, maxResourceKb: 256, maxResultKb: 64, maxMediaMb: 1);
        $html = str_repeat('<', 4096 * 1024);
        $item = ['uri' => 'ui://a/view', 'mimeType' => McpUiResourceParser::MIME_TYPE, 'text' => $html];

        self::assertLessThanOrEqual($cap->bytesFor('resources/read'), strlen(self::read($item, \JSON_HEX_TAG)));
        $view = (new McpUiResourceParser())->parse('ui://a/view', [$item], $cap->htmlBytes());
        self::assertSame(hash('sha256', $html), $view->sha256);

        $this->expectException(McpClientException::class);
        (new McpUiResourceParser())->parse('ui://a/view', [['text' => $html.'<'] + $item], $cap->htmlBytes());
    }

    public function testA4096KiBBlobViewPasses(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 4096, maxResourceKb: 256, maxResultKb: 64, maxMediaMb: 1);
        $html = str_repeat('v', 4096 * 1024);
        $item = ['uri' => 'ui://a/view', 'mimeType' => McpUiResourceParser::MIME_TYPE, 'blob' => base64_encode($html)];

        self::assertLessThanOrEqual($cap->bytesFor('resources/read'), strlen(self::read($item)));
        self::assertSame($html, (new McpUiResourceParser())->parse('ui://a/view', [$item], $cap->htmlBytes())->html);
    }

    public function testA3MiBAudioBlockAndAFullResultFitAToolCall(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 64, maxResourceKb: 256, maxResultKb: 64, maxMediaMb: 3);
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => [
            ['type' => 'text', 'text' => str_repeat("\x01", 64 * 1024)],
            ['type' => 'audio', 'mimeType' => 'audio/mpeg', 'data' => base64_encode(str_repeat("\xFF", 3 * 1024 * 1024))],
        ]]]);

        self::assertLessThanOrEqual($cap->bytesFor('tools/call'), strlen($body));
    }

    public function testA37MBResourceFitsAResourceRead(): void
    {
        $cap = new McpResponseCap(maxHtmlKb: 64, maxResourceKb: (int) ceil(3_700_000 / 1024), maxResultKb: 64, maxMediaMb: 1);
        $body = self::read(['uri' => 'ui://grafana/viz-renderer.js', 'mimeType' => 'text/javascript', 'blob' => base64_encode(str_repeat("\xFF", 3_700_000))]);

        self::assertLessThanOrEqual($cap->bytesFor('resources/read'), strlen($body));
    }

    public function testTheStructureBudgetLeavesRoomForTheViewsResult(): void
    {
        self::assertSame(1024 * 1024 + 65_536, (new McpResponseCap())->structureBytesFor('tools/call'));
        self::assertSame(524_288, (new McpResponseCap(maxResultKb: 64))->structureBytesFor('tools/call'));
        self::assertSame(524_288, (new McpResponseCap())->structureBytesFor('resources/read'));
        self::assertSame(524_288, (new McpResponseCap())->structureBytesFor('tools/list'));
    }

    public function testOnlyTheJsonOutsideStringsCounts(): void
    {
        // Inside the string: braces, commas, an escaped quote and an escaped
        // backslash right before the closing quote.
        $json = '{"a":"'.str_repeat('{,[\\"x', 1000).'\\\\"}';
        self::assertIsArray(json_decode($json, true));

        // Outside: { : } and two literals with two quotes each.
        self::assertTrue(McpResponseCap::structureWithin($json, 7));
        self::assertFalse(McpResponseCap::structureWithin($json, 6));
    }

    public function testManyTinyValuesExceedTheStructureBudget(): void
    {
        $json = '{"content":['.rtrim(str_repeat('{"type":"text","text":""},', 1000), ',').']}';

        self::assertTrue(McpResponseCap::structureWithin($json, strlen($json)));
        self::assertFalse(McpResponseCap::structureWithin($json, 4096));
    }

    public function testResultTextCountsKeysAndValuesButNotMedia(): void
    {
        $result = [
            'content' => [
                ['type' => 'text', 'text' => 'abc'],
                ['type' => 'audio', 'mimeType' => 'audio/mpeg', 'data' => str_repeat('A', 1000)],
                ['type' => 'resource', 'resource' => ['uri' => 'u', 'blob' => str_repeat('B', 1000)]],
            ],
            'structuredContent' => ['rows' => [['label' => 'xy', 'n' => 3]]],
        ];
        $strings = ['content', 'type', 'text', 'text', 'abc', 'type', 'audio', 'mimeType', 'audio/mpeg', 'data', 'type', 'resource', 'resource', 'uri', 'u', 'blob', 'structuredContent', 'rows', 'label', 'xy', 'n'];

        self::assertSame(strlen(implode('', $strings)), McpResponseCap::resultTextBytes($result));
    }

    /**
     * A `resources/read` answer with PHP's default escaping and $flags.
     *
     * @param array<string, string> $item
     */
    private static function read(array $item, int $flags = 0): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['contents' => [$item]]], $flags);
    }
}
