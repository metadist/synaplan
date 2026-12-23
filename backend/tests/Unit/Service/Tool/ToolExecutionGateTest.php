<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalsTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolExecutionGateTest extends TestCase
{
    public function testRequireApprovalLiftsAutoToApproveAndRequestsOne(): void
    {
        $approval = $this->createStub(Approval::class);
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::once())->method('request')->willReturn($approval);

        $gate = $this->gate(PolicyOutcome::Auto, $approvals);
        $decision = $gate->inspect(7, 'code_run', [], $this->createStub(User::class), PolicyContext::Unattended, 'chat', null, true, 'assistant:1', null, true);

        self::assertSame(PolicyOutcome::Approve, $decision['outcome']);
        self::assertSame($approval, $decision['approval']);
    }

    public function testRequireApprovalNeverLiftsBlock(): void
    {
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::never())->method('request');

        $decision = $this->gate(PolicyOutcome::Block, $approvals)
            ->inspect(7, 'code_run', [], $this->createStub(User::class), PolicyContext::Interactive, 'chat', requireApproval: true);

        self::assertSame(PolicyOutcome::Block, $decision['outcome']);
        self::assertNotNull($decision['refusal']);
    }

    public function testWithoutRequireApprovalAutoStaysAuto(): void
    {
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::never())->method('request');

        $decision = $this->gate(PolicyOutcome::Auto, $approvals)
            ->inspect(7, 'code_run', [], $this->createStub(User::class), PolicyContext::Interactive, 'chat');

        self::assertSame(PolicyOutcome::Auto, $decision['outcome']);
    }

    public function testAChatToolSetToApproveOpensAnApprovalAndWaits(): void
    {
        $approval = $this->createStub(Approval::class);
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::once())->method('request')->willReturn($approval);

        $decision = $this->gate(PolicyOutcome::Approve, $approvals)
            ->inspect(7, 'mcp:1:search', [], $this->createStub(User::class), PolicyContext::Interactive, 'chat:11');

        self::assertSame(PolicyOutcome::Approve, $decision['outcome']);
        self::assertSame($approval, $decision['approval']);
    }

    public function testACallThatWouldAskIsRefusedWhenTheCallerCannotAskAndNoApprovalIsStored(): void
    {
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::never())->method('request');
        $actor = $this->createStub(User::class);

        $policyAsks = $this->gate(PolicyOutcome::Approve, $approvals)
            ->inspect(7, 'code_run', ['code' => 'print(1)'], $actor, PolicyContext::Interactive, 'chat:11', mayAsk: false);
        $egressAsks = $this->gate(PolicyOutcome::Auto, $approvals)
            ->inspect(7, 'code_run', ['code' => 'print(1)'], $actor, PolicyContext::Interactive, 'chat:11', requireApproval: true, mayAsk: false);
        $runs = $this->gate(PolicyOutcome::Auto, $approvals)
            ->inspect(7, 'code_run', ['code' => 'print(1)'], $actor, PolicyContext::Interactive, 'chat:11', mayAsk: false);

        foreach ([$policyAsks, $egressAsks] as $refused) {
            self::assertSame(PolicyOutcome::Block, $refused['outcome']);
            self::assertNull($refused['approval']);
            self::assertSame('I cannot do that. This step needs your approval first, and a step in a task plan cannot ask for it. Nothing ran.', $refused['refusal']);
        }
        self::assertSame(PolicyOutcome::Auto, $runs['outcome'], 'a call that does not ask still runs');
    }

    public function testABlockNeverOpensAnApproval(): void
    {
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::never())->method('request');

        $decision = $this->gate(PolicyOutcome::Block, $approvals)
            ->inspect(7, 'mcp:1:search', [], $this->createStub(User::class), PolicyContext::Interactive, 'chat:11');

        self::assertSame(PolicyOutcome::Block, $decision['outcome']);
    }

    /**
     * The step's own setting is the person's, so the refusal names the step
     * and not an administrator, whether approvals are on or off.
     */
    #[DataProvider('ownBlockRefusals')]
    public function testAStepSetToBlockIsRefusedForItsOwnSetting(bool $approvalsOn, string $locale, string $refusal): void
    {
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::never())->method('request');
        $actor = $this->createStub(User::class);
        $actor->method('getLocale')->willReturn($locale);

        $decision = $this->gate(PolicyOutcome::Block, $approvals, $approvalsOn)
            ->inspect(7, 'code_run', [], $actor, PolicyContext::Unattended, 'task_run:1:n1', nodeApproval: 'block');

        self::assertSame(PolicyOutcome::Block, $decision['outcome']);
        self::assertSame($refusal, $decision['refusal']);
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function ownBlockRefusals(): iterable
    {
        foreach (['approvals on' => true, 'approvals off' => false] as $name => $approvalsOn) {
            yield $name.', English' => [$approvalsOn, 'en', 'I cannot do that. This step is set to never run this tool.'];
            yield $name.', German' => [$approvalsOn, 'de', 'Das kann ich nicht tun. Dieser Schritt ist so eingestellt, dass er dieses Tool nie ausführt.'];
        }
    }

    public function testABlockTheStepDidNotSetNamesTheAdministrator(): void
    {
        $decision = $this->gate(PolicyOutcome::Block, $this->createStub(ApprovalService::class))
            ->inspect(7, 'code_run', [], $this->createStub(User::class), PolicyContext::Unattended, 'task_run:1:n1', nodeApproval: 'approve');

        self::assertSame('I cannot do that. An administrator has turned this off.', $decision['refusal']);
    }

    public function testTheToolIsLookedUpWithinTheCallersRegistryContext(): void
    {
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isApprovalsEnabled')->willReturn(true);
        $registry = $this->createMock(ToolRegistry::class);
        $registry->expects(self::once())->method('get')->with(7, 'mcp:95:search', ['mcpServerIds' => [95]])
            ->willReturn(new ToolDescriptor('mcp:95:search', 'search', '', [], SideEffect::Read, ToolSource::Mcp, 7));
        $policy = $this->createStub(ApprovalPolicy::class);
        $policy->method('decide')->willReturn(PolicyOutcome::Auto);

        $decision = (new ToolExecutionGate($config, $registry, $policy, $this->createStub(ApprovalService::class), ApprovalsTranslator::create()))
            ->inspect(7, 'mcp:95:search', [], $this->createStub(User::class), PolicyContext::Interactive, 'hub:x', registryContext: ['mcpServerIds' => [95]]);

        self::assertSame(PolicyOutcome::Auto, $decision['outcome']);
    }

    public function testAnApprovedCallRunsWithoutAskingAgainButNotPastABlockThatHoldsNow(): void
    {
        $approvals = $this->createMock(ApprovalService::class);
        $approvals->expects(self::never())->method('request');

        $asks = $this->gate(PolicyOutcome::Approve, $approvals)
            ->inspect(7, 'code_run', [], $this->createStub(User::class), PolicyContext::Interactive, 'hub:x', alreadyApproved: true);
        $blocked = $this->gate(PolicyOutcome::Block, $approvals)
            ->inspect(7, 'code_run', [], $this->createStub(User::class), PolicyContext::Interactive, 'hub:x', alreadyApproved: true);

        self::assertSame(PolicyOutcome::Auto, $asks['outcome'], 'the approval stands for the ask');
        self::assertSame(PolicyOutcome::Block, $blocked['outcome'], 'a block added after the approval holds');
        self::assertSame('I cannot do that. An administrator has turned this off.', $blocked['refusal']);
    }

    /**
     * A skill that is off for the account is refused before the policy is
     * asked whether to run it, also while approvals are off and for a call
     * approved earlier. The refusal names who switched it off.
     */
    public function testASkillThatIsOffIsRefusedBeforeThePolicyDecidesAlsoWithApprovalsOff(): void
    {
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isApprovalsEnabled')->willReturn(false);
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn(new ToolDescriptor('skill:calendar_event', 'calendar_event', '', [], SideEffect::Write, ToolSource::Skill, 0));
        $policy = $this->createMock(ApprovalPolicy::class);
        $policy->method('skillOffReason')->willReturn(ApprovalPolicy::REASON_ADMINISTRATOR);
        $policy->expects(self::never())->method('decide');
        $gate = new ToolExecutionGate($config, $registry, $policy, $this->createStub(ApprovalService::class), ApprovalsTranslator::create());

        foreach ([false, true] as $alreadyApproved) {
            $decision = $gate->inspect(7, 'skill:calendar_event', [], $this->createStub(User::class), PolicyContext::Interactive, 'chat', alreadyApproved: $alreadyApproved);

            self::assertSame(PolicyOutcome::Block, $decision['outcome']);
            self::assertSame('I cannot do that. An administrator has turned this off.', $decision['refusal']);
        }
    }

    public function testTheOffCheckByNameDoesNotLoadTheRegistry(): void
    {
        $registry = $this->createMock(ToolRegistry::class);
        $registry->expects(self::never())->method(self::anything());
        $policy = $this->createStub(ApprovalPolicy::class);
        $policy->method('skillOffReason')->willReturn(ApprovalPolicy::REASON_OWNER);
        $gate = new ToolExecutionGate($this->createStub(ToolsConfig::class), $registry, $policy, $this->createStub(ApprovalService::class), ApprovalsTranslator::create());

        self::assertStringContainsString('/skills', (string) $gate->switchedOffRefusal(7, 'skill:email_me', 'en'));
        self::assertNull($gate->switchedOffRefusal(7, 'mcp:1:search', 'en'));
        self::assertNull($gate->switchedOffRefusal(7, 'skill:share_link', 'en'));
    }

    public function testApprovalsEnabledMirrorsToolsConfig(): void
    {
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isApprovalsEnabled')->willReturn(false);
        $gate = new ToolExecutionGate(
            $config,
            $this->createStub(ToolRegistry::class),
            $this->createStub(ApprovalPolicy::class),
            $this->createStub(ApprovalService::class),
            ApprovalsTranslator::create(),
        );

        self::assertFalse($gate->approvalsEnabled(7));
    }

    private function gate(PolicyOutcome $policySays, ApprovalService $approvals, bool $approvalsOn = true): ToolExecutionGate
    {
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isApprovalsEnabled')->willReturn($approvalsOn);

        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn(
            new ToolDescriptor('code_run', 'File work', '', [], SideEffect::Write, ToolSource::Compute, 0),
        );

        $policy = $this->createStub(ApprovalPolicy::class);
        $policy->method('decide')->willReturn($policySays);

        return new ToolExecutionGate($config, $registry, $policy, $approvals, ApprovalsTranslator::create());
    }
}
