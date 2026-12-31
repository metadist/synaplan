<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\Approval;
use App\Entity\CustomTool;
use App\Entity\User;
use App\Message\ResumeApprovalCommand;
use App\Message\ResumeChatRunCommand;
use App\MessageHandler\ResumeApprovalCommandHandler;
use App\Repository\ApprovalRepository;
use App\Repository\CustomToolRepository;
use App\Repository\UserRepository;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\ApprovalRealtimeNotifier;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\ChatApprovalContinuationService;
use App\Service\Tool\Custom\HttpToolExecutor;
use App\Service\Tool\Execution\CustomHttpToolExecutor;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Support\ApprovalsTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ResumeApprovalCommandHandlerTest extends TestCase
{
    public function testCustomChatApprovalContinuesTheThread(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('chat:11');
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->expects(self::any())->method('get')->with(7, 'custom:acme')->willReturn($this->descriptor(ToolSource::Custom));
        $tool = $this->createStub(CustomTool::class);
        $tool->method('getId')->willReturn(3);
        $mocks['customTools']->expects(self::any())->method('find')->with(9)->willReturn($tool);
        $mocks['httpExecutor']->method('execute')->willReturn(['status' => 200, 'summary' => 'order id 42']);

        $approval->expects(self::once())->method('markExecuted')->with('custom:3:200');
        $mocks['continuation']->expects(self::once())->method('continueChat')->with(
            $approval,
            ChatApprovalContinuationService::OUTCOME_EXECUTED,
            'order id 42'
        );
        $mocks['notifier']->expects(self::once())->method('executed')->with($approval, 'order id 42');

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    /** The card shows them masked; the call gets what was asked for. */
    public function testTheCallRunsWithTheRealArgumentsAndTheRowForgetsThem(): void
    {
        $asked = ['subject' => 'Token erneuern', 'record' => str_repeat('a1B2', 10), 'api_token' => 'not-a-real-token'];
        $approval = new Approval(7, 'chat:11', 'custom:acme', 'write', time() + 3600);
        $approval->setArgs((new ApprovalArgsRedactor())->redact($asked));
        ApprovalArgsFactory::create()->seal($approval, $asked);
        $approval->markApproved(7);
        [$handler, $mocks] = $this->handler();
        $mocks['approvals']->method('find')->willReturn($approval);
        $mocks['registry']->method('get')->willReturn($this->descriptor(ToolSource::Custom));
        $mocks['customTools']->method('find')->willReturn($this->createStub(CustomTool::class));
        $mocks['httpExecutor']->expects(self::once())->method('execute')->with(self::anything(), $asked)->willReturn(['status' => 200, 'summary' => 'ok']);

        $handler->__invoke(new ResumeApprovalCommand(42));

        self::assertSame(Approval::STATUS_EXECUTED, $approval->getStatus());
        self::assertNull($approval->getSealedArgs());
    }

    /** Asked for before the update, when the row kept only the masked copy. */
    public function testACallWhoseArgumentsWereStoredMaskedDoesNotRun(): void
    {
        $approval = new Approval(7, 'chat:11', 'custom:acme', 'write', time() + 3600);
        $approval->setArgs(['to' => ['ada@example.org'], 'subject' => ApprovalArgsRedactor::MASK]);
        $approval->markApproved(7);
        [$handler, $mocks] = $this->handler();
        $mocks['approvals']->method('find')->willReturn($approval);
        $mocks['registry']->method('get')->willReturn($this->descriptor(ToolSource::Custom));
        $mocks['httpExecutor']->expects(self::never())->method('execute');
        $mocks['continuation']->expects(self::once())->method('continueChat')->with($approval, ChatApprovalContinuationService::OUTCOME_ARGS_LOST, null);

        $handler->__invoke(new ResumeApprovalCommand(42));

        self::assertSame(Approval::STATUS_FAILED, $approval->getStatus());
    }

    public function testFailedExecutionContinuesTheThreadAsFailed(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('chat:11');
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->method('get')->willReturn(null);

        $approval->expects(self::once())->method('markFailed')->with('tool_not_registered');
        $mocks['continuation']->expects(self::once())->method('continueChat')->with(
            $approval,
            ChatApprovalContinuationService::OUTCOME_FAILED,
            null
        );

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testAnApprovedCallDoesNotRunWhenItsChatIsDeleted(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('chat:11');
        $mocks['approvals']->method('find')->willReturn($approval);
        $mocks['continuation']->method('isChatDeleted')->willReturn(true);
        $mocks['registry']->expects(self::never())->method('get');
        $mocks['httpExecutor']->expects(self::never())->method('execute');

        $approval->expects(self::once())->method('markFailed')->with('chat_deleted');
        $mocks['continuation']->expects(self::once())->method('save')->with($approval)->willReturn(false);
        $mocks['approvals']->expects(self::never())->method('save');

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|\Throwable, bool}>
     */
    public static function endingsWhileTheChatIsDeleted(): iterable
    {
        yield 'the call went through' => [['status' => 200, 'summary' => 'order id 42'], true];
        yield 'the other system refused it' => [['status' => 404, 'summary' => 'Request finished', 'fields' => []], false];
        yield 'the call broke' => [new \RuntimeException('Connection reset'), false];
    }

    /**
     * How the call ended is kept either way, and stored in one place that
     * knows whether the chat is still there. The open chat hears of a new
     * message only when there is one.
     *
     * @param array<string, mixed>|\Throwable $answer
     */
    #[DataProvider('endingsWhileTheChatIsDeleted')]
    public function testAChatThatIsDeletedWhileTheCallRunsHearsNothing(array|\Throwable $answer, bool $executed): void
    {
        foreach ([false, true] as $chatIsThere) {
            [$handler, $mocks] = $this->handler();
            $approval = $this->approval('chat:11');
            $mocks['approvals']->method('find')->willReturn($approval);
            $mocks['registry']->method('get')->willReturn($this->descriptor(ToolSource::Custom));
            $mocks['customTools']->method('find')->willReturn($this->createStub(CustomTool::class));
            $answer instanceof \Throwable ? $mocks['httpExecutor']->method('execute')->willThrowException($answer) : $mocks['httpExecutor']->method('execute')->willReturn($answer);
            $announced = 0;
            $mocks['continuation']->method('continueChat')->willReturn(function () use (&$announced): void {
                ++$announced;
            });
            $mocks['continuation']->expects(self::once())->method('save')->with($approval)->willReturn($chatIsThere);
            $mocks['approvals']->expects(self::never())->method('save');
            $approval->expects(self::once())->method($executed ? 'markExecuted' : 'markFailed');

            $handler->__invoke(new ResumeApprovalCommand(42));

            self::assertSame($chatIsThere ? 1 : 0, $announced);
        }
    }

    /** Asked for alone, approved after somebody else came into the chat: what it reads would be for everybody. */
    public function testAnApprovedCallDoesNotRunInAChatSeveralPeopleWriteInNow(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('chat:11');
        $mocks['approvals']->method('find')->willReturn($approval);
        $mocks['continuation']->method('isForSharedChat')->willReturn(true);
        $mocks['registry']->expects(self::never())->method('get');
        $mocks['httpExecutor']->expects(self::never())->method('execute');

        $approval->expects(self::once())->method('markFailed')->with('chat_shared');
        $mocks['continuation']->expects(self::once())->method('continueChat')->with(
            $approval,
            ChatApprovalContinuationService::OUTCOME_FAILED,
            null
        );

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testACallTheOtherSystemDidNotAcceptEndsAsFailed(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('chat:11');
        $mocks['approvals']->method('find')->willReturn($approval);
        $mocks['registry']->method('get')->willReturn($this->descriptor(ToolSource::Custom));
        $mocks['customTools']->method('find')->willReturn($this->createStub(CustomTool::class));
        $mocks['httpExecutor']->method('execute')->willReturn(['status' => 404, 'summary' => 'Request finished', 'fields' => []]);

        $approval->expects(self::never())->method('markExecuted');
        $approval->expects(self::once())->method('markFailed')->with('not_accepted');
        $mocks['continuation']->expects(self::once())->method('continueChat')->with(
            $approval,
            ChatApprovalContinuationService::OUTCOME_NOT_ACCEPTED,
            null
        );
        $mocks['notifier']->expects(self::once())->method('executed')->with($approval, 'The other system did not accept the request');

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testAnApprovedCallThatIsBlockedNowDidNotRunAndSaysSo(): void
    {
        [$handler, $mocks] = $this->handler($this->invokerWhosePolicyBlocks());
        $approval = $this->approval('chat:11');
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->expects(self::any())->method('get')->willReturn($this->descriptor(ToolSource::Custom));
        $mocks['httpExecutor']->expects(self::never())->method('execute');

        $approval->expects(self::never())->method('markExecuted');
        $approval->expects(self::once())->method('markFailed')->with('execution_failed');
        $mocks['continuation']->expects(self::once())->method('continueChat')->with(
            $approval,
            ChatApprovalContinuationService::OUTCOME_FAILED,
            'I cannot do that. An administrator has turned this off.'
        );

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testComputeChatApprovalFailsHonestlyInsteadOfFakeExecuted(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('chat:11', 'code_run');
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->expects(self::any())->method('get')->with(7, 'code_run')->willReturn($this->descriptor(ToolSource::Compute));

        $approval->expects(self::never())->method('markExecuted');
        $approval->expects(self::once())->method('markFailed')->with('chat_execution_unsupported');
        $mocks['continuation']->expects(self::once())->method('continueChat')->with(
            $approval,
            ChatApprovalContinuationService::OUTCOME_UNSUPPORTED,
            null
        );
        $mocks['notifier']->expects(self::once())->method('executed')->with($approval, null);

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testNonChatApprovalsKeepTheLegacyOutcome(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('external:1', 'code_run');
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->expects(self::any())->method('get')->with(7, 'code_run')->willReturn($this->descriptor(ToolSource::Compute));

        $approval->expects(self::once())->method('markExecuted')->with('chat');
        $approval->expects(self::never())->method('markFailed');
        $mocks['continuation']->expects(self::never())->method('continueChat');

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testSkipsApprovalsThatAreNoLongerApproved(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->createMock(Approval::class);
        $approval->method('getStatus')->willReturn(Approval::STATUS_EXECUTED);
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->expects(self::never())->method('get');
        $mocks['continuation']->expects(self::never())->method('continueChat');

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testChatRunApprovalIsHandedToItsRunAndNotExecutedHere(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1P');
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->expects(self::never())->method('get');
        $mocks['httpExecutor']->expects(self::never())->method('execute');
        $approval->expects(self::never())->method('markExecuted');
        $mocks['bus']->expects(self::once())->method('dispatch')
            ->with(self::callback(static fn (object $m): bool => $m instanceof ResumeChatRunCommand && 42 === $m->approvalId))
            ->willReturnCallback(static fn (object $m): Envelope => new Envelope($m));

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    public function testAHubApprovalWaitsForItsClientAndIsNotExecutedHere(): void
    {
        [$handler, $mocks] = $this->handler();
        $approval = $this->approval('hub:'.str_repeat('a', 64));
        $mocks['approvals']->expects(self::any())->method('find')->with(42)->willReturn($approval);
        $mocks['registry']->expects(self::never())->method('get');
        $mocks['httpExecutor']->expects(self::never())->method('execute');
        $mocks['notifier']->expects(self::never())->method('executed');
        $approval->expects(self::never())->method('markExecuted');
        $approval->expects(self::never())->method('markFailed');

        $handler->__invoke(new ResumeApprovalCommand(42));
    }

    /**
     * @return Approval&MockObject
     */
    private function approval(string $requestedBy, string $tool = 'custom:acme'): Approval
    {
        $approval = $this->createMock(Approval::class);
        $approval->method('getId')->willReturn(42);
        $approval->method('getStatus')->willReturn(Approval::STATUS_APPROVED);
        $approval->method('getRequestedBy')->willReturn($requestedBy);
        $approval->method('getOwnerId')->willReturn(7);
        $approval->method('getTool')->willReturn($tool);
        $approval->method('getArgs')->willReturn(['order' => 1]);

        return $approval;
    }

    private function descriptor(ToolSource $source): ToolDescriptor
    {
        return new ToolDescriptor(
            name: ToolSource::Custom === $source ? 'custom:acme' : 'code_run',
            title: 'Test tool',
            description: 'Test tool',
            inputSchema: [],
            sideEffect: SideEffect::Write,
            source: $source,
            ownerId: 7,
            meta: ToolSource::Custom === $source ? ['toolId' => 9] : [],
        );
    }

    /** The gate of today: the approval stands, but a group policy now blocks the tool. */
    private function invokerWhosePolicyBlocks(): ToolInvoker
    {
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isApprovalsEnabled')->willReturn(true);
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn($this->descriptor(ToolSource::Custom));
        $policy = $this->createStub(ApprovalPolicy::class);
        $policy->method('decide')->willReturn(PolicyOutcome::Block);
        $owner = new User();
        (new \ReflectionProperty($owner, 'id'))->setValue($owner, 7);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($owner);

        return new ToolInvoker([], gate: new ToolExecutionGate($config, $registry, $policy, $this->createStub(ApprovalService::class), ApprovalsTranslator::create()), users: $users);
    }

    /**
     * @return array{0: ResumeApprovalCommandHandler, 1: array<string, MockObject>}
     */
    private function handler(?ToolInvoker $invoker = null): array
    {
        $approvals = $this->createMock(ApprovalRepository::class);
        $registry = $this->createMock(ToolRegistry::class);
        $users = $this->createMock(UserRepository::class);
        $users->method('find')->willReturn($this->createStub(User::class));
        $customTools = $this->createMock(CustomToolRepository::class);
        $httpExecutor = $this->createMock(HttpToolExecutor::class);
        $notifier = $this->createMock(ApprovalRealtimeNotifier::class);
        $continuation = $this->createMock(ChatApprovalContinuationService::class);
        $bus = $this->createMock(MessageBusInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $handler = new ResumeApprovalCommandHandler(
            $approvals,
            $registry,
            $users,
            $invoker ?? new ToolInvoker([new CustomHttpToolExecutor($logger, $customTools, $httpExecutor)]),
            ApprovalArgsFactory::create(),
            $notifier,
            $continuation,
            $bus,
            $logger,
        );

        return [$handler, [
            'approvals' => $approvals,
            'registry' => $registry,
            'customTools' => $customTools,
            'httpExecutor' => $httpExecutor,
            'notifier' => $notifier,
            'continuation' => $continuation,
            'bus' => $bus,
        ]];
    }
}
