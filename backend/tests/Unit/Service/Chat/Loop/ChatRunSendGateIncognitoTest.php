<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunSendGate;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * An incognito run cannot ask for an approval: the approval row would keep
 * the call's arguments. It runs only what the person's policy runs without
 * asking, and refuses the rest without creating anything.
 */
final class ChatRunSendGateIncognitoTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

    public function testWhatThePolicyRunsWithoutAskingRuns(): void
    {
        self::assertNull($this->gate(PolicyOutcome::Auto)->decide($this->scope(), $this->state(), $this->descriptor(), [], false, 'x'));
    }

    public function testWhatWouldAskIsRefusedAndNoApprovalIsMade(): void
    {
        foreach ([PolicyOutcome::Approve, PolicyOutcome::Block] as $outcome) {
            $result = $this->gate($outcome)->decide($this->scope(), $this->state(), $this->descriptor(), ['text' => 'secret'], false, 'x');

            self::assertNotNull($result, $outcome->name);
            self::assertTrue($result->failed);
            self::assertSame(ChatRunSendGate::ASKS_IN_INCOGNITO, $result->text);
        }
    }

    public function testACallThatAsksEveryTimeIsRefusedEvenWhenThePolicyWouldRunIt(): void
    {
        $result = $this->gate(PolicyOutcome::Auto)->decide($this->scope(), $this->state(), $this->descriptor(), [], false, 'x', true);

        self::assertSame(ChatRunSendGate::ASKS_IN_INCOGNITO, $result?->text);
    }

    public function testWithoutAPolicyNothingRuns(): void
    {
        $gate = new ChatRunSendGate($this->createStub(ToolRegistry::class), $this->invoker(), new ChatRunApprovals($this->approvals(), new MockClock(), ApprovalArgsFactory::create()));

        self::assertSame(ChatRunSendGate::ASKS_IN_INCOGNITO, $gate->decide($this->scope(), $this->state(), $this->descriptor(), [], false, 'x')?->text);
    }

    public function testAGuestSendsNothingEvenWhatThePolicyWouldRun(): void
    {
        $scope = new ChatRunScope(RegistryChatRunToolboxTest::guest(), null, null);

        $result = $this->gate(PolicyOutcome::Auto)->decide($scope, $this->state(), $this->descriptor(), ['text' => 'hi'], true, 'x');

        self::assertTrue($result?->failed);
        self::assertSame(ChatRunSendGate::NOT_AS_GUEST, $result->text);
    }

    private function gate(PolicyOutcome $outcome): ChatRunSendGate
    {
        $policy = $this->createStub(ApprovalPolicy::class);
        $policy->method('decide')->willReturn($outcome);

        return new ChatRunSendGate($this->createStub(ToolRegistry::class), $this->invoker(), new ChatRunApprovals($this->approvals(), new MockClock(), ApprovalArgsFactory::create()), $policy);
    }

    private function invoker(): ToolInvoker
    {
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::never())->method('invoke');

        return $invoker;
    }

    private function approvals(): ApprovalRepository
    {
        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->expects(self::never())->method(self::anything());

        return $approvals;
    }

    private function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor('code_run', 'code_run', 'x', ['type' => 'object'], SideEffect::Write, ToolSource::Builtin, 7);
    }

    private function scope(): ChatRunScope
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return ChatRunScope::incognito($user, str_repeat('a', 64), []);
    }

    private function state(): ChatRunState
    {
        $state = new ChatRunState(self::RUN_ID, 7, 0, null, null, null, 'en', '', [], 1);
        $state->incognito = str_repeat('a', 64);

        return $state;
    }
}
