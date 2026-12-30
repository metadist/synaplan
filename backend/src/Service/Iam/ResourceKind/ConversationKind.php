<?php

declare(strict_types=1);

namespace App\Service\Iam\ResourceKind;

use App\Entity\Chat;
use App\Entity\ModerationBlock;
use App\Entity\Share;
use App\Repository\ChatRepository;
use App\Repository\ModerationBlockRepository;
use App\Service\Chat\Shared\WritableChats;
use App\Service\Iam\ConversationFeedbackCleanup;
use App\Service\Iam\Exception\ShareNotAllowedException;
use App\Service\Iam\Permission;
use App\Service\Moderation\ContentBlockedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Conversation identity is BCHATS.BID. Shareable permissions: read and use, and
 * edit ("Can write") for a chat in a project ({@see WritableChats}).
 */
final readonly class ConversationKind implements ShareableResourceKindInterface, ChecksEachGrant
{
    public const KEY = 'conversation';

    public function __construct(
        private ChatRepository $chatRepository,
        private ConversationFeedbackCleanup $feedbackCleanup,
        private LoggerInterface $logger,
        private ModerationBlockRepository $moderationBlocks,
        // Every write to the database builds all kinds; only a new share asks this.
        #[Autowire(lazy: true)] private WritableChats $writable,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function ownerId(string $resourceId): ?int
    {
        $chat = $this->findChat($resourceId);
        if (null === $chat) {
            return null;
        }

        return $chat->getUserId();
    }

    public function describe(string $resourceId): ResourceCard
    {
        return $this->describeMany([$resourceId])[$resourceId];
    }

    public function describeMany(array $resourceIds): array
    {
        $numeric = [];
        foreach ($resourceIds as $id) {
            if ('' !== $id && ctype_digit($id)) {
                $numeric[(int) $id] = $id;
            }
        }
        $byId = [];
        foreach ($this->chatRepository->findByIdsWithMessages(array_keys($numeric)) as $chat) {
            if (null !== $chat->getId()) {
                $byId[(int) $chat->getId()] = $chat;
            }
        }

        $out = [];
        foreach ($resourceIds as $id) {
            $chat = ctype_digit($id) ? ($byId[(int) $id] ?? null) : null;
            $out[$id] = null === $chat
                ? new ResourceCard($id, $id, 'chat')
                : new ResourceCard(
                    (string) $chat->getId(),
                    ChatDisplayTitle::of($chat),
                    'chat',
                    ['ownerId' => $chat->getUserId()],
                );
        }

        return $out;
    }

    public function listOwnedBy(int $userId): iterable
    {
        foreach ($this->chatRepository->findByUser($userId) as $chat) {
            if (!$chat instanceof Chat) {
                continue;
            }
            $id = (string) $chat->getId();
            yield new ResourceCard(
                $id,
                ChatDisplayTitle::of($chat),
                'chat',
                ['ownerId' => $chat->getUserId()],
            );
        }
    }

    public function onShareChanged(string $resourceId, ?array $revokedSubject = null): void
    {
        if (null === $revokedSubject) {
            return;
        }
        $chat = $this->findChat($resourceId);
        if (null === $chat) {
            return;
        }
        try {
            $this->feedbackCleanup->withdrawDerivedFromChat($chat);
        } catch (\Throwable $e) {
            // The share row is already gone: a cleanup failure must not fail
            // the revoke or leave the caller retrying a share that no longer
            // exists. Log loudly so the orphaned entries are found.
            $this->logger->error('Derived-feedback cleanup failed after share revoke', [
                'chat_id' => $chat->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function supportedPermissions(): array
    {
        return [Permission::Read, Permission::Use];
    }

    /**
     * Writing is for people and groups, in a project chat, while writing
     * together is on for the owner. Without the switch the refusal is the one
     * for a level this kind does not have.
     */
    public function assertGrantable(string $resourceId, string $subjectType, Permission $level): void
    {
        $chat = $this->findChat($resourceId);
        if (Permission::Edit !== $level || null === $chat || !$this->writable->isOnFor($chat)) {
            throw KindVeto::unsupported($level);
        }
        if (Share::SUBJECT_EVERYONE === $subjectType) {
            throw new ShareNotAllowedException('This chat cannot be shared with everyone to write in. Choose people or groups.');
        }
        if (!$this->writable->takesPeople($chat)) {
            throw new ShareNotAllowedException('This chat cannot be shared to write in. Only a chat in a project can.');
        }
    }

    /**
     * A chat an operator removed from sharing after a content report is not
     * shared again, with anyone, until the block is lifted.
     */
    public function assertShareable(string $resourceId): void
    {
        if (ctype_digit($resourceId) && $this->moderationBlocks->isBlocked(ModerationBlock::CONTENT_TYPE_CHAT, (int) $resourceId)) {
            throw new ShareNotAllowedException(ContentBlockedException::CHAT_MESSAGE, ContentBlockedException::CODE);
        }
    }

    private function findChat(string $resourceId): ?Chat
    {
        if ('' === $resourceId || !ctype_digit($resourceId)) {
            return null;
        }

        $chat = $this->chatRepository->find((int) $resourceId);

        return $chat instanceof Chat ? $chat : null;
    }
}
