<?php

declare(strict_types=1);

namespace App\Service\Message;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\MessageRepository;

/**
 * Records a new answer as a version of the one before, and an edited question
 * as a version of the earlier wording. The page that asked does it when the
 * answer is there. After a message that had to wait there may be no page any
 * more, so the worker that answered it does.
 */
final readonly class TurnVersions
{
    public const AGAIN = 'again';
    public const EDIT = 'edit';

    public function __construct(
        private MessageRepository $messages,
        private MessageVersionService $versions,
    ) {
    }

    /**
     * @param Message $newer the new answer
     * @param Message $older the earlier answer (again) or the earlier question (edit)
     *
     * @throws \InvalidArgumentException when the two cannot be linked
     */
    public function link(string $kind, Message $newer, Message $older): void
    {
        if (null === $newer->getChatId() || $newer->getChatId() !== $older->getChatId()) {
            throw new \InvalidArgumentException('Those messages are not in the same chat');
        }
        $question = $this->questionOf($newer);
        if (self::AGAIN === $kind) {
            $this->versions->linkAgain($newer, $older);
            if (null !== $question && $question->getId() !== $this->questionOf($older)?->getId()) {
                $this->versions->hideAgainQuestion($question, $older);
            }
        } else {
            if (null === $question) {
                throw new \InvalidArgumentException('The edited question was not saved');
            }
            $this->versions->linkEdit($question, $older, $newer, $this->between($older, $question));
        }
        $this->messages->flush();
    }

    /**
     * After the turn of a message that waited. Nothing happens without an
     * answer, or when what it was to replace is not this person's in this chat.
     */
    public function linkWaited(Message $question, ?int $againOf, ?int $editOf): void
    {
        $older = $this->messages->find($againOf ?? $editOf ?? 0);
        $newer = $this->ofTurn($question, 'OUT');
        if (null === $older || null === $newer || $older->getDirection() !== (null !== $againOf ? 'OUT' : 'IN')
            || $older->getChatId() !== $question->getChatId() || Message::personOf($older) !== Message::personOf($question)) {
            return;
        }
        $this->link(null !== $againOf ? self::AGAIN : self::EDIT, $newer, $older);
    }

    private function questionOf(Message $answer): ?Message
    {
        return $this->ofTurn($answer, 'IN');
    }

    /** The app of each person numbers their turns, so two people in one chat can have the same number. */
    private function ofTurn(Message $message, string $direction): ?Message
    {
        if (null === $message->getChatId()) {
            return null;
        }
        $turn = ['chatId' => $message->getChatId(), 'trackingId' => $message->getTrackingId(), 'direction' => $direction];
        foreach ($this->messages->findBy($turn, ['id' => 'DESC']) as $candidate) {
            if ($candidate->getId() !== $message->getId() && Message::personOf($candidate) === Message::personOf($message)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * What the edited question replaces: the turns this person had after the
     * old one. What others wrote meanwhile stays, and so does what this person
     * said to them.
     *
     * @return list<Message>
     */
    private function between(Message $oldQuestion, Message $newQuestion): array
    {
        return array_values(array_filter(
            $this->messages->findBy(['chatId' => $oldQuestion->getChatId()]),
            static fn (Message $message): bool => $message->getId() > $oldQuestion->getId()
                && $message->getId() < $newQuestion->getId()
                && Message::personOf($message) === Message::personOf($newQuestion)
                && null === $message->getMeta(MessageMeta::KEY_AMONG_PEOPLE),
        ));
    }
}
