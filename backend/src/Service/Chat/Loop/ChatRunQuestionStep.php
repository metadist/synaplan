<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Project\Board\ProjectBoardDispatcher;

/**
 * What a unit does with an `ask_user` call at the head of the pending
 * calls: ask and wait, or hand the answers to the model once they are in.
 */
final readonly class ChatRunQuestionStep
{
    public function __construct(
        private ChatRunEvents $events,
        private ?ProjectBoardDispatcher $projectBoard = null,
    ) {
    }

    /**
     * @return bool false when the run now waits for the person
     */
    public function settle(ChatRunState $state): bool
    {
        $call = $state->pending[0];
        $questions = $call['questions'] ?? ChatRunQuestions::parse($call['args']);
        if (null === $questions) {
            return $this->told($state, ChatRunQuestions::INVALID);
        }
        if (isset($call['answers'])) {
            return $this->told($state, ChatRunQuestions::result($questions, $call['answers']));
        }
        if (!isset($call['questions'])) {
            $state->pending[0]['questions'] = $questions;
            $this->events->append($state->runId, ChatRunEvents::WAITING, ['reason' => ChatRunState::WAIT_QUESTION, 'questions' => $questions]);
            if (null === $state->incognito) {
                // The answer may wait for days: the board reads what the person said now,
                // and what they answered on the cards before this one.
                $this->projectBoard?->whileAsking($state->chatId, $state->userId, $state->runId, implode("\n", array_column($questions, 'text')), ChatRunQuestions::answeredIn($state->messages));
            }
        }
        $state->waitForQuestion();

        return false;
    }

    private function told(ChatRunState $state, string $text): bool
    {
        $call = array_shift($state->pending);
        if (null !== $call) {
            $state->messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'name' => $call['name'], 'content' => $text];
        }

        return true;
    }
}
