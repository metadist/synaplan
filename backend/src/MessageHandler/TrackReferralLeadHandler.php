<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\User;
use App\Message\TrackReferralLead;
use App\Repository\UserRepository;
use App\Service\Referral\DubClient;
use App\Service\Referral\DubRequestFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A retryable failure is thrown again, so the transport retries it. A final
 * one (an unknown click id, a refused key) is logged and dropped.
 */
#[AsMessageHandler]
final readonly class TrackReferralLeadHandler
{
    public function __construct(
        private UserRepository $users,
        private DubClient $dub,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TrackReferralLead $message): void
    {
        $user = $this->users->find($message->userId);
        if (!$user instanceof User || !$this->dub->isConfigured()) {
            return;
        }

        try {
            $this->dub->trackLead($message->clickId, $message->userId, $user->getMail());
        } catch (DubRequestFailed $e) {
            if ($e->isRetryable()) {
                throw $e;
            }
            $this->logger->warning('Referral lead not recorded by Dub', ['user_id' => $message->userId, 'error' => $e->getMessage()]);

            return;
        }
        $this->logger->info('Referral lead recorded', ['user_id' => $message->userId]);
    }
}
