<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Service\Hub\HubApprovals;
use App\Service\Iam\AuditLogWriter;
use App\Service\Tool\Policy\SkillChoices;
use App\Service\Tool\Source\ChatRunSendToolSource;

final readonly class ApprovalService
{
    /** The "Always allow" key of the web chat's runs; their approvals are requested as `chat_run:<run>`. */
    public const CHAT_RUN_KEY = 'chat_run';
    private const CHAT_RUN_PREFIX = 'chat_run:';

    public function __construct(
        private ApprovalRepository $approvals,
        private ApprovalArgsRedactor $redactor,
        private ApprovalArgs $args,
        private ToolsConfig $toolsConfig,
        private ApprovalRealtimeNotifier $realtime,
        private AuditLogWriter $auditLogWriter,
        private ApprovalRow $row,
        private ?ApprovalNoticeMail $notice = null,
        private ?ChatApprovalContinuationService $continuation = null,
    ) {
    }

    /**
     * Opens an approval for one call. The card, the mails and the events get
     * the masked arguments; the call itself runs with the ones given here
     * ({@see ApprovalArgs}).
     *
     * @param array<string, mixed>      $args
     * @param array<string, mixed>|null $resolvedRequest method, url, masked headers, body
     */
    public function request(ToolDescriptor $tool, array $args, string $requestedBy, User $owner, ?array $resolvedRequest = null): Approval
    {
        $expiresAt = time() + ($this->toolsConfig->approvalExpiryHours((int) $owner->getId()) * 3600);
        $approval = new Approval(
            (int) $owner->getId(),
            $requestedBy,
            $tool->name,
            $tool->sideEffect->value,
            $expiresAt,
        );
        $redacted = $this->redactor->redact($args);
        $maskedRequest = ApprovalArgsRedactor::request($resolvedRequest);
        if (null !== $maskedRequest) {
            $redacted[Approval::ARGS_RESOLVED_REQUEST] = $maskedRequest;
        }
        $approval->setArgs($redacted);
        // A hub client asks again with its own arguments, so the row needs none.
        if (!HubApprovals::isHubRequester($requestedBy)) {
            $this->args->seal($approval, $args);
        }
        $approval->setPreview($this->redactor->preview($tool->title, $args));
        $this->approvals->save($approval);
        $this->realtime->pending($approval);
        $this->auditLogWriter->record(
            (int) $owner->getId(),
            'approval.requested',
            'approval',
            (string) $approval->getId(),
            ['tool' => $tool->name, 'sideEffect' => $tool->sideEffect->value],
        );
        $this->notice?->send($owner, $tool);

        return $approval;
    }

    public function approve(int $id, User $actor, bool $alwaysAllow = false, ?string $assistantKey = null): Approval
    {
        $approval = $this->requireOwnedPending($id, $actor);
        $approval->markApproved((int) $actor->getId());
        $this->approvals->save($approval);
        // An approval a chat run asked for is kept under the chat's own key, whatever the client sent.
        if ($this->askedByChatRun($approval)) {
            $assistantKey = self::CHAT_RUN_KEY;
        }
        // A skill its owner decides on keeps "always allow" as their own choice
        // for the skill ({@see SkillSettings::alwaysAllow}), not in this list.
        $ownChoice = null !== SkillChoices::capabilityOfName($approval->getTool());
        if ($alwaysAllow && !$ownChoice && $this->canAlwaysAllow($approval) && !str_starts_with($approval->getTool(), 'mcp:') && null !== $assistantKey && '' !== $assistantKey) {
            $this->toolsConfig->addAlwaysAllow((int) $actor->getId(), $assistantKey, $approval->getTool());
        }
        $this->auditLogWriter->record(
            (int) $actor->getId(),
            'approval.approved',
            'approval',
            (string) $approval->getId(),
            ['tool' => $approval->getTool()],
        );
        $this->realtime->decided($approval);

        return $approval;
    }

    public function reject(int $id, User $actor, ?string $reason = null): Approval
    {
        $approval = $this->requireOwnedPending($id, $actor);
        $approval->markRejected((int) $actor->getId());
        if (null === $this->continuation) {
            $this->approvals->save($approval);
        } else {
            $announce = $this->continuation->continueChat($approval, ChatApprovalContinuationService::OUTCOME_REJECTED, null);
            if ($this->continuation->save($approval) && null !== $announce) {
                $announce();
            }
        }
        $this->auditLogWriter->record(
            (int) $actor->getId(),
            'approval.rejected',
            'approval',
            (string) $approval->getId(),
            ['tool' => $approval->getTool(), 'reason' => $reason],
        );
        $this->realtime->decided($approval);

        return $approval;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFor(User $user, string $status): array
    {
        $group = 'pending' === $status ? 'pending' : 'decided';
        $rows = [];
        foreach ($this->approvals->findForOwnerByStatus((int) $user->getId(), $group) as $approval) {
            $rows[] = $this->toArray($approval, $user);
        }

        return $rows;
    }

    public function pendingCount(User $user): int
    {
        return $this->approvals->countPendingForOwner((int) $user->getId());
    }

    /**
     * One approval the viewer may open from the audit log.
     *
     * The owner sees the same card as the inbox. An administrator who is not
     * the owner sees the tool and its outcome, without what was asked for, so another person's arguments stay out of the audit link.
     *
     * @return array<string, mixed>
     */
    public function findForViewer(User $viewer, int $id): array
    {
        $approval = $this->approvals->find($id);
        if (!$approval instanceof Approval) {
            throw new ApprovalNotFoundException($id);
        }
        $owner = $approval->getOwnerId() === (int) $viewer->getId();
        if (!$owner && !$viewer->isAdmin()) {
            throw new ApprovalNotFoundException($id);
        }
        $row = $this->toArray($approval, $viewer);
        if (!$owner) {
            foreach (ApprovalRow::WHAT_WAS_ASKED as $field) {
                $row[$field] = null;
            }
            $row['canAlwaysAllow'] = false;
            $row['canDecide'] = false;
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Approval $approval, User $viewer): array
    {
        return [
            ...$this->row->of($approval, $viewer->getLocale()),
            'canAlwaysAllow' => $approval->isPending() && $this->offersAlwaysAllow($approval),
        ];
    }

    /**
     * "Always allow" only ever loosens approve → auto for write-class tools;
     * destructive calls and a public link must be confirmed one by one
     * ({@see ApprovalPolicy}, {@see ChatRunSendToolSource::ASKS_EVERY_TIME}).
     */
    private function canAlwaysAllow(Approval $approval): bool
    {
        return SideEffect::Write->value === $approval->getSideEffect() && !ChatRunSendToolSource::asksEveryTime($approval->getTool());
    }

    /**
     * Whether "Always allow" on this approval keeps anything. A skill keeps it
     * as the person's choice and an MCP tool on its connection, both narrowed
     * for the viewer ({@see Policy\SkillSettings::decorate},
     * {@see \App\Service\Mcp\Permissions\McpApprovalConnection::decorate}).
     * Any other tool keeps it for the person's chats, so only when a chat run
     * asked: no other path reads that list.
     */
    private function offersAlwaysAllow(Approval $approval): bool
    {
        return $this->canAlwaysAllow($approval)
            && (null !== SkillChoices::capabilityOfName($approval->getTool())
                || str_starts_with($approval->getTool(), 'mcp:')
                || $this->askedByChatRun($approval));
    }

    private function askedByChatRun(Approval $approval): bool
    {
        return str_starts_with($approval->getRequestedBy(), self::CHAT_RUN_PREFIX);
    }

    private function requireOwnedPending(int $id, User $actor): Approval
    {
        $approval = $this->approvals->findOneForOwner($id, (int) $actor->getId());
        if (null === $approval || !$approval->isPending()) {
            throw new ApprovalNotFoundException($id);
        }

        return $approval;
    }
}
