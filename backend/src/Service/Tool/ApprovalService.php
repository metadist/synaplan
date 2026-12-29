<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\UserRepository;
use App\Service\Hub\HubApprovals;
use App\Service\Iam\AuditLogWriter;
use App\Service\Tool\Custom\HeaderMap;
use App\Service\Tool\Policy\SkillChoices;
use App\Service\Tool\Source\ChatRunSendToolSource;

final readonly class ApprovalService
{
    /** The "Always allow" key of the web chat's runs; their approvals are requested as `chat_run:<run>`. */
    public const CHAT_RUN_KEY = 'chat_run';
    private const CHAT_RUN_PREFIX = 'chat_run:';
    /**
     * A header whose name says its value signs the caller in. The card shows
     * the name and a mask: a shared tool is called by someone other than the
     * person who wrote the value into it. Wide on purpose, a mask on a harmless
     * `Idempotency-Key` costs nothing: `auth` covers Authorization,
     * Proxy-Authorization and X-Auth-Key, `cookie` covers Cookie and
     * Set-Cookie, `key` covers X-Api-Key and Ocp-Apim-Subscription-Key.
     */
    private const SECRET_HEADER = '/auth|cookie|token|secret|passw(?:or)?d|key|credential|session|signature/i';

    public function __construct(
        private ApprovalRepository $approvals,
        private ApprovalArgsRedactor $redactor,
        private ApprovalArgs $args,
        private ToolsConfig $toolsConfig,
        private ApprovalRealtimeNotifier $realtime,
        private AuditLogWriter $auditLogWriter,
        private ?ApprovalOrigin $origin = null,
        private ?ApprovalNoticeMail $notice = null,
        private ?ChatApprovalContinuationService $continuation = null,
        private ?UserRepository $users = null,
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
        $maskedRequest = $this->maskResolvedRequest($resolvedRequest);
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
        $announce = $this->continuation?->continueChat($approval, ChatApprovalContinuationService::OUTCOME_REJECTED, null);
        $this->approvals->save($approval);
        if (null !== $announce) {
            $announce();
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
            $rows[] = $this->toArray($approval);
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
     * the owner sees the tool and its outcome, without the preview or the
     * request body, so another person's arguments stay out of the audit link.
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
        $row = $this->toArray($approval);
        if (!$owner) {
            $row['resolvedRequest'] = null;
            $row['preview'] = null;
            $row['canAlwaysAllow'] = false;
            $row['canDecide'] = false;
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Approval $approval): array
    {
        $reference = $this->origin?->of($approval->getRequestedBy()) ?? ApprovalReference::parse($approval->getRequestedBy());

        return [
            'id' => $approval->getId(),
            'tool' => $approval->getTool(),
            'sideEffect' => $approval->getSideEffect(),
            'preview' => $approval->getPreview(),
            'status' => $approval->getStatus(),
            'expiresAt' => $approval->getExpiresAt(),
            'created' => $approval->getCreated(),
            'decidedAt' => $approval->getDecidedAt(),
            'decidedBy' => $approval->getDecidedBy(),
            'decidedByName' => $this->deciderName($approval),
            'resolvedRequest' => $this->resolvedRequest($approval),
            'requestedBy' => $reference->toArray(),
            'canAlwaysAllow' => $approval->isPending() && $this->offersAlwaysAllow($approval),
            'canDecide' => 'agent.publish' !== $approval->getTool(),
        ];
    }

    /**
     * @param array<string, mixed>|null $request
     *
     * @return array{method: string, url: string, headers: \stdClass, body: string|null}|null
     */
    private function maskResolvedRequest(?array $request): ?array
    {
        if (null === $request) {
            return null;
        }
        $method = strtoupper(trim((string) ($request['method'] ?? '')));
        $url = trim((string) ($request['url'] ?? ''));
        if ('' === $method || '' === $url) {
            return null;
        }
        $headers = [];
        // Read as names and values also where the request was stored with
        // lines (`["Authorization: Bearer …"]`), so a secret is masked by its
        // header name and the card never gets a JSON list.
        foreach (HeaderMap::of($request['headers'] ?? null) as $header => $text) {
            if (1 === preg_match(self::SECRET_HEADER, (string) $header)) {
                $text = '[redacted]';
            }
            $headers[$header] = $text;
        }
        $body = isset($request['body']) && is_string($request['body']) ? $request['body'] : null;
        if (null !== $body && mb_strlen($body) > 8192) {
            $body = mb_substr($body, 0, 8192);
        }

        return [
            'method' => $method,
            'url' => $url,
            // An object, also when empty: an empty PHP array would become a JSON list.
            'headers' => (object) $headers,
            'body' => $body,
        ];
    }

    /**
     * @return array{method: string, url: string, headers: \stdClass, body: string|null}|null
     */
    private function resolvedRequest(Approval $approval): ?array
    {
        $stored = $approval->getArgs()[Approval::ARGS_RESOLVED_REQUEST] ?? null;

        return is_array($stored) ? $this->maskResolvedRequest($stored) : null;
    }

    private function deciderName(Approval $approval): ?string
    {
        $id = $approval->getDecidedBy();
        if (null === $id || null === $this->users) {
            return null;
        }
        $user = $this->users->find($id);

        return $user instanceof User ? $user->getDisplayName() : null;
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
     * Whether the card offers "Always allow": only where the click is kept and
     * the next call like this one runs without asking. A skill keeps it for
     * chats and tasks ({@see Policy\SkillSettings::decorate} says when). An MCP tool
     * keeps it on its connection, but a task asks before it writes there all
     * the same. Any other tool keeps it for the person's chats, so only when a
     * chat run asked.
     */
    private function offersAlwaysAllow(Approval $approval): bool
    {
        if (!$this->canAlwaysAllow($approval)) {
            return false;
        }
        if (null !== SkillChoices::capabilityOfName($approval->getTool())) {
            return true;
        }
        if (str_starts_with($approval->getTool(), 'mcp:')) {
            return ApprovalReference::KIND_TASK_RUN !== ApprovalReference::parse($approval->getRequestedBy())->kind;
        }

        return $this->askedByChatRun($approval);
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
