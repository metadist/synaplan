<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\Brief\ProjectBriefDispatcher;

/**
 * What starts once a run has posted its answer: the message to a linked
 * channel, the project's brief and board, the memory step, and the title of a
 * chat that has none yet. A project learns from the exchanges of its owner
 * only.
 */
final readonly class ChatRunFollowUp
{
    public function __construct(
        private ChatRunForwarding $forwarding,
        private ProjectBriefDispatcher $projectBrief,
        private ProjectBoardDispatcher $projectBoard,
        private ChatRunMemory $memory,
        private ChatRunTitle $title,
    ) {
    }

    public function afterAnswer(ChatRunState $state, Chat $chat, Message $reply): void
    {
        $this->forwarding->afterAnswer($state, $chat, $reply);
        if ($chat->getUserId() === $state->userId) {
            $this->projectBrief->afterAnswer($chat);
        }
        $this->projectBoard->afterAnswer($chat, $state->userId, ChatRunQuestions::answeredIn($state->messages));
        $this->memory->afterAnswer($state, ChatRunDelivery::text($state));
    }

    /** A model writes the title and may take its time, so the answer counts as delivered before. */
    public function afterDelivery(ChatRunState $state, Chat $chat): void
    {
        $this->title->afterAnswer($state, $chat);
    }
}
