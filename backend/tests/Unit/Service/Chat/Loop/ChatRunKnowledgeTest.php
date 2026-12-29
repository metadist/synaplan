<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunKnowledge;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Project\ProjectTurnContext;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A run adds a text to the person's knowledge base: through the registry's
 * tool and its gate, and the model never names the folder.
 */
final class ChatRunKnowledgeTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const USER = 7;

    public function testNoDeclarationLetsTheModelNameAFolder(): void
    {
        $tool = $this->tool()->declaration($this->scope(new ProjectTurnContext('proj-1', 'Launch', null)));

        self::assertSame(['name', 'content'], array_keys($tool['function']['parameters']['properties']));
        self::assertStringContainsString('the sources of this chat\'s project', $tool['function']['description']);
    }

    public function testATextInAProjectChatBecomesASourceOfThatProjectOnly(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')
            ->with(
                self::callback(static fn (ToolDescriptor $descriptor): bool => 'file_ingest' === $descriptor->name),
                self::callback(static fn (ToolInvocation $call): bool => ['name' => 'Notes', 'content' => 'The text.', 'group_key' => 'proj-1'] === $call->arguments),
            )
            ->willReturn(new ToolOutcome(ToolOutcomeKind::Done, 'Added.'));

        $result = $this->tool($invoker)->run($this->scope(new ProjectTurnContext('proj-1', 'Launch', null)), $this->state(), [
            'name' => 'Notes', 'content' => 'The text.', 'group_key' => 'someone-elses-folder',
        ]);

        self::assertFalse($result->failed);
    }

    public function testATextOutsideAProjectGoesToNoFolder(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')
            ->with(self::anything(), self::callback(static fn (ToolInvocation $call): bool => \array_key_exists('group_key', $call->arguments) && null === $call->arguments['group_key']))
            ->willReturn(new ToolOutcome(ToolOutcomeKind::Done, 'Added.'));

        $this->tool($invoker)->run($this->scope(), $this->state(), ['name' => 'Notes', 'content' => 'The text.', 'group_key' => 'x']);
    }

    public function testAnEmptyTextAddsNothing(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        self::assertSame(ChatRunKnowledge::NO_CONTENT, $this->tool($invoker)->run($this->scope(), $this->state(), ['name' => 'Notes', 'content' => ' '])->text);
    }

    public function testAToolTheRegistryDoesNotOfferSavesNothing(): void
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool($invoker, registered: false)->run($this->scope(), $this->state(), ['name' => 'Notes', 'content' => 'The text.']);

        self::assertTrue($result->failed);
        self::assertSame(ChatRunKnowledge::NOT_AVAILABLE, $result->text);
    }

    public function testAFailureIsNeverReportedAsAdded(): void
    {
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Failed, 'Storage quota reached.'));

        $result = $this->tool($invoker)->run($this->scope(), $this->state(), ['name' => 'Notes', 'content' => 'The text.']);

        self::assertTrue($result->failed);
        self::assertStringContainsString('do not say it was added', $result->text);
        self::assertStringNotContainsString('do not say', (string) $result->shown);
    }

    public function testAPersonWhoSetTheToolToAskFirstGetsTheApprovalCard(): void
    {
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::NeedsApproval, '', 91));

        $result = $this->tool($invoker)->run($this->scope(), $this->state(), ['name' => 'Notes', 'content' => 'The text.']);

        self::assertSame(91, $result->approvalId);
    }

    public function testADeclinedApprovalSavesNothing(): void
    {
        $approval = $this->createStub(Approval::class);
        $approval->method('getOwnerId')->willReturn(self::USER);
        $approval->method('getStatus')->willReturn(Approval::STATUS_REJECTED);
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        $result = $this->tool($invoker, approvals: $approvals)->run($this->scope(), $this->state(), ['name' => 'Notes', 'content' => 'The text.'], 91);

        self::assertSame(ChatRunStep::DECLINED, $result->text);
        self::assertTrue($result->declined);
    }

    private function tool(?ToolInvoker $invoker = null, bool $registered = true, ?ApprovalRepository $approvals = null): ChatRunKnowledge
    {
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturnCallback(static fn (int $userId, string $name): ?ToolDescriptor => $registered && self::USER === $userId
            ? new ToolDescriptor($name, $name, 'x', ['type' => 'object'], SideEffect::Write, ToolSource::Plugin, self::USER)
            : null);

        return new ChatRunKnowledge(
            $registry,
            $invoker ?? $this->createStub(ToolInvoker::class),
            new ChatRunApprovals($approvals ?? $this->createStub(ApprovalRepository::class), new MockClock('2026-12-14 09:00:00'), ApprovalArgsFactory::create()),
        );
    }

    private function scope(?ProjectTurnContext $project = null): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER);

        return new ChatRunScope($user, $this->createStub(Chat::class), $project);
    }

    private function state(): ChatRunState
    {
        return new ChatRunState(self::RUN_ID, self::USER, 11, null, null, null, 'en', '', [], 1);
    }
}
