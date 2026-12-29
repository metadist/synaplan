<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Tool\Execution\GateRequest;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;

/**
 * The approval every send of a run passes (§0 #187): the policy decides
 * before anything leaves the chat, the person approves on the card or has
 * chosen "Always allow", and the call that runs after an approval sends
 * what was approved, whatever the model writes the second time.
 */
final readonly class ChatRunSendGate
{
    public const ASKS_IN_INCOGNITO = 'This step needs the person\'s approval, and an incognito chat cannot ask for one. Nothing ran; tell the person to turn off incognito for this.';

    public const NOT_AS_GUEST = 'This step sends something on someone\'s behalf, and a guest has no account to send from. Nothing ran; tell the person to sign in for this.';

    public function __construct(
        private ToolRegistry $registry,
        private ToolInvoker $invoker,
        private ChatRunApprovals $approvals,
        private ?ApprovalPolicy $policy = null,
        private ?ToolExecutionGate $executionGate = null,
    ) {
    }

    /**
     * The refusal for a skill that is off for the person, or null when it is
     * on. For a send that is decided as another tool: a Notion save is
     * decided as the connection's own tool, and "off" on the Skills page has
     * to hold for it as well. An approved call that meets it did not run.
     */
    public function switchedOff(ChatRunScope $scope, string $skill, ?int $approvalId = null): ?ChatToolResult
    {
        $refusal = $this->executionGate?->switchedOffRefusal((int) $scope->user->getId(), $skill, $scope->user->getLocale());
        if (null === $refusal) {
            return null;
        }
        $this->gone($approvalId);

        return ChatToolResult::failed($refusal)->shownAs($refusal);
    }

    public function descriptor(int $userId, string $tool): ?ToolDescriptor
    {
        return $userId > 0 ? $this->registry->get($userId, $tool) : null;
    }

    /**
     * The arguments a call runs with: the approved ones after an approval,
     * the model's otherwise.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>|ChatToolResult the arguments, or what the run is told when there is nothing to run
     */
    public function arguments(ChatRunState $state, string $tool, array $args, ?int $approvalId): array|ChatToolResult
    {
        if (null === $approvalId) {
            return $args;
        }
        $approved = $this->approvals->approvedArgs($approvalId, $state, $tool);
        if (null === $approved) {
            return $this->approvals->notRun($approvalId, $state, $tool);
        }

        return $approved;
    }

    /**
     * Asks the approval policy before anything is sent. An approved call is
     * checked again: an approval spares the question, never a block set since.
     *
     * @param array<string, mixed> $shown         what the approval card shows and what runs once approved
     * @param bool                 $asksEveryTime the call asks even when the tool is set to run without asking
     *
     * @return ChatToolResult|null the wait or the refusal, or null when the call may run now
     */
    public function decide(ChatRunScope $scope, ChatRunState $state, ToolDescriptor $descriptor, array $shown, bool $approved, string $unavailable, bool $asksEveryTime = false): ?ChatToolResult
    {
        if ($scope->isGuest()) {
            // Every guest shares one account: nothing is sent from it, asked or not.
            return ChatToolResult::failed(self::NOT_AS_GUEST);
        }
        if ($scope->isIncognito()) {
            return $this->withoutAsking($scope, $descriptor, $asksEveryTime);
        }
        $requestedBy = ChatRunApprovals::requestedBy($state->runId);
        $outcome = $this->invoker->invoke($descriptor, new ToolInvocation(
            $descriptor->name,
            $shown,
            new ToolCaller($state->userId, ToolChannel::CHAT, requestId: $requestedBy),
            decision: new GateRequest($scope->user, PolicyContext::Interactive, $requestedBy, requireApproval: $asksEveryTime && !$approved, assistantKey: ChatRunApprovals::ASSISTANT_KEY, alreadyApproved: $approved),
            decideOnly: true,
            user: $scope->user,
        ));
        if (ToolOutcomeKind::NeedsApproval === $outcome->kind && null !== $outcome->approvalId) {
            return ChatToolResult::waitsFor($outcome->approvalId);
        }
        if (ToolOutcomeKind::Done !== $outcome->kind) {
            // A refusal of the policy is written for the person; the other text is for the model.
            return '' !== $outcome->resultText ? ChatToolResult::failed($outcome->resultText)->shownAs($outcome->resultText) : ChatToolResult::failed($unavailable);
        }

        return null;
    }

    /**
     * An incognito run cannot ask: an approval would keep the call's
     * arguments. It runs only what the person's policy runs without asking.
     */
    private function withoutAsking(ChatRunScope $scope, ToolDescriptor $descriptor, bool $asksEveryTime): ?ChatToolResult
    {
        $outcome = $asksEveryTime || null === $this->policy
            ? PolicyOutcome::Approve
            : $this->policy->decide($descriptor, (int) $scope->user->getId(), PolicyContext::Interactive, assistantKey: ChatRunApprovals::ASSISTANT_KEY);

        return PolicyOutcome::Auto === $outcome ? null : ChatToolResult::failed(self::ASKS_IN_INCOGNITO);
    }

    /**
     * The tool of an approved call is gone (switched off or removed since):
     * the card says the call did not run.
     */
    public function gone(?int $approvalId): void
    {
        if (null !== $approvalId) {
            $this->approvals->executed($approvalId, false);
        }
    }

    /** Records how a send ended, for the approval and for the tool log. */
    public function ran(ToolDescriptor $descriptor, ChatRunState $state, bool $ok, int $began, ?int $approvalId): void
    {
        if (null !== $approvalId) {
            $this->approvals->executed($approvalId, $ok);
        }
        $this->invoker->recordRan($descriptor, $state->userId, ChatRunApprovals::requestedBy($state->runId), $ok ? ToolOutcomeKind::Done : ToolOutcomeKind::Failed, intdiv(hrtime(true) - $began, 1_000_000), $approvalId);
    }

    /**
     * file_ids as a list of positive integers; a number written as text counts.
     *
     * @return list<int>
     */
    public static function ids(mixed $raw): array
    {
        $ids = [];
        foreach (\is_array($raw) ? $raw : [$raw] as $value) {
            if (\is_int($value) || (\is_string($value) && ctype_digit($value))) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /** A name a person gave a connection, as one short line that cannot close a quote. */
    public static function label(string $label, string $fallback, int $chars = 60): string
    {
        $label = (string) preg_replace('/[\x00-\x1F\x7F"<>`]+/u', ' ', $label);
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));

        return '' === $label ? $fallback : mb_substr($label, 0, $chars);
    }
}
