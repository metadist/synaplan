<?php

declare(strict_types=1);

namespace App\Service\Compute;

use App\Entity\ComputeWorkspace;
use App\Repository\ComputeWorkspaceRepository;
use App\Repository\UserRepository;
use App\Service\Email\InternalEmailService;
use Psr\Log\LoggerInterface;

/**
 * Expires idle file-work workspaces (CS29).
 *
 * Active workspaces idle past `WORKSPACE_TTL_DAYS` flip to `expiring` with a
 * 7-day grace and the owner is mailed once (the `expiring` state itself is
 * the once-guard: mail is best-effort and never retried into a loop). Past
 * the grace the sidecar folder is deleted and the row flips to `deleted`.
 *
 * Each workspace follows its owner's switches, not only the global one: file
 * work and workspaces can be on for one account while they are off for
 * everyone else. While either is off for the owner, who then cannot open the
 * folder to keep it, the workspace gets no mail and is not deleted, and a
 * warning already sent is void: once the switch is back the owner is warned
 * again with a full grace. While the sidecar is down or below REQUIRE_TIER
 * nothing changes. The scheduler runs this once a day.
 */
final readonly class ComputeWorkspaceExpirer
{
    private const EXPIRY_GRACE_DAYS = 7;

    public function __construct(
        private ComputeConfig $config,
        private ComputeClient $client,
        private ComputeWorkspaceRepository $workspaces,
        private UserRepository $users,
        private InternalEmailService $mail,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{notified: int, deleted: int, skipped: int}
     */
    public function expire(): array
    {
        $result = ['notified' => 0, 'deleted' => 0, 'skipped' => 0];
        if (!$this->config->hasSidecar()) {
            return $result;
        }
        if (!$this->config->sidecarReady()) {
            $this->logger->warning('ComputeWorkspaceExpirer: sidecar unreachable or below the required tier; nothing expired');

            return $result;
        }
        $now = new \DateTimeImmutable();

        $staleBefore = $now->modify(sprintf('-%d days', $this->config->workspaceTtlDays()));
        foreach ($this->workspaces->findStaleActiveWorkspaces($staleBefore) as $workspace) {
            if (!$this->config->workspacesSwitchedOn($workspace->getUserId())) {
                continue;
            }
            try {
                $workspace->markExpiring($now->modify(sprintf('+%d days', self::EXPIRY_GRACE_DAYS)));
                $this->workspaces->save($workspace);
                $this->notifyOwner($workspace->getUserId());
                ++$result['notified'];
            } catch (\Throwable $e) {
                ++$result['skipped'];
                $this->logger->warning('ComputeWorkspaceExpirer: workspace kept for next cycle', [
                    'workspace_id' => $workspace->getWorkspaceId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        foreach ($this->workspaces->findExpiringWorkspaces() as $workspace) {
            try {
                if (!$this->config->workspacesSwitchedOn($workspace->getUserId())) {
                    $workspace->cancelExpiry();
                    $this->workspaces->save($workspace);
                } elseif ($workspace->isExpired($now)) {
                    $this->deleteQuietly($workspace);
                    $workspace->markDeleted();
                    $this->workspaces->save($workspace);
                    ++$result['deleted'];
                }
            } catch (\Throwable $e) {
                ++$result['skipped'];
                $this->logger->warning('ComputeWorkspaceExpirer: expiring workspace left for next cycle', [
                    'workspace_id' => $workspace->getWorkspaceId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    private function notifyOwner(int $userId): void
    {
        $user = $this->users->find($userId);
        if (null === $user) {
            return;
        }
        $address = trim($user->getMail());
        if ('' === $address || str_ends_with(strtolower($address), '@synaplan.local')) {
            return;
        }
        $frontendUrl = $_ENV['FRONTEND_URL'] ?? $_ENV['APP_URL'] ?? 'http://localhost:5173';
        try {
            $this->mail->sendWorkspaceExpiryEmail(
                $address,
                $user->getLocale(),
                self::EXPIRY_GRACE_DAYS,
                rtrim($frontendUrl, '/').'/files/workspace'
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ComputeWorkspaceExpirer: expiry mail failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function deleteQuietly(ComputeWorkspace $workspace): void
    {
        try {
            $this->client->deleteWorkspace(
                ComputeWorkspaceService::ownerString($workspace->getUserId()),
                $workspace->getWorkspaceId(),
            );
        } catch (ComputeRefusedException $e) {
            if (404 !== $e->getCode()) {
                throw $e;
            }
        }
    }
}
