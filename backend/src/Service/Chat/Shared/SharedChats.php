<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Repository\ChatRepository;
use App\Repository\SharedChatRepository;
use App\Repository\ShareRepository;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Project\Sharing\ProjectSharedChats;

/**
 * Whether several people write in a chat. Then nothing personal of anyone
 * goes into it or comes out of it: no memory, no app, no other chat
 * (`03_contracts.md` §6.2, gate G10).
 *
 * The chat's own rows answer, not the switch: one message of somebody else
 * counts for good, also after that person was removed, the chat left its
 * project, or writing together was switched off.
 */
final readonly class SharedChats
{
    /** Turn option: several people write in the chat of this turn. */
    public const TURN_OPTION = 'shared_chat';

    /** Turn option: the name of the person whose message is answered there. */
    public const ASKER_OPTION = 'shared_chat_asker';

    public function __construct(
        private SharedChatRepository $writers,
        private ShareRepository $shares,
        private ChatRepository $chats,
        private WriterNames $names,
        private ProjectSharedChats $projectChats,
    ) {
    }

    public function counts(?Chat $chat): bool
    {
        $chatId = $chat?->getId();
        if (null === $chat || null === $chatId) {
            return false;
        }

        return (null !== $chat->getProjectId() && $this->shares->grantsAnyone(ConversationKind::KEY, (string) $chatId, Permission::Edit))
            || $this->projectChats->isShared($chat)
            || $this->writers->hasOtherWriter($chatId);
    }

    public function countsId(?int $chatId): bool
    {
        $chat = null !== $chatId && $chatId > 0 ? $this->chats->find($chatId) : null;

        return $chat instanceof Chat && $this->counts($chat);
    }

    /**
     * What the pipeline has to know about a turn in such a chat; nothing for
     * any other turn.
     *
     * @return array<string, mixed>
     */
    public function turnOptions(Message $message): array
    {
        if (!$this->countsId($message->getChatId())) {
            return [];
        }
        $person = Message::personOf($message);

        return [
            self::TURN_OPTION => true,
            self::ASKER_OPTION => $this->names->byId([$person])[$person],
            // A finished picture is not saved to the person's connected folder.
            'skip_folder_delivery' => true,
        ];
    }

    /**
     * Whether a step may open a file it took from the chat's own list of
     * files: the person's own, and in a chat several people write in the
     * files of everybody who writes there. Never ask it about a file id the
     * model or a request brought along.
     *
     * @param array<string, mixed> $options the options of the turn
     */
    public static function mayOpen(File $listed, int $userId, array $options): bool
    {
        return $listed->getUserId() === $userId || !empty($options[self::TURN_OPTION]);
    }

    /**
     * The messages of a chat as the model reads them. When several people
     * write there, with the names of their authors, and with every answer
     * behind its own question: the next question may have been written
     * before the answer was. Else unchanged.
     *
     * @param array<int, Message> $messages oldest first
     *
     * @return array<int, Message>
     */
    public function named(?int $chatId, array $messages): array
    {
        return [] !== $messages && $this->countsId($chatId) ? $this->names->inFront(self::inTurns($messages)) : $messages;
    }

    /**
     * @param array<int, Message> $messages
     *
     * @return list<Message>
     */
    private static function inTurns(array $messages): array
    {
        $turns = [];
        $asked = [];
        foreach ($messages as $message) {
            $isAnswer = 'OUT' === $message->getDirection();
            // The app of each person numbers their turns, so two people can have the same number.
            $own = Message::personOf($message).':'.$message->getTrackingId();
            $turn = $isAnswer ? $asked[$own] ?? null : null;
            if (null !== $turn) {
                $turns[$turn][] = $message;
                continue;
            }
            $turns[] = [$message];
            if (!$isAnswer) {
                $asked[$own] = array_key_last($turns);
            }
        }

        return array_merge(...$turns);
    }
}
