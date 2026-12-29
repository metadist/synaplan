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
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\TurnLimits;
use App\Service\Message\TurnVersions;
use App\Service\Realtime\SseWriter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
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
        private TurnVersions $versions,
        private LoggerInterface $logger,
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
                $this->recordVersion($messageId, $turn);
            }

            return 0;
        }

        $this->orchestrator->run($turn, new SseWriter(captureMode: true, sink: new SilentFrameSink()));
        if ($this->rows->oldestWaiting($chatId) === $messageId) {
            return $later;
        }
        $this->recordVersion($messageId, $turn);

        return 0;
    }

    /** An answer that was asked for again, or after an edit, takes the place of the one before. The answer stands either way. */
    private function recordVersion(int $messageId, StreamTurnRequest $turn): void
    {
        $againOf = $turn->options->again?->replaces;
        $editOf = $turn->input->editOf;
        $question = null === $againOf && null === $editOf ? null : $this->em->find(Message::class, $messageId);
        if (null === $question) {
            return;
        }
        try {
            $this->versions->linkWaited($question, $againOf, $editOf);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('The answer to a message that waited was not recorded as a version', ['message_id' => $messageId, 'exception' => $e]);
        }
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
