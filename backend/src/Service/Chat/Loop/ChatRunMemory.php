<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Memory\PendingMemoryExtraction;

/**
 * The memory step of a chat run, the same one a chat turn runs after its
 * answer (§0 #200): once a run has posted its answer, the memory job reads
 * the person's message and their messages before it. The model never saves
 * a memory itself.
 *
 * The turn decided at hand-over whether memories are learned at all
 * ({@see ChatRunState::$remembers}): incognito, a widget, a project chat, a
 * request or setting that turns them off say no there. Only a run that
 * completed learns; a run that was stopped, failed or ran out of budget
 * learns nothing, like a chat turn that has no answer. The job checks the
 * person's setting and the project wall again when it runs.
 */
final readonly class ChatRunMemory
{
    /** Messages before the run's message the job may read, as a chat turn hands them over. */
    private const HISTORY = 30;

    public function __construct(
        private MessageRepository $messages,
        private PendingMemoryExtraction $pendingMemory,
    ) {
    }

    public function afterAnswer(ChatRunState $state, string $answer): void
    {
        if (!$state->remembers || ChatRunStatus::Completed !== $state->status || null === $state->incomingMessageId) {
            return;
        }
        $message = $this->messages->find($state->incomingMessageId);
        if (!$message instanceof Message || $message->getChatId() !== $state->chatId
            || $message->getUserId() !== $state->userId || 'IN' !== $message->getDirection()) {
            return;
        }

        $this->pendingMemory->dispatch($this->pendingMemory->build(
            $message,
            $answer,
            $this->before($message, $state),
            [],
            false,
            false,
        ));
    }

    /**
     * The chat's messages written before the run's message. A message the
     * person wrote while the run worked is its own turn, with its own job.
     *
     * @return list<Message>
     */
    private function before(Message $message, ChatRunState $state): array
    {
        $history = $this->messages->findChatHistory($state->userId, $state->chatId, self::HISTORY, excludeMessageId: $message->getId());

        return array_values(array_filter(
            $history,
            static fn (Message $earlier): bool => $earlier->getUnixTimestamp() < $message->getUnixTimestamp()
                || ($earlier->getUnixTimestamp() === $message->getUnixTimestamp() && $earlier->getId() < $message->getId()),
        ));
    }
}
