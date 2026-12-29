<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Repository\ApprovalRepository;
use App\Repository\FileLinkRepository;
use App\Repository\FileRepository;
use App\Repository\ModerationBlockRepository;
use App\Service\Chat\Loop\ChatRunShareLink;
use App\Service\File\FilePublicLinks;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use PHPUnit\Framework\TestCase;

/**
 * A run makes a public link only to the person's own file of the chat, and
 * every link asks first, whatever "Always allow" says (§0 #187).
 */
final class ChatRunShareLinkTest extends TestCase
{
    use ChatRunSendHarness;

    private const TOOL = 'skill:share_link';

    public function testEveryLinkAsksEvenWhenTheToolRunsWithoutAsking(): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->expects(self::never())->method('replace');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')->with(
            self::anything(),
            self::callback(static fn (ToolInvocation $i): bool => true === $i->decision?->requireApproval
                && ['file' => 'Concept.docx', 'file_id' => 55, 'days' => 7] === $i->arguments),
        )->willReturn(new ToolOutcome(ToolOutcomeKind::NeedsApproval, '', 91));

        $result = $this->tool($links, $invoker)->run($this->scope(), $this->state(), ['file_id' => 55]);

        self::assertSame(91, $result->approvalId);
    }

    public function testAnApprovedLinkIsMadeForTheApprovedFileAndDays(): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->expects(self::once())->method('replace')->with(self::callback(static fn ($l): bool => 55 === $l->getFileId() && self::USER === $l->getUserId()));
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')
            ->with(self::anything(), self::callback(static fn (ToolInvocation $i): bool => false === $i->decision?->requireApproval && true === $i->decision->alreadyApproved))
            ->willReturn(new ToolOutcome(ToolOutcomeKind::Done, ''));

        $result = $this->tool($links, $invoker, $this->approved(self::TOOL, ['file' => 'Concept.docx', 'file_id' => 55, 'days' => 3]))
            ->run($this->scope(), $this->state(), ['file_id' => 56, 'days' => 30], 91);

        self::assertFalse($result->failed);
        self::assertStringContainsString('valid for 3 days', $result->text);
        self::assertMatchesRegularExpression('#^Public link to Concept\.docx:\nhttps://app\.example\.com/api/v1/public/files/[0-9a-f]{64}\nValid until \d{4}-\d\d-\d\d \d\d:\d\d UTC\. Anyone with the link can download the file\.$#', (string) $result->shown);
        self::assertMatchesRegularExpression('#https://app\.example\.com/api/v1/public/files/[0-9a-f]{64} #', $result->text);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'no file' => [[], ChatRunShareLink::NO_FILE];
        yield 'a file of another chat' => [['file_id' => 99], ChatRunShareLink::NOT_IN_CHAT];
        yield 'a file of someone else in the project' => [['file_id' => 58], ChatRunShareLink::NOT_OWN];
    }

    /** @param array<string, mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testABadCallAsksNobodyAndMakesNoLink(array $args, string $expected): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->expects(self::never())->method('replace');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool($links, $invoker)->run($this->scope(), $this->state(), $args);

        self::assertTrue($result->failed);
        self::assertSame($expected, $result->text);
    }

    public function testDaysOutsideTheRangeAreClamped(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')
            ->with(self::anything(), self::callback(static fn (ToolInvocation $i): bool => 30 === $i->arguments['days']))
            ->willReturn(new ToolOutcome(ToolOutcomeKind::NeedsApproval, '', 91));

        $this->tool($this->createStub(FileLinkRepository::class), $invoker)->run($this->scope(), $this->state(), ['file_id' => 55, 'days' => 400]);
    }

    public function testAFileRemovedFromSharingGetsNoLinkAndAsksNobody(): void
    {
        $links = $this->createMock(FileLinkRepository::class);
        $links->expects(self::never())->method('replace');
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');
        $blocks = $this->createStub(ModerationBlockRepository::class);
        $blocks->method('isBlocked')->willReturn(true);

        $result = $this->tool($links, $invoker, null, $blocks)->run($this->scope(), $this->state(), ['file_id' => 55]);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunShareLink::BLOCKED, $result->text);
    }

    private function tool(FileLinkRepository $links, ToolInvoker $invoker, ?ApprovalRepository $approvals = null, ?ModerationBlockRepository $blocks = null): ChatRunShareLink
    {
        return new ChatRunShareLink(
            $this->chatFiles(),
            new FilePublicLinks($links, $this->createStub(FileRepository::class), 'https://app.example.com', 'http://backend', $blocks ?? $this->createStub(ModerationBlockRepository::class)),
            $this->gate(self::TOOL, $invoker, $approvals),
        );
    }
}
