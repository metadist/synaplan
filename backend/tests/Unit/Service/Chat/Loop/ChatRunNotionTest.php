<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Approval;
use App\Entity\File;
use App\Entity\McpServerConfig;
use App\Repository\ApprovalRepository;
use App\Repository\ConfigRepository;
use App\Service\Chat\Loop\ChatRunNotion;
use App\Service\File\ConversationFileCatalog;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\Notion\NotionActionException;
use App\Service\Mcp\Notion\NotionFileUpload;
use App\Service\Mcp\Notion\NotionGateway;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\ToolExecutionGate;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A run saves a page into the person's own Notion under a page they named
 * by link, as the connection's create-pages rule allows (§0 #187).
 */
final class ChatRunNotionTest extends TestCase
{
    use ChatRunSendHarness;

    private const TOOL = 'mcp:1:notion-create-pages';
    private const PAGE = 'https://www.notion.so/Team-Notes-0123456789abcdef0123456789abcdef';
    private const PAGE_ID = '01234567-89ab-cdef-0123-456789abcdef';

    public function testThePageIsShownAsALinkThatSurvivesTheStoredApproval(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')->with(
            self::callback(static fn ($d): bool => self::TOOL === $d->name),
            self::callback(static function (ToolInvocation $i): bool {
                // What the card stores is redacted; the page must still be there afterwards.
                $stored = (new ApprovalArgsRedactor())->redact($i->arguments);

                return self::PAGE_ID === NotionGateway::pageId((string) $stored['page']) && 'Plan' === $stored['title'];
            }),
        )->willReturn(new ToolOutcome(ToolOutcomeKind::NeedsApproval, '', 91));

