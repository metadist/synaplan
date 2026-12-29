<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Memory\PendingMemoryExtraction;
use Psr\Log\LoggerInterface;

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
 *
 * The step never throws: it runs inside the run's one delivery, and a
 * failure there would hand the posted answer to the next caller again.
 */
final readonly class ChatRunMemory
{
    /**
     * Messages before the run's message the job may read, as a chat turn
     * hands them over. The cut is made before the caps, so neither the run's
     * own answer nor a message written while it worked (its own turn, with
     * its own job) takes the earlier turns' place.
     */
    private const HISTORY = 30;

    public function __construct(
        private MessageRepository $messages,
        private PendingMemoryExtraction $pendingMemory,
        private LoggerInterface $logger,
    ) {
    }

    public function afterAnswer(ChatRunState $state, string $answer): void
    {
        if (!$state->remembers || ChatRunStatus::Completed !== $state->status || null === $state->incomingMessageId) {
            return;
        }
        try {
            $this->queue($state, $state->incomingMessageId, $answer);
        } catch (\Throwable $e) {
            $this->logger->warning('A chat run queued no memory job', ['run_id' => $state->runId, 'exception' => $e]);
        }
    }

    private function queue(ChatRunState $state, int $incomingMessageId, string $answer): void
    {
        $message = $this->messages->find($incomingMessageId);
        if (!$message instanceof Message || $message->getChatId() !== $state->chatId
            || Message::personOf($message) !== $state->userId || 'IN' !== $message->getDirection()) {
            return;
        }

        // The turn's opt-outs were settled at hand-over; the job loads the person's memories itself.
        $this->pendingMemory->dispatch($this->pendingMemory->build(
            $message,
            $answer,
            $this->messages->findChatHistory($message->getUserId(), $state->chatId, self::HISTORY, before: $message),
            loadedMemories: [],
            disabledByRequest: false,
            disabledByUser: false,
        ));
    }
}
