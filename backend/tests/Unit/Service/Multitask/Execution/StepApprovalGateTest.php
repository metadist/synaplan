<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Approval;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\StepApprovalGate;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Tool\Exception\ToolNotRegisteredException;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ToolGateDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StepApprovalGateTest extends TestCase
{
    use ToolGateDoubles;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nodeBlockRefusals(): iterable
    {
        yield 'English' => ['en', ToolExecutionGate::NODE_BLOCK_REFUSAL];
        yield 'German' => ['de', 'Das kann ich nicht tun. Dieser Schritt ist so eingestellt, dass er dieses Tool nie ausführt.'];
    }

    public function testPausesWhenPolicyRequiresApproval(): void
    {
        $approval = $this->createMock(Approval::class);
        $approval->method('getId')->willReturn(42);
        $approval->method('getTool')->willReturn('skill:email_me');
        $approval->method('getPreview')->willReturn('Send mail');
        $approval->method('getExpiresAt')->willReturn(1_800_000_000);
        $approval->method('getSideEffect')->willReturn('write');

        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::once())
            ->method('inspect')
            ->with(
                7,
                'skill:email_me',
                ['to' => 'alice@example.com'],
                self::isInstanceOf(User::class),
                PolicyContext::Unattended,
                'task_run:9:n3',
                null,
                false,
                null,
                null,
            )
            ->willReturn([
                'outcome' => PolicyOutcome::Approve,
                'descriptor' => $this->descriptor(),
                'approval' => $approval,
                'refusal' => null,
            ]);

        $result = $this->gate($executionGate)->consult(
            $this->context(['saved_task' => true, 'saved_task_run_id' => 9]),
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            ['to' => 'alice@example.com'],
        );

        self::assertNotNull($result);
        self::assertTrue($result->isWaitingApproval());
        self::assertSame(42, $result->metadata['approval_id']);
        self::assertSame('skill:email_me', $result->metadata['tool']);
    }

    public function testMailToTheOwnerSkipsTheDefaultApproval(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::never())->method('inspect');

        self::assertNull($this->gate($executionGate)->consult(
            $this->context(['saved_task' => true, 'saved_task_run_id' => 9]),
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            ['to' => 'alice@example.com'],
            deliversToOwner: true,
        ));
    }

    #[DataProvider('nodeBlockRefusals')]
    public function testMailToTheOwnerStillHonoursAnExplicitBlock(string $locale, string $refusal): void
    {
        $result = $this->gate($this->gateThatIsNotAsked(), $locale)->consult(
            $this->context(['saved_task' => true, 'saved_task_run_id' => 9]),
            new TaskNode('n3', Capability::EmailMe, [], [], ['approval' => 'block']),
            'skill:email_me',
            [],
            deliversToOwner: true,
        );

        self::assertNotNull($result);
        self::assertFalse($result->isSuccessful());
        self::assertSame($refusal, $result->error);
    }

    /**
     * No account means no account language: the run's own one is the closest.
     */
    public function testAStepWithoutAnAccountIsRefusedInTheRunsLanguage(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn(null);
        $gate = new StepApprovalGate($this->gateThatIsNotAsked(), $users);
        $refusal = fn (array $classification): ?string => $gate->consult(
            new NodeContext($this->createStub(Message::class), [], 7, $classification, ['saved_task' => true]),
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            [],
        )?->error;

        self::assertSame('Dieses Konto kann keine gespeicherten Aufgaben ausführen', $refusal(['language' => 'de']));
        self::assertSame('This account cannot run Saved Tasks', $refusal([]));
    }

    public function testResumeWithOnlyRunIdStaysUnattended(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::once())
            ->method('inspect')
            ->with(
                7,
                'skill:email_me',
                [],
                self::isInstanceOf(User::class),
                PolicyContext::Unattended,
                'task_run:9:n3',
                null,
                true,
                null,
                null,
            )
            ->willReturn([
                'outcome' => PolicyOutcome::Auto,
                'descriptor' => $this->descriptor(),
                'approval' => null,
                'refusal' => null,
            ]);

        self::assertNull($this->gate($executionGate)->consult(
            $this->context(['saved_task_run_id' => 9, 'allow_unattended' => true]),
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            [],
        ));
    }

    public function testInteractiveChatDoesNotCreateASkillApproval(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::never())->method('inspect');

        self::assertNull($this->gate($executionGate)->consult(
            $this->context(),
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            ['to' => 'alice@example.com'],
        ));
    }

    public function testRunsWhenPolicyIsAuto(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->method('inspect')->willReturn([
            'outcome' => PolicyOutcome::Auto,
            'descriptor' => $this->descriptor(),
            'approval' => null,
            'refusal' => null,
        ]);

        self::assertNull($this->gate($executionGate)->consult(
            $this->context(['saved_task' => true]),
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            [],
        ));
    }

    #[DataProvider('nodeBlockRefusals')]
    public function testInteractiveChatHonorsANodeLevelBlock(string $locale, string $refusal): void
    {
        $result = $this->gate($this->gateThatIsNotAsked(), $locale)->consult(
            $this->context(),
            new TaskNode('n3', Capability::EmailMe, [], [], ['approval' => 'block']),
            'skill:email_me',
            [],
        );

        self::assertNotNull($result);
        self::assertFalse($result->isSuccessful());
        self::assertSame($refusal, $result->error);
    }

    public function testFailsWhenPolicyBlocks(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->method('inspect')->willReturn([
            'outcome' => PolicyOutcome::Block,
            'descriptor' => $this->descriptor(),
            'approval' => null,
            'refusal' => ToolExecutionGate::NODE_BLOCK_REFUSAL,
        ]);

        $result = $this->gate($executionGate)->consult(
            $this->context(['saved_task' => true, 'saved_task_run_id' => 1]),
            new TaskNode('n3', Capability::EmailMe, [], [], ['approval' => 'block']),
            'skill:email_me',
            [],
        );

        self::assertNotNull($result);
        self::assertFalse($result->isSuccessful());
        self::assertSame(ToolExecutionGate::NODE_BLOCK_REFUSAL, $result->error);
    }

    public function testInteractiveChatRefusesWhenTheConnectionAsksFirst(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::never())->method('inspect');

        $result = $this->gate($executionGate)->consult(
            $this->context(),
            new TaskNode('n3', Capability::SaveToNotion),
            'skill:save_to_notion',
            [],
            'Creating Notion pages is set to ask first.',
        );

        self::assertNotNull($result);
        self::assertFalse($result->isSuccessful());
        self::assertSame('Creating Notion pages is set to ask first.', $result->error);
    }

    public function testASavedTaskAsksWhenTheConnectionAsksEvenIfUnattendedRunsAreAllowed(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::once())
            ->method('inspect')
            ->with(
                7,
                'skill:save_to_notion',
                [],
                self::isInstanceOf(User::class),
                PolicyContext::Unattended,
                'task_run:9:n3',
                null,
                false,
                null,
                'approve',
            )
            ->willReturn([
                'outcome' => PolicyOutcome::Auto,
                'descriptor' => $this->descriptor(),
                'approval' => null,
                'refusal' => null,
            ]);

        self::assertNull($this->gate($executionGate)->consult(
            $this->context(['saved_task' => true, 'saved_task_run_id' => 9, 'allow_unattended' => true]),
            new TaskNode('n3', Capability::SaveToNotion),
            'skill:save_to_notion',
            [],
            'asks first',
        ));
    }

    public function testSkipsWhenTheNodeWasAlreadyApproved(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::never())->method('inspect');

        $ctx = $this->context();
        $ctx->markApproved('n3');

        self::assertNull($this->gate($executionGate)->consult(
            $ctx,
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            [],
        ));
    }

    /**
     * A skill that is off fails the step before every shortcut: a chat step,
     * a mail to the owner of a task, and a step approved earlier. The step
     * says so itself, so the reply carries the sentence.
     */
    public function testASkillThatIsOffFailsTheStepBeforeEveryShortcutAndSaysSoItself(): void
    {
        $sentence = 'I cannot do that. You switched this skill off. [Open Skills](/skills)';
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->method('switchedOffRefusal')->willReturn($sentence);
        $executionGate->expects(self::never())->method('inspect');
        $approved = $this->context(['saved_task' => true, 'saved_task_run_id' => 1]);
        $approved->markApproved('n3');

        $results = [
            $this->gate($executionGate)->consult($this->context(), new TaskNode('n3', Capability::CalendarEvent), 'skill:calendar_event', []),
            $this->gate($executionGate)->consult($this->context(['saved_task' => true, 'saved_task_run_id' => 1]), new TaskNode('n3', Capability::EmailMe), 'skill:email_me', [], deliversToOwner: true),
            $this->gate($executionGate)->consult($approved, new TaskNode('n3', Capability::EmailMe), 'skill:email_me', []),
        ];

        foreach ($results as $result) {
            self::assertSame($sentence, $result?->error);
            self::assertTrue($result->isExplainedFailure());
        }
    }

    public function testFailsWhenTheToolIsNotRegistered(): void
    {
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->method('inspect')->willThrowException(new ToolNotRegisteredException('skill:email_me'));

        $result = $this->gate($executionGate)->consult(
            $this->context(['saved_task' => true, 'saved_task_run_id' => 1]),
            new TaskNode('n3', Capability::EmailMe),
            'skill:email_me',
            [],
        );

        self::assertNotNull($result);
        self::assertFalse($result->isSuccessful());
        self::assertNotSame('', (string) $result->error);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function context(array $options = []): NodeContext
    {
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(11);
        $message->method('getUserId')->willReturn(7);

        return new NodeContext($message, [], 7, [], $options);
    }

    private function gate(ToolExecutionGate $executionGate, string $locale = 'en'): StepApprovalGate
    {
        return new StepApprovalGate($executionGate, $this->accountsSpeaking($locale));
    }

    /** The step refuses by itself: the policy is never consulted, the sentence is the catalog's. */
    private function gateThatIsNotAsked(): ToolExecutionGate
    {
        $catalog = $this->openToolGate();
        $executionGate = $this->createMock(ToolExecutionGate::class);
        $executionGate->expects(self::never())->method('inspect');
        $executionGate->method('refusal')->willReturnCallback($catalog->refusal(...));

        return $executionGate;
    }

    private function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor(
            'skill:email_me',
            'email_me',
            '',
            [],
            \App\Service\Tool\SideEffect::Write,
            ToolSource::Skill,
            0,
        );
    }
}
