<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\UserRepository;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;

/**
 * Who may write in a chat: its owner, and in a project chat the people and
 * groups it is shared with at "Can write". It is asked at every step of a
 * turn and never remembered, so a right that was taken back ends with the
 * step that is running.
 */
final readonly class ChatWriters
{
    public function __construct(
        private WritableChats $writable,
        private AccessGate $gate,
        private UserRepository $users,
        private SharedChats $shared,
        private ChatRepository $chats,
    ) {
    }

    public function allows(?User $user, Chat $chat): bool
    {
        return null !== $user?->getId() && true === $this->levelOf($user, $chat)?->implies(Permission::Edit);
    }

    /**
     * Whether work goes on that was begun in this chat: its person may still
     * write there, and nobody came in since. What was begun alone may have
     * read what is not for the others, so it ends when they come in. It ends
     * as well when the chat passed to somebody else, whose person left.
     */
    public function mayGoOn(?Chat $chat, int $personId, bool $begunShared): bool
    {
        if (null === $chat) {
            return true;
        }
        $isOwn = $chat->getUserId() === $personId;
        $this->chats->followOwner($chat);
        if ($isOwn && $chat->getUserId() !== $personId) {
            return false;
        }
        if (!$this->shared->counts($chat)) {
            return true;
        }

        return $begunShared && $this->allows($this->users->find($personId), $chat);
    }

    /** {@see mayGoOn()} for what a message asked for. */
    public function mayGoOnWith(Message $asked): bool
    {
        return $this->mayGoOn($asked->getChat(), Message::personOf($asked), null !== $asked->getMeta(MessageMeta::KEY_SHARED));
    }

    /**
     * What a person may do in a chat: `Manage` for its owner and for nobody
     * else, null when they may not even read it. "Can write" is "Can use"
     * while nobody can be let write in the chat.
     */
    public function levelOf(User $user, Chat $chat): ?Permission
    {
        if ($chat->getUserId() === $user->getId()) {
            return Permission::Manage;
        }
        // Not decide(): that also says yes to an administrator, who may manage a share without reading the chat.
        $level = $this->gate->highestGranted($user, ConversationKind::KEY, (string) $chat->getId());
        if (true !== $level?->implies(Permission::Edit)) {
            return $level;
        }

        return $this->writable->accepts($chat) ? Permission::Edit : Permission::Use;
    }

    /**
     * Whether a person still reads the answers to what they asked in a chat.
     * They are part of the chat, so nobody reads them who was taken out of
     * it. A chat that is gone has nobody who was.
     */
    public function stillReads(int $personId, ?int $chatId): bool
    {
        $chat = null === $chatId ? null : $this->chats->find($chatId);
        if (null === $chat || $chat->getUserId() === $personId) {
            return true;
        }
        $person = $this->users->find($personId);

        return $person instanceof User && null !== $this->levelOf($person, $chat);
    }

    /**
     * Whether the message is this person's own, or the answer to it, in a
     * chat they may still write in. Nobody repeats, edits or stops what
     * somebody else asked, the owner of the chat neither.
     */
    public function ownsTurn(User $user, Message $message): bool
    {
        if (Message::personOf($message) !== $user->getId()) {
            return false;
        }
        $chat = $message->getChat();

        return $message->getUserId() === $user->getId() || ($chat instanceof Chat && $this->allows($user, $chat));
    }
}
