<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\Approval;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ComputeRunRepository;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\Compute\ComputeArtefactStore;
use App\Service\Compute\ComputeClient;
use App\Service\Compute\ComputeConfig;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Runner\CodeRunRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\RateLimitService;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\AssistantPolicyProviderInterface;
use App\Service\Tool\Policy\GroupPolicyProviderInterface;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalsTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A file-work step of a chat task plan while file work asks first
 * (`COMPUTE.POLICY_INTERACTIVE` = approve). Only a Saved Task run resumes a
 * step paused for an approval; a `chat:<message>` approval for file work is
 * never run ({@see \App\MessageHandler\ResumeApprovalCommandHandler}). So the
 * chat step is refused instead of asking, and stores no approval: an
 * incognito chat keeps its script out of the database.
 */
final class CodeRunChatPlanApprovalTest extends TestCase
{
    private const CANNOT_ASK = 'I cannot do that. This step needs your approval first, and a step in a task plan cannot ask for it. Nothing ran.';

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function chatOptions(): iterable
    {
        yield 'chat' => [[]];
        yield 'incognito chat' => [['incognito' => true]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('chatOptions')]
    public function testAChatPlanStepThatWouldAskRefusesAndStoresNothing(array $options): void
    {
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::never())->method('request');
        $runs = $this->createMock(ComputeRunRepository::class);
        $runs->expects(self::never())->method('save');

        $result = $this->runner($approvals, $runs)->run(
            new TaskNode('n1', Capability::CodeRun, params: ['script' => 'print("secret")']),
            new NodeContext($this->message(), [], 7, [], $options),
        );

        self::assertFalse($result->isWaitingApproval());
        self::assertFalse($result->isSuccessful());
        self::assertSame(self::CANNOT_ASK, $result->error);
    }

    public function testASavedTaskStepStillWaitsForItsApproval(): void
    {
        $approval = $this->createStub(Approval::class);
        $approval->method('getId')->willReturn(44);
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::once())->method('request')->willReturn($approval);

        $result = $this->runner($approvals, $this->createStub(ComputeRunRepository::class))->run(
            new TaskNode('n1', Capability::CodeRun, params: ['script' => 'print(1)']),
            new NodeContext($this->message(), [], 7, [], ['saved_task' => true, 'saved_task_run_id' => 12]),
        );

        self::assertTrue($result->isWaitingApproval());
        self::assertSame(44, $result->metadata['approval_id']);
    }

    private function runner(ApprovalService $approvals, ComputeRunRepository $runs): CodeRunRunner
    {
        $compute = $this->createStub(ComputeConfig::class);
        $compute->method('isEnabled')->willReturn(true);
        $compute->method('policyInteractive')->willReturn(ComputeConfig::POLICY_APPROVE);
        $compute->method('policyUnattended')->willReturn(ComputeConfig::POLICY_APPROVE);
        $compute->method('clampLimits')->willReturn(['timeoutSec' => 10, 'memoryMb' => 512, 'cpu' => 1.0, 'pids' => 128, 'outputMb' => 50]);
        $tools = $this->createStub(ToolsConfig::class);
        $tools->method('isApprovalsEnabled')->willReturn(true);
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn(new ToolDescriptor('code_run', 'File work', '', [], SideEffect::Write, ToolSource::Compute, 0));
        $policy = new ApprovalPolicy(
            $tools,
            $this->createStub(GroupPolicyProviderInterface::class),
            $this->createStub(AssistantPolicyProviderInterface::class),
            $compute,
        );
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        return new CodeRunRunner(
            $compute,
            $this->createStub(ComputeClient::class),
            $this->createStub(ComputeArtefactStore::class),
            $runs,
            $this->createStub(FileRepository::class),
            $users,
            $this->createStub(RateLimitService::class),
            new NullLogger(),
            '/tmp',
            new ToolExecutionGate($tools, $registry, $policy, $approvals, ApprovalsTranslator::create()),
        );
    }

    private function message(): Message
    {
        $message = $this->createStub(Message::class);
        $message->method('getId')->willReturn(3);

        return $message;
    }
}
