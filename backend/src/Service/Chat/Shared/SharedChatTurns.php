<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Message\AnswerWaitingMessagesCommand;
use App\Message\PublishChatActivity;
use App\Repository\SharedChatRepository;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnRequest;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Who may write in a chat, and whose turn it is where several people do.
 * Answers come one after the other there: a message that comes in while
 * another answer is being written, or while others wait, is stored and waits
 * as well. {@see WaitingAnswers} answers it when the chat is free. What people
 * say to each other there gets no answer ({@see TalkAmongPeople}).
 *
 * In a chat one person writes in there is no such order. It is not locked,
 * and nobody looks whether an answer is being written.
 */
final readonly class SharedChatTurns
{
    /** Most answers take longer than this. */
    private const FIRST_LOOK_MS = 2_000;

    /** More than a turn needs to store its message. A request that dies in between holds the chat this long. */
    private const LOCK_SECONDS = 30;

    public function __construct(
        private ChatWriters $writers,
        private SharedChats $shared,
        private RunningAnswers $running,
        private SharedChatRepository $rows,
        private LockFactory $locks,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private TalkAmongPeople $talk,
    ) {
    }

    /** A visitor writes with the account of the site: never into what others lent that account. */
    public function mayWrite(StreamCaller $caller, Chat $chat): bool
    {
        return null === $caller->personId()
            ? $chat->getUserId() === $caller->user->getId()
            : $this->writers->allows($caller->user, $chat);
    }

    /** Whether this turn has to look if it is its turn. One that waited always has to. */
    public function takesTurns(StreamTurnRequest $turn, Chat $chat): bool
    {
        return null !== $turn->input->waitingMessageId || (null !== $turn->caller->personId() && $this->shared->counts($chat));
    }

    /**
     * Nobody else starts an answer or stores a message in this chat until the
     * returned function is called. When the locks are down, two people who
     * write in the same moment may both be answered at once; that is better
     * than no answer. What the chat says about itself is read again: it may
     * have left its project while this turn waited to get in.
     *
     * @return \Closure(): void
     */
    public function lock(Chat $chat): \Closure
    {
        $lock = $this->locks->createLock('chat-turns-'.$chat->getId(), self::LOCK_SECONDS);
        try {
            $lock->acquire(true);
        } catch (LockException $e) {
            $this->logger->warning('A shared chat could not be locked', ['chat_id' => $chat->getId(), 'exception' => $e]);
        }
        $this->em->refresh($chat);

        return function () use ($lock, $chat): void {
            try {
                $lock->release();
            } catch (LockException $e) {
                $this->logger->warning('A shared chat was not unlocked', ['chat_id' => $chat->getId(), 'exception' => $e]);
            }
        };
    }

    /** Whether the message is for the others in the chat and not for the AI. Ask only while the chat is locked. */
    public function isTalk(StreamTurnRequest $turn, Chat $chat, ?int $repliesTo): bool
    {
        return $this->talk->has($turn, $chat, $repliesTo);
    }

    /** Whether this person sends the others more than anybody can write. Counts the message. */
    public function talkComesTooFast(StreamTurnRequest $turn): bool
    {
        return $this->talk->comesTooFast($turn);
    }

    /** What this turn words differently, when that was said to the others too: the same message gets the new words. */
    public function reworded(StreamTurnRequest $turn, Chat $chat): ?Message
    {
        return $this->talk->reworded($turn, $chat);
    }

    /** The stored message gets no answer and waits for none, also while another answer is being written. */
    public function keepTalk(Message $message, bool $reworded): void
    {
        $this->talk->keep($message, $reworded);
        $this->announce($message);
    }

    public function isBusy(Chat $chat): bool
    {
        return $this->running->in($chat);
    }

    /** Nobody is being answered in the chat, and nobody waits for it. */
    public function isFree(Chat $chat): bool
    {
        return null === $this->rows->oldestWaiting((int) $chat->getId()) && !$this->isBusy($chat);
    }

    /**
     * The next answer starts. When the process of the one before died, its
     * question will never be answered. Left as it is, the model would read it
     * and answer it along with the next one. Ask only while the chat is
     * locked and nobody is being answered.
     */
    public function closeBrokenOff(Chat $chat): void
    {
        $question = $this->running->brokenOffIn($chat);
        if (null !== $question) {
            $this->rows->leaveUnanswered((int) $question->getId());
            $this->em->refresh($question);
        }
    }

    /** Whether an answer that had ended may go on in this chat now. It is refused rather than put in the line. */
    public function mayGoOn(?Chat $chat): bool
    {
        return null === $chat || !$this->shared->counts($chat) || $this->isFree($chat);
    }

    /**
     * The stored message waits from now on, with what its turn needs. One job
     * looks after everybody who waits in a chat. With one for each message, a
     * single worker would write all their answers before it tells anybody.
     */
    public function wait(Message $message, StreamTurnRequest $turn): void
    {
        WaitingTurn::keep($message, $turn);
        $this->em->flush();
        $chatId = (int) $message->getChatId();
        if ($this->rows->oldestWaiting($chatId) === $message->getId()) {
            $this->dispatch(new AnswerWaitingMessagesCommand($chatId), self::FIRST_LOOK_MS);
        }
        $this->announce($message);
    }

    /** The message that waited, when its turn has come. Ask only while the chat is locked. */
    public function claim(int $messageId, Chat $chat): ?Message
    {
        if ($this->rows->oldestWaiting((int) $chat->getId()) !== $messageId || $this->isBusy($chat)) {
            return null;
        }
        $this->closeBrokenOff($chat);
        $message = $this->em->find(Message::class, $messageId);

        return null !== $message && $this->endWaiting($message, 'processing') ? $message : null;
    }

    /**
     * The message no longer waits and has this status from now on.
     *
     * @return bool false when somebody else was faster
     */
    public function endWaiting(Message $message, string $status): bool
    {
        if (!$this->rows->endWaiting((int) $message->getId(), $status)) {
            return false;
        }
        $this->em->refresh($message);
        $message->removeMeta(WaitingTurn::META);
        $this->em->flush();
        $this->announce($message);

        return true;
    }

    /** Everybody who reads the chat learns that somebody wrote in it, and not what. */
    public function announce(Message $message): void
    {
        $this->dispatch(new PublishChatActivity((int) $message->getChatId(), 'IN', $message->authorId()));
    }

    /** The message is stored either way: the scheduler finds one that waits without a job. */
    private function dispatch(object $job, int $delayMs = 0): void
    {
        try {
            $this->bus->dispatch($job, $delayMs > 0 ? [new DelayStamp($delayMs)] : []);
        } catch (\Throwable $e) {
            $this->logger->warning('A job of a shared chat was not queued', ['job' => $job::class, 'exception' => $e]);
        }
    }
}
