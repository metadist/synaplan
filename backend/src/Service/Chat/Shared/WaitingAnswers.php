<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Message\AnswerWaitingMessagesCommand;
use App\Repository\SharedChatRepository;
use App\Service\Chat\Run\SilentFrameSink;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamFailureReporter;
use App\Service\Chat\Stream\TurnLimits;
use App\Service\Realtime\SseWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Answers the messages that wait in a chat several people write in, the
 * oldest first. Everything is asked again when a message gets its turn: the
 * right to write, the account and its limits may have changed since.
 */
final readonly class WaitingAnswers
{
    /** Seconds between two looks at a chat that is busy: soon at first, then less and less often. */
    private const SOONEST = 2;
    private const LATEST = 30;

    /** A message that waits longer than this without anybody being answered may have lost its job (seconds). */
    private const FORGOTTEN_AFTER = 120;

    public function __construct(
        private SharedChatRepository $rows,
        private SharedChatTurns $turns,
        private ChatStreamOrchestrator $orchestrator,
        private TurnLimits $limits,
        private StreamFailureReporter $failures,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Answers one message, when the chat is free.
     *
     * @return int|null the seconds after which to ask again; null when nobody waits any more
     */
    public function answerNext(int $chatId): ?int
    {
        $messageId = $this->rows->oldestWaiting($chatId);
        $message = null === $messageId ? null : $this->em->find(Message::class, $messageId);
        $chat = $this->em->find(Chat::class, $chatId);
        if (null === $message || null === $chat) {
            return null;
        }
        $personId = Message::personOf($message);
        $person = $this->em->find(User::class, $personId);
        $turn = $person instanceof User && $person->isActive() ? WaitingTurn::restore($message, $person) : null;
        if (null === $turn || !$this->turns->mayWrite($turn->caller, $chat)) {
            // The message stays where it is, and nobody is answered on it.
            $this->turns->endWaiting($message, Message::STATUS_UNANSWERED);
            if (null === $person) {
                // It came in while its account was being deleted, so its words are still there.
                $this->rows->forget($personId);
            }

            return 0;
        }
        $later = min(self::LATEST, max(self::SOONEST, intdiv(time() - $message->getUnixTimestamp(), 10)));
        if ($this->turns->isBusy($chat)) {
            return $later;
        }
        if (null !== $this->limits->errorFor($turn->caller->user)) {
            if ($this->turns->endWaiting($message, 'processing')) {
                $this->failures->storeRefusal($turn, $message, $this->translator->trans('plan.limit_reached', [], 'ai_errors', $turn->caller->uiLanguage));
            }

            return 0;
        }

        $this->orchestrator->run($turn, new SseWriter(captureMode: true, sink: new SilentFrameSink()));

        return $this->rows->oldestWaiting($chatId) === $messageId ? $later : 0;
    }

    /** A job can be lost with its worker. Then the chat looks as if it would still answer, and never does. */
    public function wake(): void
    {
        foreach ($this->rows->chatsWaitingSince(time() - self::FORGOTTEN_AFTER) as $chatId) {
            $chat = $this->em->find(Chat::class, $chatId);
            if ($chat instanceof Chat && !$this->turns->isBusy($chat)) {
                $this->bus->dispatch(new AnswerWaitingMessagesCommand($chatId));
            }
        }
    }
}
