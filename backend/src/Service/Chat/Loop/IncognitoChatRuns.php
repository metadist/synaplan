<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Run\RunKeyspace;
use App\Service\Run\RunNotFound;

/**
 * What the tab asks about the runs of its incognito session: where a run
 * stands with its answer and files, its events, its Stop, the answers to
 * its questions, and "Keep going". An incognito run has no row: all of it
 * is read from its checkpoint in Redis.
 *
 * Only the account that owns the session, with the session's own secret,
 * reaches a run of it. Anyone else, and any other id, gets "not found".
 */
final readonly class IncognitoChatRuns
{
    public function __construct(
        private ChatRunStore $store,
        private IncognitoSessions $sessions,
        private ChatRunEvents $events,
        private ChatRunStarter $starter,
        private ChatRunStop $stopper,
        private ChatRunAsking $asking,
        private ChatFileRepository $files,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RunNotFound
     */
    public function show(string $runId, int $callerId, string $session): array
    {
        return $this->describe($this->own($runId, $callerId, $session), $callerId, $session);
    }

    /**
     * @return array{status: string, events: list<array{seq: int, event: string, data: array<string, mixed>}>}
     *
     * @throws RunNotFound
     */
    public function events(string $runId, int $callerId, string $session, int $after): array
    {
        $state = $this->own($runId, $callerId, $session);

        return ['status' => $state->status->value, 'events' => $this->events->replay($runId, max(0, $after))];
    }

    /**
     * @return array{status: string, stopping: bool}
     *
     * @throws RunNotFound
     */
    public function stop(string $runId, int $callerId, string $session): array
    {
        $state = $this->own($runId, $callerId, $session);
        if ($state->isTerminal()) {
            return ['status' => $state->status->value, 'stopping' => false];
        }
        $this->stopper->stop($runId);

        return ['status' => $state->status->value, 'stopping' => true];
    }

    /**
     * @throws RunNotFound
     * @throws ChatRunNotAsking
     * @throws ChatRunInvalidAnswers
     */
    public function answer(string $runId, int $callerId, string $session, mixed $answers): void
    {
        $this->own($runId, $callerId, $session);
        $this->asking->answerChecked($runId, $answers);
    }

    /**
     * "Keep going" for an incognito run: a new run of the same session goes
     * on from where this one stopped.
     *
     * @return string the id of the run that goes on
     *
     * @throws RunNotFound
     * @throws ChatRunNotContinuable
     * @throws ChatLoopOff
     */
    public function continue(string $runId, int $callerId, string $session): string
    {
        $old = $this->own($runId, $callerId, $session);
        if (!$this->continuable($old, $session)) {
            throw new ChatRunNotContinuable($runId);
        }

        return $this->starter->start(new ChatRunRequest(
            $old->userId,
            $callerId,
            0,
            null,
            new ChatRunPrompt($old->provider, $old->model, $old->locale, $old->basePrompt, ChatRunContinuation::transcript($old, $this->store->brokeOff($old)), $old->rates, new ChatRunTokenLimits($old->window, $old->maxOutput, $old->thinking), false, new ChatRunIncognito($session, $old->savedContext)),
            '',
            ChatRunContinuation::KEY.$runId,
            null,
            null,
            $old,
        ))->runId;
    }

    /**
     * @throws RunNotFound when the run is not one of this session of this caller
     */
    private function own(string $runId, int $callerId, string $session): ChatRunState
    {
        if ($callerId < 1 || !IncognitoSecret::isHash($session) || !RunKeyspace::runs()->isValid($runId)
            || !$this->sessions->owns($callerId, $session) || !$this->sessions->hasRun($session, $runId)) {
            throw new RunNotFound($runId);
        }
        $state = $this->store->load($runId);
        if (null === $state || $state->userId !== $callerId || null === $state->incognito || !hash_equals($state->incognito, $session)) {
            throw new RunNotFound($runId);
        }

        return $state;
    }

    /**
     * Only the session's latest run may go on, once it ended for a reason
     * "Keep going" is for, and only while no run of the session works.
     */
    private function continuable(ChatRunState $state, string $session): bool
    {
        if (!$state->isTerminal() || !\in_array($state->end, ChatRunContinuation::ENDS, true)) {
            return false;
        }
        $runs = $this->sessions->runs($session);
        // A run id is a ULID: the greatest one started last.
        rsort($runs, \SORT_STRING);

        return ($runs[0] ?? null) === $state->runId;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(ChatRunState $state, int $callerId, string $session): array
    {
        $terminal = $state->isTerminal();
        $waiting = ChatRunStatus::Waiting === $state->status;

        return [
            'id' => $state->runId,
            'chatId' => null,
            'messageId' => null,
            'status' => $state->status->value,
            'waitReason' => $waiting ? $state->waitReason : null,
            'reason' => $state->end?->value,
            'steps' => $state->steps,
            'startedAt' => $state->startedAt > 0 ? $state->startedAt : $state->updatedAt(),
            'finishedAt' => $terminal ? $state->updatedAt() : null,
            'questions' => ChatRunAsking::open($state),
            'continuable' => $this->continuable($state, $session),
            'stopping' => $this->stopper->requested($state->runId, $terminal),
            'answer' => $terminal ? ChatRunDelivery::text($state) : null,
            'files' => $this->shown($state, $callerId, $session),
        ];
    }

    /**
     * @return list<array{id: int, filename: string, path: string, size: int, type: string, mime: string}>
     */
    private function shown(ChatRunState $state, int $callerId, string $session): array
    {
        if ([] === $state->shown) {
            return [];
        }
        $sessionFiles = $this->sessions->files($session);
        $out = [];
        foreach ($state->shown as $id) {
            $file = $this->files->findIncognito($callerId, $sessionFiles, $id);
            if ($file instanceof File) {
                $out[] = [
                    'id' => (int) $file->getId(),
                    'filename' => $file->getFileName(),
                    'path' => $file->getFilePath(),
                    'size' => $file->getFileSize(),
                    'type' => $file->getFileType(),
                    'mime' => $file->getFileMime(),
                ];
            }
        }

        return $out;
    }
}
