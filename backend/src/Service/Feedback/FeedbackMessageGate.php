<?php

declare(strict_types=1);

namespace App\Service\Feedback;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Project\ProjectMemoryWall;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decides whether a person may attach feedback to a message.
 *
 * Unknown message is 404, a visible message in a foreign conversation needs
 * at least read access. A message of a project chat takes no feedback at
 * all: a feedback example is stored with the person's own memories, and a
 * project keeps to itself ({@see ProjectMemoryWall}).
 */
final readonly class FeedbackMessageGate
{
    public const PROJECT_REFUSAL = 'Feedback is not available in a project chat';

    public function __construct(
        private MessageRepository $messages,
        private ChatRepository $chats,
        private AccessGate $accessGate,
        private ProjectMemoryWall $wall,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{status: int, error: string}|null null when feedback may reference the message
     */
    public function refusal(User $user, int $messageId): ?array
    {
        $message = $this->messages->find($messageId);
        if (null === $message || null === $message->getChatId()) {
            return ['status' => Response::HTTP_NOT_FOUND, 'error' => 'Message not found'];
        }
        $chat = $this->chats->find($message->getChatId());
        if (!$chat instanceof Chat) {
            return ['status' => Response::HTTP_NOT_FOUND, 'error' => 'Message not found'];
        }
        if ($chat->getUserId() !== (int) $user->getId()
            && !$this->accessGate->decide($user, ConversationKind::KEY, (string) $chat->getId(), Permission::Read)) {
            $this->logger->warning('Feedback reference to an inaccessible message', [
                'user_id' => $user->getId(),
                'message_id' => $messageId,
            ]);

            return ['status' => Response::HTTP_FORBIDDEN, 'error' => 'Access denied'];
        }
        if ($this->wall->holdsChat($chat) || $this->wall->holds($message)) {
            return ['status' => Response::HTTP_CONFLICT, 'error' => self::PROJECT_REFUSAL];
        }

        return null;
    }
}
