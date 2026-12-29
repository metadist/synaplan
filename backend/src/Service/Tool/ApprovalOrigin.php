<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Run;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Repository\SavedTaskRunRepository;

/**
 * Where an approval was asked for, as the app shows it: the chat of a chat
 * message or of a chat run, or the saved task of a task run. An approval a
 * chat run asked for (`chat_run:<run>`) belongs to that run's chat and names
 * the run, so its card shows there under the answer that waits for it.
 */
final readonly class ApprovalOrigin
{
    private const CHAT_RUN_PREFIX = 'chat_run:';

    public function __construct(
        private MessageRepository $messages,
        private SavedTaskRunRepository $savedTaskRuns,
        private RunRepository $runs,
    ) {
    }

    public function of(string $requestedBy): ApprovalReference
    {
        if (str_starts_with($requestedBy, self::CHAT_RUN_PREFIX)) {
            $run = $this->runs->findOneByUuid(substr($requestedBy, \strlen(self::CHAT_RUN_PREFIX)));

            return $run instanceof Run && Run::KIND_CHAT === $run->getKind() && null !== $run->getChatId()
                ? new ApprovalReference(ApprovalReference::KIND_CHAT, $requestedBy, chatId: $run->getChatId(), chatRunId: $run->getUuid())
                : ApprovalReference::parse($requestedBy);
        }

        $reference = ApprovalReference::parse($requestedBy);
        if (ApprovalReference::KIND_CHAT === $reference->kind && null !== $reference->messageId) {
            $message = $this->messages->find($reference->messageId);

            return null !== $message ? $reference->withChatId((int) $message->getChatId()) : $reference;
        }
        if (ApprovalReference::KIND_TASK_RUN === $reference->kind && null !== $reference->runId) {
            $run = $this->savedTaskRuns->find($reference->runId);

            return null !== $run ? $reference->withTaskId($run->getSavedTaskId()) : $reference;
        }

        return $reference;
    }
}
