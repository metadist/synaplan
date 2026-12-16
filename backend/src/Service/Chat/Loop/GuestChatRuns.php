<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\GuestSession;
use App\Repository\RunRepository;
use App\Service\Chat\GuestSessionService;
use App\Service\Run\RunKeyspace;
use App\Service\Run\RunNotFound;

/**
 * What a guest's page asks about the runs of the guest's chat: where a run
 * stands, its events and steps, its Stop, the answers to its questions,
 * and "Keep going".
 *
 * Every guest's run belongs to the one account all guests share, so that
 * account proves nothing. A run is the guest's when it runs in the chat of
 * the guest's session, and that session has not run out. Anyone else, and
 * any other id, gets "not found".
 */
final readonly class GuestChatRuns
{
    public function __construct(
        private GuestSessionService $guests,
        private RunRepository $runs,
        private ChatRunView $view,
        private ChatRunAsking $asking,
        private ChatRunContinuation $continuation,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RunNotFound
     */
    public function show(string $runId, GuestSession $session): array
    {
        return $this->view->show($runId, $this->own($runId, $session));
    }

    /**
     * @return array{status: string, events: list<array{seq: int, event: string, data: array<string, mixed>}>}
     *
     * @throws RunNotFound
     */
    public function events(string $runId, GuestSession $session, int $after): array
    {
        return $this->view->events($runId, $this->own($runId, $session), $after);
    }

    /**
     * @return array{status: string, steps: list<array{seq: int, event: string, data: array<string, mixed>, at: int}>}
     *
     * @throws RunNotFound
     */
    public function steps(string $runId, GuestSession $session): array
    {
        return $this->view->steps($runId, $this->own($runId, $session));
    }

    /**
     * @return array{status: string, stopping: bool}
     *
     * @throws RunNotFound
     */
    public function stop(string $runId, GuestSession $session): array
    {
        return $this->view->stop($runId, $this->own($runId, $session));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RunNotFound
     * @throws ChatRunNotAsking
     * @throws ChatRunInvalidAnswers
     */
    public function answer(string $runId, GuestSession $session, mixed $answers): array
    {
        $callerId = $this->own($runId, $session);
        $this->asking->answer($runId, $callerId, $answers);

        return $this->view->show($runId, $callerId);
    }

    /**
     * "Keep going" costs the guest a message, like a new one: the trial
     * limit holds for everything the guest's runs do. A repeated call that
     * finds the run an earlier call started costs nothing more.
     *
     * @return array<string, mixed> the run that goes on
     *
     * @throws RunNotFound
     * @throws GuestTrialUsedUp
     * @throws ChatRunNotContinuable
     * @throws ChatLoopOff
     */
    public function continue(string $runId, GuestSession $session): array
    {
        $callerId = $this->own($runId, $session);
        if (!$this->guests->checkLimit($session)) {
            throw new GuestTrialUsedUp();
        }
        $next = $this->continuation->start($runId, $callerId);
        if ($next->opened) {
            $this->guests->incrementCount($session);
        }

        return $this->view->show($next->runId, $callerId);
    }

    /**
     * The runs of the guest's chat, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function ofChat(GuestSession $session): array
    {
        $callerId = $this->caller($session);
        $chatId = $session->getChatId();

        return null === $callerId || null === $chatId ? [] : $this->view->ofChat($chatId, $callerId);
    }

    /**
     * @return int the account every guest's run belongs to
     *
     * @throws RunNotFound when the run is not one of this session's chat
     */
    private function own(string $runId, GuestSession $session): int
    {
        $callerId = $this->caller($session);
        $chatId = $session->getChatId();
        if (null === $callerId || null === $chatId || !RunKeyspace::runs()->isValid($runId)) {
            throw new RunNotFound($runId);
        }
        $run = $this->runs->findOneForUser($runId, $callerId);
        if (null === $run || $run->getChatId() !== $chatId) {
            throw new RunNotFound($runId);
        }

        return $callerId;
    }

    private function caller(GuestSession $session): ?int
    {
        if ($session->isExpired()) {
            return null;
        }
        $id = $this->guests->getProcessingUser()?->getId();

        return null !== $id && $id > 0 ? $id : null;
    }
}
