<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Run;
use App\Repository\MessageMetaRepository;
use App\Repository\RunRepository;
use App\Service\Run\RunNotFound;
use Psr\Clock\ClockInterface;

/**
 * What the chat asks about a chat run, and its Stop: where the run stands,
 * its events from a cursor, the steps it keeps, the runs of a chat, and the
 * chats that work or wait. Every answer is for the person who started the run; anyone
 * else, and an id that is not a chat run, gets "not found".
 */
final readonly class ChatRunView
{
    /** The runs of one chat the card can ask for at once. */
    public const CHAT_RUNS_MAX = 50;

    public function __construct(
        private ChatRunReader $reader,
        private ChatRunRecords $records,
        private RunRepository $runs,
        private MessageMetaRepository $metas,
        private ChatRunStarter $starter,
        private ChatRunStepLog $kept,
        private ClockInterface $clock,
        private ChatRunStore $store,
        private ChatRunReapPolicy $policy,
        private ChatRunCodeStop $scripts,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RunNotFound when the run is not the caller's or does not exist
     */
    public function show(string $runId, int $callerId): array
    {
        return $this->describe($this->own($runId, $callerId));
    }

    /**
     * @return array{status: string, events: list<array{seq: int, event: string, data: array<string, mixed>}>}
     *
     * @throws RunNotFound when the run is not the caller's or does not exist
     */
    public function events(string $runId, int $callerId, int $after): array
    {
        $run = $this->own($runId, $callerId);

        return ['status' => $run->getStatus(), 'events' => $this->reader->events($runId, $callerId, max(0, $after))];
    }

    /**
     * The steps the run keeps in the chat, also after its event log is gone.
     *
     * @return array{status: string, steps: list<array{seq: int, event: string, data: array<string, mixed>, at: int}>}
     *
     * @throws RunNotFound when the run is not the caller's or does not exist
     */
    public function steps(string $runId, int $callerId): array
    {
        $run = $this->own($runId, $callerId);

        return ['status' => $run->getStatus(), 'steps' => $this->kept->ofRun($runId)];
    }

    /**
     * Asks a run that is not finished to stop; what it wrote so far stays.
     *
     * @return array{status: string, stopping: bool}
     *
     * @throws RunNotFound when the run is not the caller's or does not exist
     */
    public function stop(string $runId, int $callerId): array
    {
        $run = $this->own($runId, $callerId);
        if ($run->isTerminal()) {
            return ['status' => $run->getStatus(), 'stopping' => false];
        }
        $this->starter->stop($runId);
        // A run that waits has no unit to see the stop: end it here.
        $state = $this->store->load($runId);
        if (null !== $state) {
            $this->policy->stopWaiting($state);
            // A unit that waits for a script would hold the run until the script ends: end the script.
            $this->scripts->stop($state);
        }

        return ['status' => $run->getStatus(), 'stopping' => true];
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function ofChat(int $chatId, int $callerId): array
    {
        if ($chatId < 1 || $callerId < 1) {
            return [];
        }

        return array_map($this->describe(...), $this->runs->chatRunsStartedBy($callerId, $chatId, self::CHAT_RUNS_MAX));
    }

    /**
     * @return array{working: list<int>, needsYou: list<int>} chat ids
     */
    public function marks(int $callerId): array
    {
        $working = [];
        $needsYou = [];
        foreach ($this->runs->chatsWithChatRunsIn($callerId, [Run::STATUS_QUEUED, Run::STATUS_RUNNING, Run::STATUS_WAITING]) as $row) {
            // A run that waits for its media is still working, not waiting for its person.
            if (Run::STATUS_WAITING === $row['status'] && ChatRunState::WAIT_MEDIA !== $row['waitReason']) {
                $needsYou[$row['chatId']] = true;
            } else {
                $working[$row['chatId']] = true;
            }
        }

        return ['working' => array_keys($working), 'needsYou' => array_keys($needsYou)];
    }

    /**
     * @throws RunNotFound
     */
    private function own(string $runId, int $callerId): Run
    {
        $this->reader->assertCaller($runId, $callerId);

        return $this->records->forCaller($runId, $callerId) ?? throw new RunNotFound($runId);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Run $run): array
    {
        $chatId = $run->getChatId();
        $reply = null === $chatId ? null : $this->metas->findMessageInChatByMeta($chatId, ChatRunDelivery::META, $run->getUuid());

        return [
            'id' => $run->getUuid(),
            'chatId' => $chatId,
            'messageId' => $reply?->getId(),
            'status' => $run->getStatus(),
            'waitReason' => $run->getWaitReason(),
            'reason' => $run->getOutcome(),
            'steps' => $run->getSteps(),
            'startedAt' => $run->getStarted() ?? $run->getCreated(),
            'finishedAt' => $run->getFinished(),
            // Only a run that asks has questions, so only that run's checkpoint is read.
            'questions' => ChatRunState::WAIT_QUESTION === $run->getWaitReason() && Run::STATUS_WAITING === $run->getStatus() ? ChatRunAsking::open($this->store->load($run->getUuid())) : null,
            'continuable' => ChatRunContinuation::offered($run->getOutcome(), $run->getFinished(), null !== $reply, $this->clock->now()->getTimestamp()),
        ];
    }
}
