<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Message\MessageVersionService;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\ProjectChatAddressing;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What people write to each other in a chat the AI is in as well (§0 #141).
 * Alone in a chat, every message gets an answer. While somebody else may
 * write there, only one that names the AI or replies to one of its answers
 * does. Everything else is kept and shown, and starts nothing.
 *
 * It is asked for every message, while the chat is locked, and never
 * remembered: a person who comes in or goes changes the next message.
 */
final readonly class TalkAmongPeople
{
    public function __construct(
        private ChatMembers $members,
        private EntityManagerInterface $em,
        private ProjectBoardDispatcher $board,
    ) {
    }

    /**
     * @param int|null $repliesTo the message this one quotes, when it stands in this chat
     */
    public function has(StreamTurnRequest $turn, Chat $chat, ?int $repliesTo): bool
    {
        $input = $turn->input;
        $personId = $turn->caller->personId();
        if (null === $personId || $turn->incognito || $input->asksAi || null !== $input->waitingMessageId
            || $input->continueMessageId || null !== $turn->options->again) {
            return false;
        }
        // A new wording of a question to the AI is one too.
        if (null !== $input->editOf && null === $this->reworded($turn, $chat)) {
            return false;
        }
        $others = $this->members->othersWhoMayWrite($chat, $personId);
        if ([] === $others || ProjectChatAddressing::namesAi($input->message)) {
            return false;
        }

        return !$this->isAnswer($repliesTo) || ProjectChatAddressing::beginsWithPerson($input->message, $others);
    }

    /** What this person said to the others before and now words differently; null for anything else. */
    public function reworded(StreamTurnRequest $turn, Chat $chat): ?Message
    {
        $said = null === $turn->input->editOf ? null : $this->em->find(Message::class, $turn->input->editOf);

        return $said instanceof Message && self::isTalk($said) && $said->getChatId() === $chat->getId()
            && Message::personOf($said) === $turn->caller->personId() && (new MessageVersionService())->isActive($said) ? $said : null;
    }

    /** The message is part of the chat now. No answer will tell anybody that something happened here. */
    public function keep(Message $message, bool $reworded): void
    {
        $message->setMeta(MessageMeta::KEY_AMONG_PEOPLE, '1');
        $chat = $message->getChat();
        $chat?->updateTimestamp();
        $this->em->flush();
        $this->board->afterTalk($chat, $message, $reworded);
    }

    public static function isTalk(Message $message): bool
    {
        return 'IN' === $message->getDirection() && null !== $message->getMeta(MessageMeta::KEY_AMONG_PEOPLE);
    }

    private function isAnswer(?int $messageId): bool
    {
        return null !== $messageId && 'OUT' === $this->em->find(Message::class, $messageId)?->getDirection();
    }
}