        $result = $this->tool(invoker: $invoker)->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'The plan for June.']);

        self::assertSame(91, $result->approvalId);
    }

    public function testAnApprovedPageIsCreatedUnderTheApprovedPageWithItsFiles(): void
    {
        $notion = $this->createMock(NotionGateway::class);
        $notion->method('writable')->willReturn($this->createStub(McpServerConfig::class));
        $notion->method('descriptorName')->willReturn(self::TOOL);
        $notion->expects(self::once())->method('call')->with(
            self::anything(),
            'create-pages',
            ['parent' => ['page_id' => self::PAGE_ID], 'pages' => [['properties' => ['title' => 'Plan'], 'content' => "Approved text.\n\n<file src=\"x\">"]]],
        )->willReturn(['pages' => [['url' => 'https://www.notion.so/Plan-ffffffffffffffffffffffffffffffff']]]);
        $upload = $this->createMock(NotionFileUpload::class);
        $upload->expects(self::once())->method('upload')->with(self::anything(), '/up/concept.docx', 'Concept.docx')->willReturn('<file src="x">');
        $approvals = $this->approved(self::TOOL, ['page' => NotionGateway::pageUrl(self::PAGE_ID), 'title' => 'Plan', 'content' => 'Approved text.', 'files' => 'Concept.docx', 'file_ids' => [55]]);

        $result = $this->tool(notion: $notion, upload: $upload, approvals: $approvals)
            ->run($this->scope(), $this->state(), ['page' => 'https://www.notion.so/ffffffffffffffffffffffffffffffff', 'title' => 'Other', 'content' => 'Other'], 91);

        self::assertFalse($result->failed);
        self::assertSame('Saved the new Notion page "Plan" with 1 file(s): https://www.notion.so/Plan-ffffffffffffffffffffffffffffffff', $result->text);
        self::assertSame("Done.\nhttps://www.notion.so/Plan-ffffffffffffffffffffffffffffffff", $result->shown);
    }

    public function testANotionErrorIsReportedAsFailed(): void
    {
        $notion = $this->createMock(NotionGateway::class);
        $notion->method('writable')->willReturn($this->createStub(McpServerConfig::class));
        $notion->method('descriptorName')->willReturn(self::TOOL);
        $notion->expects(self::once())->method('call')->willThrowException(new NotionActionException('no access to this page'));

        $result = $this->tool(notion: $notion)->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'x']);

        self::assertTrue($result->failed);
        self::assertStringStartsWith('Notion did not create the page: no access to this page.', $result->text);
        self::assertSame("That did not work.\nReason: “no access to this page”", $result->shown);
    }

    public function testWithoutNotionNothingIsAsked(): void
    {
        $notion = $this->createStub(NotionGateway::class);
        $notion->method('writable')->willReturn(null);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool(notion: $notion, invoker: $invoker)->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'x']);

        self::assertSame(ChatRunNotion::NO_NOTION, $result->text);
    }

    /** Notion disconnected after the person approved: the card says the call did not run. */
    public function testAnApprovedCallWhoseNotionIsGoneClosesItsCard(): void
    {
        $notion = $this->createStub(NotionGateway::class);
        $notion->method('writable')->willReturn(null);
        $approvals = $this->approved(self::TOOL, ['page' => NotionGateway::pageUrl(self::PAGE_ID), 'title' => 'Plan', 'content' => 'x']);

        $result = $this->tool(notion: $notion, approvals: $approvals)->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'x'], 91);

        self::assertSame(ChatRunNotion::NO_NOTION, $result->text);
        self::assertSame(Approval::STATUS_FAILED, $approvals->find(91)?->getStatus());
    }

    /** The MCP client switched off: no connection can be called, so the tool is not offered. */
    public function testWhileTheMcpClientIsOffTheToolIsNotOffered(): void
    {
        $tool = $this->tool(client: false);

        self::assertFalse($tool->offered($this->scope()));
        self::assertNull($tool->declaration($this->scope()));
    }

    /**
     * "Act through connected tools" off: the tool is not offered, and a call
     * the person approved before does not run and its card says so.
     */
    public function testWhileActingThroughConnectedToolsIsOffNothingIsOfferedOrSaved(): void
    {
        $notion = $this->createMock(NotionGateway::class);
        $notion->expects(self::never())->method('call');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $approvals = $this->approved(self::TOOL, ['page' => NotionGateway::pageUrl(self::PAGE_ID), 'title' => 'Plan', 'content' => 'x']);
        $tool = $this->tool(notion: $notion, invoker: $invoker, approvals: $approvals, acts: false);

        self::assertFalse($tool->offered($this->scope()));
        self::assertNull($tool->declaration($this->scope()));
        $result = $tool->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'x'], 91);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunNotion::NOT_AVAILABLE, $result->text);
        self::assertSame(Approval::STATUS_FAILED, $approvals->find(91)?->getStatus());
        self::assertNotNull($this->tool()->declaration($this->scope()), 'switched on, the tool is offered');
    }

    /**
     * "Save to Notion" off on the Skills page: the connection's own rule is
     * never asked, nothing is saved, and a call approved before the switch
     * says it did not run.
     */
    public function testSaveToNotionSwitchedOffSavesNothingAndClosesAnApprovedCard(): void
    {
        $refusal = 'I cannot do that. You switched this skill off. [Open Skills](/skills)';
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::exactly(2))->method('switchedOffRefusal')->with(self::USER, 'skill:save_to_notion', self::anything())->willReturn($refusal);
        $notion = $this->createMock(NotionGateway::class);
        $notion->expects(self::never())->method('call');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $approvals = $this->approved(self::TOOL, ['page' => NotionGateway::pageUrl(self::PAGE_ID), 'title' => 'Plan', 'content' => 'x']);
        $tool = $this->tool(notion: $notion, invoker: $invoker, approvals: $approvals, executionGate: $executionGate);

        $asked = $tool->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'x']);
        $approved = $tool->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'x'], 91);

        self::assertSame([true, $refusal], [$asked->failed, $asked->text]);
        self::assertSame([true, $refusal], [$approved->failed, $approved->text]);
        self::assertSame(Approval::STATUS_FAILED, $approvals->find(91)?->getStatus());
    }

    public function testSaveToNotionThatIsOnStillFollowsTheConnection(): void
    {
        $executionGate = $this->createStub(ToolExecutionGate::class);
        $executionGate->method('switchedOffRefusal')->willReturn(null);

        $result = $this->tool(invoker: $this->waiting(), executionGate: $executionGate)->run($this->scope(), $this->state(), ['page' => self::PAGE, 'title' => 'Plan', 'content' => 'x']);

        self::assertSame(91, $result->approvalId);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'no page' => [['title' => 'Plan', 'content' => 'x'], ChatRunNotion::NO_PAGE];
        yield 'a page on another host' => [['page' => 'https://evil.example/0123456789abcdef0123456789abcdef', 'title' => 'Plan', 'content' => 'x'], ChatRunNotion::NO_PAGE];
        yield 'nothing to save' => [['page' => self::PAGE, 'title' => 'Plan'], ChatRunNotion::NO_TEXT];
        yield 'too many files' => [['page' => self::PAGE, 'title' => 'Plan', 'file_ids' => [1, 2, 3, 4, 5, 6]], ChatRunNotion::TOO_MANY];
        yield 'a file of another chat' => [['page' => self::PAGE, 'title' => 'Plan', 'file_ids' => [99]], ChatRunNotion::NOT_IN_CHAT];
    }

    /** @param array<string, mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testABadCallAsksNobodyAndSavesNothing(array $args, string $expected): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool(invoker: $invoker)->run($this->scope(), $this->state(), $args);

        self::assertTrue($result->failed);
        self::assertSame($expected, $result->text);
    }

    private function tool(?NotionGateway $notion = null, ?NotionFileUpload $upload = null, ?ToolInvoker $invoker = null, ?ApprovalRepository $approvals = null, bool $acts = true, bool $client = true, ?ToolExecutionGate $executionGate = null): ChatRunNotion
    {
        if (null === $notion) {
            $notion = $this->createStub(NotionGateway::class);
            $notion->method('writable')->willReturn($this->createStub(McpServerConfig::class));
            $notion->method('descriptorName')->willReturn(self::TOOL);
        }
        $catalog = $this->createStub(ConversationFileCatalog::class);
        $catalog->method('absolutePath')->willReturnCallback(static fn (File $file): string => '/up/'.$file->getFilePath());

        return new ChatRunNotion(
            $notion,
            $upload ?? $this->createStub(NotionFileUpload::class),
            $this->chatFiles(),
            $catalog,
            $this->gate(self::TOOL, $invoker, $approvals, executionGate: $executionGate),
            new NullLogger(),
            self::routing($acts),
            self::client($client),
        );
    }

    /** MCP.CLIENT_ENABLED as the person's config reads it. */
    private static function client(bool $on): McpClientConfig
    {
        $config = self::createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => McpClientConfig::KEY_CLIENT_ENABLED === $key ? ($on ? '1' : '0') : null);

        return new McpClientConfig($config);
    }

    /** MULTITASK.MCP_ACTION_ENABLED as the person's config reads it. */
    private static function routing(bool $acts): MultitaskRoutingConfig
    {
        $config = self::createStub(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(static fn (int $userId, string $group, string $key): ?string => MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED === $key ? ($acts ? '1' : '0') : null);

        return new MultitaskRoutingConfig($config);
    }
}
