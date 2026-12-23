<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Entity\Approval;
use App\Repository\ApprovalRepository;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Approvals of hub calls, which nobody runs but the client that asked.
 *
 * A hub call that needs an approval names itself as `hub:<hash>`: an HMAC
 * (SHA-256, keyed with the installation's secret) of the tool and its
 * arguments, so the row holds nothing a guess at an argument such as a
 * password could be checked against. The stored row keeps the arguments
 * redacted, so the resume handler leaves it alone. Once the person approved,
 * the client asks again with the same tool and arguments; the hash finds the
 * row, which is claimed once and runs with the client's own arguments.
 */
final readonly class HubApprovals
{
    public const REQUESTER_PREFIX = 'hub:';

    public function __construct(
        private ApprovalRepository $approvals,
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function requesterFor(string $tool, array $arguments): string
    {
        $canonical = json_encode(self::canonical($arguments), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);

        return self::REQUESTER_PREFIX.hash_hmac('sha256', $tool."\n".(is_string($canonical) ? $canonical : ''), $this->secret);
    }

    public static function isHubRequester(string $requestedBy): bool
    {
        return str_starts_with($requestedBy, self::REQUESTER_PREFIX);
    }

    /**
     * The newest approval for exactly this call of this person, if any.
     */
    public function latest(int $ownerId, string $tool, string $requestedBy): ?Approval
    {
        return $this->approvals->findLatestForOwnerRequest($ownerId, $tool, $requestedBy);
    }

    public static function isOpen(Approval $approval, int $now): bool
    {
        return $approval->getExpiresAt() >= $now
            && in_array($approval->getStatus(), [Approval::STATUS_PENDING, Approval::STATUS_APPROVED, Approval::STATUS_REJECTED], true);
    }

    /**
     * Takes an approved row for one run. False when another call took it,
     * or it expired.
     */
    public function claim(Approval $approval, int $now): bool
    {
        return Approval::STATUS_APPROVED === $approval->getStatus()
            && $this->approvals->claimApproved((int) $approval->getId(), $now);
    }

    /**
     * Records how the claimed run ended. An MCP tool that answered with an
     * error still ran; a custom tool whose service did not accept the request
     * failed.
     */
    public function settle(Approval $approval, ToolOutcome $outcome): void
    {
        $ran = ToolOutcomeKind::Done === $outcome->kind || true === ($outcome->details['toolError'] ?? false);
        if ($ran) {
            $ref = $outcome->details['ref'] ?? null;
            $approval->markExecuted(is_string($ref) && '' !== $ref ? mb_substr($ref, 0, 191) : 'hub');
        } else {
            $approval->markFailed('hub_call_failed');
        }
        $this->approvals->save($approval);
    }

    /**
     * An approval the hub asked for on behalf of this person.
     */
    public function forOwner(int $ownerId, int $id): ?Approval
    {
        $approval = $this->approvals->findOneForOwner($id, $ownerId);

        return null !== $approval && self::isHubRequester($approval->getRequestedBy()) ? $approval : null;
    }

    /**
     * Object keys sorted at every level, lists left in order: the same
     * arguments always hash alike, whatever order a client wrote them in.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
