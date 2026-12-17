<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Execution;

use App\AI\Messages\Tools\NativeToolRegistry;
use App\AI\Messages\Tools\WebFetchBudget;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\Entity\User;
use App\Service\Context\CondensedText;
use App\Service\Context\ContextCondenser;
use App\Service\Research\LinkReader;
use App\Service\Research\UrlContentResult;
use App\Service\Research\UrlContentService;
use App\Service\Tool\Execution\BuiltinToolExecutor;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolExecution;
use App\Service\Tool\Execution\ToolExecutorInterface;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolLimits;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A web result sized for a larger room passes the invoker whole; every other
 * tool result is still cut at {@see ToolLimits::RESULT_CHARS}.
 */
final class WebResultRoomTest extends TestCase
{
    private const PAGE_URL = 'https://example.com/guide';

    public function testAPageThatFitsItsRoomPassesTheInvokerWhole(): void
    {
        $page = str_repeat('Each sentence of the guide counts. ', 1_000);
        $outcome = $this->invoker($page)->invoke(
            new ToolDescriptor(WebFetchTool::NAME, 'Read a page', '', [], SideEffect::Read, ToolSource::Builtin, 7),
            $this->invocation(WebFetchTool::NAME, ['url' => self::PAGE_URL], new WebFetchBudget(3, 80_000)),
        );

        self::assertGreaterThan(ToolLimits::RESULT_CHARS, mb_strlen($page));
        self::assertSame("Title: Guide\nURL: ".self::PAGE_URL."\n\n".$page, $outcome->resultText);
    }

    public function testWithoutARoomAPageIsFittedToTheStandardRoomAndNotCutAgain(): void
    {
        $page = str_repeat('Each sentence of the guide counts. ', 1_000);
        $condenser = $this->createStub(ContextCondenser::class);
        $condenser->method('trimmed')->willReturnCallback(static fn (string $text, int $budget): CondensedText => new CondensedText(mb_substr($text, 0, $budget), CondensedText::STRATEGY_TRIMMED, mb_strlen($text), $budget));

        $outcome = $this->invoker($page, $condenser)->invoke(
            new ToolDescriptor(WebFetchTool::NAME, 'Read a page', '', [], SideEffect::Read, ToolSource::Builtin, 7),
            $this->invocation(WebFetchTool::NAME, ['url' => self::PAGE_URL], new WebFetchBudget(3)),
        );

        self::assertStringContainsString(WebFetchTool::CUT_PLAIN, $outcome->resultText);
        self::assertLessThanOrEqual(ToolLimits::RESULT_CHARS, mb_strlen($outcome->resultText));
        self::assertStringEndsNotWith('…', $outcome->resultText, 'the clamp did not cut it a second time');
    }

    public function testAnotherToolsLongResultIsStillClampedAtTheStandardRoom(): void
    {
        $long = str_repeat('B', 50_000);
        $executor = new class($long) implements ToolExecutorInterface {
            public function __construct(private string $text)
            {
            }

            public function supports(ToolDescriptor $tool): bool
            {
                return true;
            }

            public function execute(ToolDescriptor $tool, ToolInvocation $invocation): ToolExecution
            {
                return new ToolExecution($this->text, false, 'custom', 'read');
            }
        };
        $outcome = (new ToolInvoker([$executor]))->invoke(
            new ToolDescriptor('custom:report', 'Report', '', [], SideEffect::Read, ToolSource::Custom, 7),
            $this->invocation('custom:report', [], new WebFetchBudget(3, 80_000)),
        );

        self::assertSame(ToolLimits::RESULT_CHARS + 1, mb_strlen($outcome->resultText), 'a room on the page budget is for web results only');
    }

    private function invoker(string $page, ?ContextCondenser $condenser = null): ToolInvoker
    {
        $pages = $this->createStub(UrlContentService::class);
        $pages->method('fetchForReading')->willReturn(new UrlContentResult(
            url: self::PAGE_URL,
            extractedText: $page,
            title: 'Guide',
            hostname: 'example.com',
            success: true,
            finalUrl: self::PAGE_URL,
        ));
        $native = new NativeToolRegistry(
            $this->createStub(WebSearchTool::class),
            new WebFetchTool(new LinkReader($pages), $condenser ?? $this->createStub(ContextCondenser::class), new NullLogger()),
        );

        return new ToolInvoker([new BuiltinToolExecutor($native)]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function invocation(string $name, array $arguments, WebFetchBudget $pages): ToolInvocation
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return new ToolInvocation($name, $arguments, new ToolCaller(7, ToolChannel::CHAT), user: $user, pages: $pages);
    }
}
