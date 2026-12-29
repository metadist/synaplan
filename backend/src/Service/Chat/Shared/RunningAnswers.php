<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Run;
use App\Repository\RunRepository;
use App\Repository\SharedChatRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Run\RunStoreUnavailable;

/**
 * Whether an answer is being written in a chat, whoever asked for it: by a
 * turn, or by a run that goes on in the background. A run that waits for its
 * person writes nothing, so it holds nobody up, and neither does one whose
 * person may no longer write here: it ends at its next step. Without the
 * store that remembers what is running, nothing is.
 */
final readonly class RunningAnswers
{
    public function __construct(
        private ChatRunService $turns,
        private RunRepository $runs,
        private ChatRunStore $checkpoints,
        private SharedChatRepository $rows,
        private ChatWriters $writers,
        private UserRepository $users,
    ) {
    }

    public function in(Chat $chat): bool
    {
        $chatId = (int) $chat->getId();
        if ($this->turns->isAnsweringInChat($chatId)) {
            return true;
        }
        foreach ($this->runs->openChatRunsIn($chatId, [$chat->getUserId(), ...$this->rows->otherWriters($chatId)]) as $run) {
            $waitsForItsPerson = Run::STATUS_WAITING === $run['status'] && ChatRunState::WAIT_MEDIA !== $run['waitReason'];
            if (!$waitsForItsPerson && $this->isKept($run['uuid']) && $this->writers->allows($this->users->find($run['userId']), $chat)) {
                return true;
            }
        }

        return false;
    }

    /** The question whose answer broke off in the chat, because the process that wrote it is gone. */
    public function brokenOffIn(Chat $chat): ?Message
    {
        return $this->turns->brokenOffIn((int) $chat->getId());
    }

    /** A run whose state is gone will never write again, whatever its row says. */
    private function isKept(string $runId): bool
    {
        try {
            return null !== $this->checkpoints->load($runId);
        } catch (RunStoreUnavailable) {
            return false;
        }
    }
}
