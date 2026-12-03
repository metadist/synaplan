<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Entity\Approval;
use App\Entity\User;
use App\Service\Iam\AuditLogWriter;
use App\Service\Tool\Execution\GateRequest;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Policy\PolicyContext;
use App\Service\Tool\Source\McpClientToolSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Relays one call of a hub client to a service the person shared.
 *
 * Only a tool of the catalog runs ({@see HubCatalog}): a name outside it is
 * not found, never looked up elsewhere. The call goes through the tool
 * invoker and its gate like a call from chat, as the person, with their
 * permissions; usage is booked and writes are audited there. Every call
 * that reached a tool also leaves a `hub.tool_called` row with the client
 * that made it.
 */
final readonly class HubCallService
{
    public const AUDIT_ACTION = 'hub.tool_called';

    private const MAX_ARGUMENT_BYTES = 65536;

    /** Long enough for a tool call; a lock that outlives a crashed request frees itself. */
    private const LOCK_SECONDS = 300.0;

    public function __construct(
        private HubCatalog $catalog,
        private HubApprovals $approvals,
        private ToolInvoker $tools,
        private RateLimiterFactoryInterface $hubCallsLimiter,
        private LockFactory $locks,
        private AuditLogWriter $audit,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function call(User $user, HubAccess $access, string $name, array $arguments): HubCallResult
    {
        // Before any catalog work: listing the tools can ask the services.
        $limit = $this->hubCallsLimiter->create('user:'.(int) $user->getId())->consume();
        if (!$limit->isAccepted()) {
            $this->logger->warning('Hub call rate limited', ['user_id' => $user->getId(), 'tool' => $name, 'client' => $access->client]);

            return new HubCallResult(HubCallResult::RATE_LIMITED, $name, 'Too many calls through the hub. Try again shortly.', retryAfter: max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
        $encoded = json_encode($arguments);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_ARGUMENT_BYTES) {
            return new HubCallResult(HubCallResult::INVALID, $name, sprintf('The arguments must be a JSON object of at most %d bytes.', self::MAX_ARGUMENT_BYTES));
        }
        $tool = $this->catalog->find($user, $access, $name);
        if (null === $tool) {
            return new HubCallResult(HubCallResult::NOT_FOUND, $name, sprintf('There is no tool "%s" this client may call through the hub.', $name));
        }

        $result = $this->run($user, $tool, $arguments);
        $this->audit->record((int) $user->getId(), self::AUDIT_ACTION, 'tool', $tool->name, [
            'service' => $tool->service->key(),
            'via' => $access->via,
            'client' => $access->client,
            'status' => $result->status,
            'isError' => $result->isError,
            'approvalId' => $result->approval?->getId(),
        ]);
        $this->logger->info('Hub call', ['user_id' => $user->getId(), 'tool' => $tool->name, 'via' => $access->via, 'status' => $result->status]);

        return $result;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function run(User $user, HubTool $tool, array $arguments): HubCallResult
    {
        $userId = (int) $user->getId();
        $requestedBy = $this->approvals->requesterFor($tool->descriptor->name, $arguments);
        // Identical calls at once would each find no approval and each ask the
        // person; one at a time, the second finds the first one's request.
        $lock = $this->locks->createLock('hub-call:'.$userId.':'.$requestedBy, self::LOCK_SECONDS);
        $lock->acquire(true);
        try {
            $now = time();
            $earlier = $this->approvals->latest($userId, $tool->descriptor->name, $requestedBy);
            // Asking again while the person has not decided yet does not ask them twice.
            if (null !== $earlier && HubApprovals::isOpen($earlier, $now)) {
                if (Approval::STATUS_PENDING === $earlier->getStatus()) {
                    return HubCallResult::waiting($tool, $earlier);
                }
                if (Approval::STATUS_REJECTED === $earlier->getStatus()) {
                    return HubCallResult::rejected($tool, $earlier);
                }
            }
            $approved = null !== $earlier && $this->approvals->claim($earlier, $now) ? $earlier : null;
            if (null === $approved) {
                return $this->invoke($user, $tool, $arguments, $requestedBy, null);
            }
        } finally {
            $lock->release();
        }

        // Claimed atomically, so it runs once; the others need not wait for it.
        return $this->invoke($user, $tool, $arguments, $requestedBy, $approved);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function invoke(User $user, HubTool $tool, array $arguments, string $requestedBy, ?Approval $approved): HubCallResult
    {
        $userId = (int) $user->getId();
        $outcome = $this->tools->invoke($tool->descriptor, new ToolInvocation(
            $tool->descriptor->name,
            $arguments,
            new ToolCaller($userId, ToolChannel::HUB, requestId: $requestedBy, approvalId: $approved?->getId()),
            recordUsage: true,
            decision: new GateRequest($user, PolicyContext::Interactive, $requestedBy, alreadyApproved: null !== $approved),
            user: $user,
            // The gate looks the tool up again: among its own connection's tools only.
            registryContext: [McpClientToolSource::CONTEXT_SERVER_IDS => HubSharing::KIND_MCP === $tool->service->kind ? [$tool->service->id] : []],
        ));
        if (null !== $approved) {
            $this->approvals->settle($approved, $outcome);
        }
        $result = HubCallResult::fromOutcome($outcome, $tool);

        return HubCallResult::APPROVAL_REQUIRED === $result->status && null !== $result->approval
            ? HubCallResult::waiting($tool, $result->approval)
            : $result;
    }
}
