<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Repository\RunRepository;
use App\Service\Run\RunNotFound;

/**
 * A chat message written while a run waits with its questions is the
 * person's answer to them. The run ends there without another word, its
 * step list says the answer came as a message, and the turn of that message
 * goes on knowing what was asked.
 *
 * Only a run the caller started in this chat is touched, and only under the
 * run's claim: when the card's answers arrive first, the run goes on with
 * them and this does nothing.
 */
final readonly class ChatRunMessageAnswer
{
    /** The newest runs of the chat that are looked at; one chat has one waiting run at most. */
    private const LOOK_BACK = 5;

    public function __construct(
        private RunRepository $runs,
        private ChatRunStore $store,
        private ChatRunUnitHandler $handler,
        private ChatRunEvents $events,
    ) {
    }

    /**
     * @return list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}>|null the questions the message answers, or null when no run of the caller asked
     */
    public function take(int $chatId, int $callerId): ?array
    {
        foreach ($this->runs->chatRunsStartedBy($callerId, $chatId, self::LOOK_BACK) as $run) {
            // The row may lag a unit behind: the checkpoint says whether the run asks.
            if ($run->isTerminal()) {
                continue;
            }
            $questions = $this->close($run->getUuid(), $chatId);
            if (null !== $questions) {
                return $questions;
            }
        }

        return null;
    }

    /**
     * @return list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}>|null
     */
    private function close(string $runId, int $chatId): ?array
    {
        $state = $this->store->load($runId);
        $questions = ChatRunAsking::open($state);
        if (null === $state || null === $questions || $state->chatId !== $chatId) {
            return null;
        }

        $saved = $this->store->runs()->underClaim($state, ChatRunUnitHandler::LEASE_MS, function ($fresh) use ($questions): bool {
            $fresh = ChatRunUnitHandler::chat($fresh);
            if (ChatRunAsking::open($fresh) !== $questions) {
                return false;
            }
            try {
                $this->events->append($fresh->runId, ChatRunEvents::RESUMED, [
                    'reason' => ChatRunState::WAIT_QUESTION,
                    'by' => ChatRunQuestions::BY_MESSAGE,
                    'answers' => ChatRunQuestions::pairs($questions, []),
                ]);
                $fresh->finish(ChatRunEnd::AnsweredInChat);
                $this->events->append($fresh->runId, ChatRunEvents::ENDED, ['status' => $fresh->status->value, 'reason' => ChatRunEnd::AnsweredInChat->value]);
            } catch (RunNotFound) {
                return false;
            }

            return true;
        });
        if (null === $saved) {
            return null;
        }
        $this->handler->settle(ChatRunUnitHandler::chat($saved));

        return $questions;
    }
}
