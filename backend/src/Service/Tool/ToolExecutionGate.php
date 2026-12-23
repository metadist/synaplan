<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Service\Mcp\Notion\NotionWriteGuard;
use App\Service\Mcp\Permissions\McpPermissionsPath;
use App\Service\Tool\Exception\ToolNotRegisteredException;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\McpToolMeta;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Policy\PolicyOutcome;
use App\Service\Tool\Policy\SkillChoices;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Single decision point the four execution loops call before running a tool.
 *
 * A refusal from inspect() is written in the actor's account language: it
 * reaches the person as it is (the chat reply after an approval) as well as
 * the model.
 */
final readonly class ToolExecutionGate
{
    /**
     * Refusal when an authored Saved Task step pins `params.approval = block`.
     * Applies even while the approvals flag is off — a step can only tighten.
     * English text of `approval.refusal.node_block`. A caller that has a gate
     * uses {@see refusal} instead, which writes it in the account language.
     */
    public const NODE_BLOCK_REFUSAL = 'I cannot do that. This step is set to never run this tool.';

    public function __construct(
        private ToolsConfig $toolsConfig,
        private ToolRegistry $registry,
        private ApprovalPolicy $approvalPolicy,
        private ApprovalService $approvalService,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Whether {@see inspect} can hand back a pending approval at all. While the
     * approvals flag is off the gate answers Auto for everything but a node
     * block, an MCP connection's block and a skill that is off for the
     * account, so a caller that MUST have a human in the loop has to refuse
     * instead of calling inspect().
     */
    public function approvalsEnabled(int $userId): bool
    {
        return $this->toolsConfig->isApprovalsEnabled($userId);
    }

    /**
     * @param array<string, mixed>      $args
     * @param array<string, mixed>|null $assistantTools
     * @param bool                      $requireApproval when true an Auto outcome is lifted to Approve — the
     *                                                   caller needs a human in the loop regardless of
     *                                                   always-allow rules or `allowUnattended`; Block still wins.
     *                                                   Meaningless while approvals are off: check
     *                                                   {@see approvalsEnabled} first and refuse.
     * @param array<string, mixed>      $registryContext narrows the tools the call is looked up among
     * @param bool                      $mayAsk          false when the caller cannot come back to an approved call:
     *                                                   a call that would ask is refused, and no approval is opened
     *
     * @return array{outcome: PolicyOutcome, descriptor: ToolDescriptor, approval: Approval|null, refusal: string|null}
     */
    public function inspect(
        int $userId,
        string $toolName,
        array $args,
        User $actor,
        PolicyContext $context,
        string $requestedBy,
        ?array $assistantTools = null,
        bool $allowUnattended = false,
        ?string $assistantKey = null,
        ?string $nodeApproval = null,
        bool $requireApproval = false,
        ?array $resolvedRequest = null,
        bool $alreadyApproved = false,
        ?string $forcedRefusal = null,
        array $registryContext = [],
        bool $mayAsk = true,
    ): array {
        $descriptor = $this->registry->get($userId, $toolName, $registryContext);
        if (null === $descriptor && null !== $forcedRefusal && '' !== $forcedRefusal) {
            $descriptor = new ToolDescriptor($toolName, $toolName, '', [], SideEffect::Write, ToolSource::Mcp, $userId);
        }
        if (null === $descriptor) {
            throw new ToolNotRegisteredException($toolName);
        }

        if (null !== $forcedRefusal && '' !== $forcedRefusal) {
            return $this->refused($descriptor, $forcedRefusal);
        }

        $nodeOverride = PolicyOutcome::tryFrom((string) $nodeApproval);
        $locale = $actor->getLocale();

        // An MCP connection's Block and a skill that is off for the account hold
        // in every path, also with approvals off and for a call approved earlier.
        $standing = $this->skillOffRefusal($descriptor, $userId, $locale)
            ?? $this->mcpStandingRefusal($descriptor, $args, $userId, $alreadyApproved, $locale);
        if (null !== $standing) {
            return $this->refused($descriptor, $standing);
        }

        // An approval spares asking again, never a Block that holds now (a
        // group policy, the instance default or the agent changed since).
        if ($alreadyApproved && PolicyOutcome::Block !== $nodeOverride) {
            $deletesContent = $this->deletesContent($descriptor, $args);
            $now = $this->approvalPolicy->decide($this->classedForCall($descriptor, $deletesContent), $userId, $context, $assistantTools, $allowUnattended, $assistantKey, $nodeOverride, $deletesContent);
            if (PolicyOutcome::Block === $now) {
                return $this->refused($descriptor, $this->refusal('admin_off', $locale));
            }
        }

        if ($alreadyApproved || !$this->toolsConfig->isApprovalsEnabled($userId)) {
            $blocked = PolicyOutcome::Block === $nodeOverride;

            return [
                'outcome' => $blocked ? PolicyOutcome::Block : PolicyOutcome::Auto,
                'descriptor' => $descriptor,
                'approval' => null,
                'refusal' => $blocked ? $this->refusal('node_block', $locale) : null,
            ];
        }

        $deletesContent = $this->deletesContent($descriptor, $args);
        $descriptor = $this->classedForCall($descriptor, $deletesContent);
        $outcome = $this->approvalPolicy->decide(
            $descriptor,
            $userId,
            $context,
            $assistantTools,
            $allowUnattended,
            $assistantKey,
            $nodeOverride,
            $deletesContent,
        );
        if ($requireApproval && PolicyOutcome::Auto === $outcome) {
            $outcome = PolicyOutcome::Approve;
        }
        if (PolicyOutcome::Block === $outcome || (PolicyOutcome::Approve === $outcome && !$mayAsk)) {
            return $this->refused($descriptor, $this->refusal($this->refusalKey($outcome, $nodeOverride), $locale));
        }

        if (PolicyOutcome::Approve === $outcome) {
            $approval = $this->approvalService->request($descriptor, $args, $requestedBy, $actor, $resolvedRequest);

            return [
                'outcome' => $outcome,
                'descriptor' => $descriptor,
                'approval' => $approval,
                'refusal' => null,
            ];
        }

        return [
            'outcome' => $outcome,
            'descriptor' => $descriptor,
            'approval' => null,
            'refusal' => null,
        ];
    }

    /**
     * The refusal for a skill that is off for the account, or null when it is
     * on: its owner switched it off, or an administrator, a group or the
     * environment did. For a caller that decides without {@see inspect}: a
     * chat step runs a write skill without asking, and "off" has to hold
     * there as well. It decides from the tool's name and never loads the
     * registry, so such a step does not wait for a connected MCP server.
     */
    public function switchedOffRefusal(int $userId, string $toolName, string $locale): ?string
    {
        $capability = SkillChoices::capabilityOfName($toolName);

        return null === $capability ? null : $this->skillOffRefusal(SkillChoices::toolFor($capability), $userId, $locale);
    }

    private function skillOffRefusal(ToolDescriptor $descriptor, int $userId, string $locale): ?string
    {
        $reason = $this->approvalPolicy->skillOffReason($descriptor, $userId);

        return null === $reason ? null : $this->refusal($reason, $locale);
    }

    /**
     * @return array{outcome: PolicyOutcome, descriptor: ToolDescriptor, approval: Approval|null, refusal: string|null}
     */
    private function refused(ToolDescriptor $descriptor, string $refusal): array
    {
        return [
            'outcome' => PolicyOutcome::Block,
            'descriptor' => $descriptor,
            'approval' => null,
            'refusal' => $refusal,
        ];
    }

    /**
     * A call that deletes content is a destructive call, whatever the tool's
     * class: policy, approval and audit see it as such, and its approval
     * offers no "always allow".
     */
    private function classedForCall(ToolDescriptor $descriptor, bool $deletesContent): ToolDescriptor
    {
        if (!$deletesContent || SideEffect::Destructive === $descriptor->sideEffect) {
            return $descriptor;
        }

        return new ToolDescriptor(
            $descriptor->name,
            $descriptor->title,
            $descriptor->description,
            $descriptor->inputSchema,
            SideEffect::Destructive,
            $descriptor->source,
            $descriptor->ownerId,
            $descriptor->policyException,
            $descriptor->meta,
        );
    }

    /**
     * Who refused: a Block the step carries is its owner's own setting, any
     * other Block comes from an administrator, a group or the agent.
     */
    private function refusalKey(PolicyOutcome $outcome, ?PolicyOutcome $nodeOverride): string
    {
        return match (true) {
            PolicyOutcome::Block !== $outcome => 'cannot_ask',
            PolicyOutcome::Block === $nodeOverride => 'node_block',
            default => 'admin_off',
        };
    }

    /**
     * @param array<string, mixed> $args
     */
    private function mcpStandingRefusal(ToolDescriptor $descriptor, array $args, int $userId, bool $alreadyApproved, string $locale): ?string
    {
        $connection = $this->approvalPolicy->connectionOutcome($descriptor);
        if (null === $connection) {
            return null;
        }
        $label = is_string($descriptor->meta['tool'] ?? null) ? $descriptor->meta['tool'] : $descriptor->title;
        if (PolicyOutcome::Block === $connection) {
            return $this->refusal('connection_block', $locale, ['%tool%' => $label]).$this->permissionsHint($descriptor, $locale);
        }
        $asks = PolicyOutcome::Approve === $connection || $this->deletesContent($descriptor, $args);
        if ($asks && !$alreadyApproved && !$this->toolsConfig->isApprovalsEnabled($userId)) {
            return $this->refusal('approvals_off', $locale, ['%tool%' => $label]).$this->permissionsHint($descriptor, $locale);
        }

        return null;
    }

    /**
     * A markdown link to the connection's permissions, so a refusal says where
     * to change it. Empty when the descriptor does not name its connection.
     */
    private function permissionsHint(ToolDescriptor $descriptor, string $locale): string
    {
        $serverId = $descriptor->meta['serverId'] ?? null;
        $url = $descriptor->meta[McpToolMeta::SERVER_URL] ?? null;
        if (!is_int($serverId) || $serverId <= 0 || !is_string($url)) {
            return '';
        }

        return ' '.$this->permissionsLink($serverId, $url, $locale);
    }

    /**
     * The markdown link a refusal ends with when the permissions of one
     * connection are what refused.
     */
    public function permissionsLink(int $serverId, string $serverUrl, string $locale): string
    {
        return sprintf('[%s](%s)', $this->refusal('change_permission', $locale), McpPermissionsPath::for($serverId, $serverUrl));
    }

    /**
     * A sentence under `approval.refusal` of the `approvals` catalog. Public
     * for the steps that refuse before or outside {@see inspect}: they reach
     * the same person and are written in the same language.
     *
     * @param array<string, string> $parameters
     */
    public function refusal(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans('approval.refusal.'.$key, $parameters, 'approvals', $locale);
    }

    /**
     * @param array<string, mixed> $args
     */
    private function deletesContent(ToolDescriptor $descriptor, array $args): bool
    {
        if (ToolSource::Mcp !== $descriptor->source) {
            return false;
        }
        $url = $descriptor->meta[McpToolMeta::SERVER_URL] ?? null;
        $tool = $descriptor->meta['tool'] ?? null;
        if (!is_string($url) || !is_string($tool)) {
            return false;
        }

        return null !== NotionWriteGuard::contentDeletion($url, $tool, $args);
    }
}
