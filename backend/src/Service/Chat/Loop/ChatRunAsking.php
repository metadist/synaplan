<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Run\RunNotFound;

/**
 * Carries the person's answers into the chat run that asked. Only the
 * person who started the run may answer, and only once: the answers are
 * recorded under the run's claim, then its next unit is queued.
 */
final readonly class ChatRunAsking
{
    public function __construct(
        private ChatRunRecords $records,
        private ChatRunStore $store,
        private ChatRunUnitHandler $handler,
        private MessengerChatRunUnitBus $bus,
        private ChatRunEvents $events,
    ) {
    }

    /**
     * The questions a run waits on, or null when it asks nothing right now.
     *
     * @return list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}>|null
     */
    public static function open(?ChatRunState $state): ?array
    {
        $call = $state?->pending[0] ?? null;
        if (null === $state || null === $call || ChatRunStatus::Waiting !== $state->status || ChatRunState::WAIT_QUESTION !== $state->waitReason) {
            return null;
        }

        return isset($call['answers']) ? null : ($call['questions'] ?? null);
    }

    /**
     * @throws RunNotFound           when the run is not the caller's or does not exist
     * @throws ChatRunNotAsking      when the run has no open questions
     * @throws ChatRunInvalidAnswers when the answers do not fit the questions
     */
    public function answer(string $runId, int $callerId, mixed $answers): void
    {
        if (null === $this->records->forCaller($runId, $callerId)) {
            throw new RunNotFound($runId);
        }
        $this->answerChecked($runId, $answers);
    }

    /**
     * {@see answer()} for a caller already checked, such as the incognito
     * session that owns the run.
     *
     * @throws ChatRunNotAsking      when the run has no open questions
     * @throws ChatRunInvalidAnswers when the answers do not fit the questions
     */
    public function answerChecked(string $runId, mixed $answers): void
    {
        $state = $this->store->load($runId);
        $questions = self::open($state);
        if (null === $state || null === $questions) {
            throw new ChatRunNotAsking($runId);
        }
        $accepted = ChatRunQuestions::accept($questions, $answers) ?? throw new ChatRunInvalidAnswers();

        $saved = $this->store->runs()->underClaim($state, ChatRunUnitHandler::LEASE_MS, function ($fresh) use ($questions, $accepted): bool {
            $fresh = ChatRunUnitHandler::chat($fresh);
            if (self::open($fresh) !== $questions) {
                return false;
            }
            $fresh->pending[0]['answers'] = $accepted;
            $fresh->typed = [...$fresh->typed, ...ChatRunQuestions::typedAddresses($accepted)];
            $fresh->resume();
            try {
                $this->events->append($fresh->runId, ChatRunEvents::RESUMED, ['reason' => ChatRunState::WAIT_QUESTION, 'answers' => ChatRunQuestions::pairs($questions, $accepted)]);
            } catch (RunNotFound) {
                return false;
            }

            return true;
        });
        if (null === $saved) {
            throw new ChatRunNotAsking($runId);
        }
        $saved = ChatRunUnitHandler::chat($saved);
        $this->handler->settle($saved);
        $this->bus->dispatch($saved->runId, ChatRunStep::UNIT, $saved->expectedSeq(), 0);
    }
}
