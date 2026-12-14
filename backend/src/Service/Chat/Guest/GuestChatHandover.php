<?php

declare(strict_types=1);

namespace App\Service\Chat\Guest;

use App\Entity\User;
use App\Repository\GuestChatHandoverRepository;
use App\Repository\GuestSessionRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Run\ChatRunService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * A guest who signs in keeps the guest chat (§0 #210).
 *
 * The guest session id is the only proof of which guest chat is whose: every
 * guest writes as the one shared guest account. The chat moves once, to the
 * first account that brings the session, and the session reaches nothing
 * after that.
 */
final readonly class GuestChatHandover
{
    public function __construct(
        private EntityManagerInterface $em,
        private GuestSessionRepository $sessions,
        private GuestSessionService $guests,
        private GuestChatHandoverRepository $handover,
        private ChatRunService $streams,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Moves the session's chat to $member and returns its id.
     *
     * @throws GuestChatNotFound       no open guest chat behind the session
     * @throws GuestChatStillAnswering a turn of the chat is still being written
     */
    public function keep(User $member, string $sessionId): int
    {
        $memberId = $member->getId();
        if (null === $memberId || GuestSessionService::isSystemProcessor($member)) {
            throw new GuestChatNotFound();
        }
        $guestAccountId = $this->guests->getProcessingUser()?->getId();
        if (null === $guestAccountId) {
            throw new GuestChatNotFound();
        }

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $chatId = $this->moveLocked($sessionId, $guestAccountId, $memberId);
            $connection->commit();
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }

        $this->logger->info('A signed-in member kept the guest chat', ['chat_id' => $chatId, 'user_id' => $memberId]);

        return $chatId;
    }

    private function moveLocked(string $sessionId, int $guestAccountId, int $memberId): int
    {
        $session = $this->sessions->findBySessionIdForUpdate($sessionId);
        $chatId = $session?->getChatId();
        if (null === $session || null === $chatId || $session->isExpired()) {
            throw new GuestChatNotFound();
        }
        if ($this->streams->isAnsweringInChat($chatId) || $this->handover->hasWorkingRun($chatId)) {
            throw new GuestChatStillAnswering();
        }
        if (!$this->handover->handOver($chatId, $guestAccountId, $memberId)) {
            throw new GuestChatNotFound();
        }

        // The session keeps its count, so the address's free messages stay
        // spent, but it no longer leads to the chat.
        $session->setChatId(null);
        $this->em->flush();

        return $chatId;
    }
}
