<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Processing;

use App\Entity\Message;
use App\Service\Mcp\ConfluenceLinkedPageRead;
use App\Service\Mcp\ConfluenceLinkedPageReader;
use App\Service\Mcp\NotionLinkedPageRead;
use App\Service\Mcp\NotionLinkedPageReader;
use App\Service\Message\Processing\LinkedContentReader;
use App\Service\Message\Processing\TurnStatus;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Research\UrlContentService;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A pasted Confluence, Jira or Notion link is read through a connection only
 * while "Read from connected tools" (`MULTITASK.MCP_FETCH_ENABLED`) is on for
 * the person writing, as every other read from a connection.
 */
final class LinkedContentReaderReadSwitchTest extends TestCase
{
    private const CONFLUENCE = 'https://acme.atlassian.net/wiki/spaces/OPS/pages/424242/Runbook';
    private const NOTION = 'https://www.notion.so/Roadmap-abc123';
    private const PERSON = 42;

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAPastedLinkIsReadThroughAConnectionOnlyWhileReadIsOn(bool $readOn): void
    {
        $asked = [];
        $routing = $this->createMock(MultitaskRoutingConfig::class);
        $routing->expects(self::once())->method('isFeatureEnabled')->willReturnCallback(static function (string $setting, ?int $userId, bool $default) use (&$asked, $readOn): bool {
            $asked[] = [$setting, $userId, $default];

            return $readOn;
        });

        $confluence = $this->createMock(ConfluenceLinkedPageReader::class);
        $confluence->expects($readOn ? self::once() : self::never())->method('read')
            ->with([self::CONFLUENCE, self::NOTION], self::PERSON)
            ->willReturn(new ConfluenceLinkedPageRead([['url' => self::CONFLUENCE, 'success' => true, 'serverName' => 'Atlassian', 'text' => 'The runbook.']]));

        // Notion links are claimed either way, so they never fall through to
        // the public sign-in page; the connection is used only while Read is on.
        $notion = $this->createMock(NotionLinkedPageReader::class);
        $notion->expects(self::once())->method('read')
            ->with([self::CONFLUENCE, self::NOTION], self::PERSON, self::anything(), self::anything(), $readOn)
            ->willReturn(new NotionLinkedPageRead([]));

        $urls = $this->createStub(UrlContentService::class);
        $urls->method('extractUrls')->willReturn([self::CONFLUENCE, self::NOTION]);
        $reader = new LinkedContentReader($urls, new NullLogger(), $routing, null, $confluence, null, $notion);

        $classification = $reader->read(
            (new Message())->setUserId(self::PERSON)->setText('Compare '.self::CONFLUENCE.' with '.self::NOTION),
            ['tool_mcp' => true],
            [],
            new TurnStatus(null, new NullLogger()),
            widgetTurn: false,
        );

        self::assertSame([[MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, self::PERSON, false]], $asked);
        // Off, the Confluence link is left to the public reader like any other link.
        self::assertSame($readOn ? [self::CONFLUENCE] : null, $classification['confluence_mcp_urls'] ?? null);
    }
}
