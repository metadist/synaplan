<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Run\RunClaim;
use App\Service\Run\RunState;
use App\Service\Run\RunUnitHandler;
use App\Service\Run\RunUnitResult;
use Psr\Log\LoggerInterface;

/**
 * Chat run units on the run kernel: one unit is the tool calls of the last
 * model answer and one model call. A run that ended is checked before its
 * checkpoint ({@see ChatRunCheck}). After the checkpoint a finished run is
 * posted into its chat, and then the `BRUNS` row follows.
 */
final readonly class ChatRunUnitHandler implements RunUnitHandler
{
    /** Four minutes; a live unit renews it between its calls. */
    public const LEASE_MS = 240_000;

    public function __construct(
        private ChatRunStep $step,
        private ChatRunCheck $check,
        private ChatRunRecords $records,
        private ChatRunDelivery $delivery,
        private ChatRunApprovals $approvals,
        private LoggerInterface $logger,
        private ChatRunMediaWait $media,
    ) {
    }

    public function knows(string $unit): bool
    {
        return ChatRunStep::UNIT === $unit;
    }

    public function leaseMs(RunState $state, string $unit): int
    {
        return self::LEASE_MS;
    }

    public function run(RunState $state, string $unit, RunClaim $claim): RunUnitResult
    {
        $chat = self::chat($state);
        $next = $this->step->run($chat, $claim);
        if (null === $next) {
            $this->checkBeforeDelivery($chat, $claim);
        }

        return new RunUnitResult($next);
    }

    public function cancel(RunState $state): RunUnitResult
    {
        $this->step->stop(self::chat($state));

        return RunUnitResult::done();
    }

    public function after(RunState $state, string $unit, RunUnitResult $result): void
    {
        $this->settle(self::chat($state));
    }

    /**
     * Deliver a finished run, then bring the row up to date. A page with no
     * stream open reads the chat again once the row says the run ended, so
     * the answer is posted first. A run that ended while it waited leaves no
     * approval card open. Never throws: the checkpoint is already written.
     */
    public function settle(ChatRunState $state): void
    {
        try {
            $this->delivery->deliver($state);
        } catch (\Throwable $e) {
            $this->logger->warning('A chat run was not delivered after its unit', ['run_id' => $state->runId, 'exception' => $e]);
        }
        try {
            $this->records->sync($state);
            if ($state->isTerminal()) {
                $this->approvals->expireOpen($state->runId);
            }
            if (ChatRunEnd::StoppedByUser === $state->end) {
                // Stop means stop: a film still being made is not made, and not charged.
                $this->media->cancelOpen($state);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('A chat run was not settled after its unit', ['run_id' => $state->runId, 'exception' => $e]);
        }
    }

    /** The check never keeps an answer from its chat: when it breaks, the answer goes without a note. */
    private function checkBeforeDelivery(ChatRunState $state, RunClaim $claim): void
    {
        try {
            $this->check->apply($state, $claim);
        } catch (\Throwable $e) {
            $state->note ??= '';
            $this->logger->warning('The check of a chat run answer failed', ['run_id' => $state->runId, 'exception' => $e]);
        }
    }

    public static function chat(RunState $state): ChatRunState
    {
        if (!$state instanceof ChatRunState) {
            throw new \LogicException('The chat run handler runs chat runs only.');
        }

        return $state;
    }
}
