<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Approval;
use App\Entity\User;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\SavedTask\Graph\StepInputResolver;
use App\Service\Tool\ApprovalArgs;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\Source\SkillToolSource;
use App\Service\Tool\ToolRegistry;

/**
 * Whether a step may still run with the approval it waited for: the owner
 * approved this tool with these arguments, and the task or the rules may have
 * changed since. The policy is asked again and is never loosened here.
 */
final readonly class ApprovedStepCheck
{
    public function __construct(
        private ToolRegistry $registry,
        private ApprovalPolicy $policy,
        private StepInputResolver $inputs,
        private SavedTaskResumeReply $reply,
        private ApprovalArgs $args,
    ) {
    }

    public function knowsTool(Approval $approval): bool
    {
        return null !== $this->registry->get($approval->getOwnerId(), $approval->getTool());
    }

    /**
     * What the owner approved, for a step {@see refusal} lets run.
     *
     * @return array<string, mixed>
     */
    public function approvedArgs(Approval $approval): array
    {
        return $this->args->open($approval) ?? throw new \LogicException('The arguments of this approval cannot be read');
    }

    /**
     * Why the step may not run, in the owner's account language, or null.
     */
    public function refusal(?TaskNode $node, NodeContext $context, Approval $approval, User $owner): ?string
    {
        if (null === $node) {
            return $this->reply->refusal($owner, 'approval_mismatch');
        }
        $approved = $this->args->open($approval);
        if (null === $approved) {
            return $this->reply->refusal($owner, 'approval_args_lost');
        }
        if (Capability::ToolCall === $node->capability) {
            return $this->toolRefusal($node, $context, $approval, $approved, $owner);
        }
        if (str_starts_with($approval->getTool(), 'skill:') && SkillToolSource::nameFor($node->capability) !== $approval->getTool()) {
            return $this->reply->refusal($owner, 'approval_mismatch');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $approved
     */
    private function toolRefusal(TaskNode $node, NodeContext $context, Approval $approval, array $approved, User $owner): ?string
    {
        $toolName = is_string($node->params['tool'] ?? null) ? trim($node->params['tool']) : '';
        if ($toolName !== $approval->getTool()) {
            return $this->reply->refusal($owner, 'approval_mismatch');
        }
        $rawInputs = is_array($node->params['inputs'] ?? null) ? $node->params['inputs'] : $node->inputs;
        $args = $this->inputs->resolveAll($rawInputs, $context);
        if ($this->argsDiffer($args, $approved)) {
            return $this->reply->refusal($owner, 'approval_mismatch');
        }
        $descriptor = $this->registry->get($approval->getOwnerId(), $toolName);
        if (null === $descriptor) {
            return $this->reply->missingTool($owner, $toolName);
        }
        $override = PolicyOutcome::tryFrom((string) ($node->params['approval'] ?? ''));
        $outcome = $this->policy->decide(
            $descriptor,
            $approval->getOwnerId(),
            PolicyContext::Unattended,
            null,
            false,
            null,
            $override,
        );
        if (PolicyOutcome::Block === $outcome) {
            return $this->reply->refusal($owner, PolicyOutcome::Block === $override ? 'node_block' : 'admin_off');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private function argsDiffer(array $left, array $right): bool
    {
        return json_encode($this->normalizeArgs($left)) !== json_encode($this->normalizeArgs($right));
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function normalizeArgs(array $args): array
    {
        foreach ($args as $key => $value) {
            if (is_array($value)) {
                $args[$key] = $this->normalizeArgs($this->stringKeyed($value));
            }
        }
        ksort($args);

        return $args;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<string, mixed>
     */
    private function stringKeyed(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }
}
