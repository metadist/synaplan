<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp\Apps;

use App\Service\Mcp\Apps\McpUiResourceParser;
use App\Service\Mcp\McpClientException;
use PHPUnit\Framework\TestCase;

final class McpUiResourceParserTest extends TestCase
{
    private McpUiResourceParser $parser;

    protected function setUp(): void
    {
        $this->parser = new McpUiResourceParser();
    }

    public function testTheFirstViewItemIsReadWithWhatItAsks(): void
    {
        $view = $this->parser->parse('ui://opencloud/shares', [
            ['uri' => 'ui://opencloud/shares', 'mimeType' => 'text/plain', 'text' => 'not a view'],
            ['uri' => 'ui://opencloud/shares', 'mimeType' => 'text/html;profile=mcp-app', 'text' => '<p>shares</p>', '_meta' => ['ui' => [
                'csp' => [
                    'connectDomains' => ['https://cloud.example.org', ' https://cloud.example.org ', '', 42],
                    'resourceDomains' => ['https://cdn.example.org'],
                ],
                'permissions' => ['clipboardWrite' => new \stdClass(), 'teleport' => []],
                'domain' => 'opencloud.example.org',
                'prefersBorder' => true,
            ]]],
            ['uri' => 'ui://opencloud/shares', 'mimeType' => 'text/html;profile=mcp-app', 'text' => '<p>second</p>'],
        ], 1024);

        self::assertSame('<p>shares</p>', $view->html);
        self::assertSame(hash('sha256', '<p>shares</p>'), $view->sha256);
        self::assertSame(['https://cloud.example.org'], $view->csp['connectDomains']);
        self::assertSame(['https://cdn.example.org'], $view->csp['resourceDomains']);
        self::assertSame([], $view->csp['frameDomains']);
        self::assertSame([], $view->csp['baseUriDomains']);
        self::assertSame(['clipboardWrite'], $view->permissions);
        self::assertSame('opencloud.example.org', $view->domain);
        self::assertTrue($view->prefersBorder);
    }

    public function testABlobIsDecoded(): void
    {
        $view = $this->parser->parse('ui://grafana/app.html', [
            ['mimeType' => 'text/html;profile=mcp-app', 'blob' => chunk_split(base64_encode('<main>app</main>'), 8)],
        ], 1024);

        self::assertSame('<main>app</main>', $view->html);
        self::assertNull($view->domain);
        self::assertNull($view->prefersBorder);
        self::assertSame([], $view->permissions);
    }

    public function testTheListedMetaAppliesOnlyWhenTheItemHasNone(): void
    {
        $listed = ['ui' => ['permissions' => ['camera' => []], 'csp' => ['frameDomains' => ['https://player.example.org']]]];
        $bare = [['mimeType' => 'text/html;profile=mcp-app', 'text' => 'x']];
        $own = [['mimeType' => 'text/html;profile=mcp-app', 'text' => 'x', '_meta' => ['ui' => ['permissions' => ['microphone' => []]]]]];

        self::assertTrue($this->parser->needsListedMeta($bare));
        self::assertFalse($this->parser->needsListedMeta($own));
        self::assertFalse($this->parser->needsListedMeta([['mimeType' => 'text/plain', 'text' => 'x']]));
        self::assertSame(['camera'], $this->parser->parse('ui://a', $bare, 64, $listed)->permissions);
        self::assertSame(['https://player.example.org'], $this->parser->parse('ui://a', $bare, 64, $listed)->csp['frameDomains']);
        self::assertSame(['microphone'], $this->parser->parse('ui://a', $own, 64, $listed)->permissions);
    }

    public function testTheMimeTypeIsNormalized(): void
    {
        self::assertTrue(McpUiResourceParser::isViewMimeType('text/html;profile=mcp-app'));
        self::assertTrue(McpUiResourceParser::isViewMimeType('TEXT/HTML; charset=utf-8; profile="mcp-app"'));
        self::assertFalse(McpUiResourceParser::isViewMimeType('text/html'));
        self::assertFalse(McpUiResourceParser::isViewMimeType('text/plain;profile=mcp-app'));
        self::assertFalse(McpUiResourceParser::isViewMimeType(null));
    }

    public function testAViewAtTheLimitPassesAndOneByteMoreIsRefused(): void
    {
        self::assertSame(64, strlen($this->parser->parse('ui://a', [['mimeType' => McpUiResourceParser::MIME_TYPE, 'text' => str_repeat('x', 64)]], 64)->html));

        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('larger than');
        $this->parser->parse('ui://a', [['mimeType' => McpUiResourceParser::MIME_TYPE, 'text' => str_repeat('x', 65)]], 64);
    }

    public function testABlobFarOverTheLimitIsRefusedBeforeDecoding(): void
    {
        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('larger than');
        $this->parser->parse('ui://a', [['mimeType' => McpUiResourceParser::MIME_TYPE, 'blob' => str_repeat('!', 1000)]], 64);
    }

    public function testABadBlobIsAClientError(): void
    {
        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('not valid base64');
        $this->parser->parse('ui://a', [['mimeType' => McpUiResourceParser::MIME_TYPE, 'blob' => '@@@@']], 64);
    }

    public function testAResourceWithoutAViewIsAClientError(): void
    {
        $this->expectException(McpClientException::class);
        $this->expectExceptionMessage('holds no view');
        $this->parser->parse('ui://a', [['mimeType' => 'text/html', 'text' => '<p>plain page</p>']], 64);
    }
}
