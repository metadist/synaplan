<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Chat\ChatTitleService;
use App\Service\Chat\GuestSessionService;
use Psr\Log\LoggerInterface;

/**
 * Names a chat when a run posts its answer. A turn's stream names the chat
 * when it ends, but a run that asks on a card before it has said anything
 * ends that stream with no answer on record, and the answer it posts later
 * has no stream of its own: such a chat stayed "New Chat".
 *
 * Only a person's own web chat is named, at most once
 * ({@see ChatTitleService::titleWebChatIfNeeded()}); a guest's chat belongs
 * to the account every guest shares and is left as it is.
 *
 * The step never throws: it runs inside the run's one delivery, and a
 * failure there would hand the posted answer to the next caller again.
 */
final readonly class ChatRunTitle
{
    public function __construct(
        private ChatTitleService $titles,
        private UserRepository $users,
        private LoggerInterface $logger,
    ) {
    }

    public function afterAnswer(ChatRunState $state, Chat $chat): void
    {
        if (Chat::SOURCE_WEB !== $chat->getSource()) {
            return;
        }
        try {
            $user = $this->users->find($state->userId);
            if (!$user instanceof User || GuestSessionService::isSystemProcessor($user)) {
                return;
            }
            $this->titles->titleWebChatIfNeeded($chat, $state->userId);
        } catch (\Throwable $e) {
            $this->logger->warning('A chat run named no chat', ['run_id' => $state->runId, 'exception' => $e]);
        }
    }
}
