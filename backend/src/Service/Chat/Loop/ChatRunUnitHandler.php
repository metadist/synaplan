<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Http\ConnectionHeartbeat;
use App\Service\Run\RunClaim;
use App\Service\Run\RunClaimLost;
use App\Service\Run\RunState;
use App\Service\Run\RunUnitHandler;
use App\Service\Run\RunUnitResult;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Chat run units on the run kernel: one unit is the tool calls of the last
 * model answer and one model call. A run that ended is checked before its
 * checkpoint ({@see ChatRunCheck}). After the checkpoint a finished run is
 * posted into its chat, and then the `BRUNS` row follows.
 */
final readonly class ChatRunUnitHandler implements RunUnitHandler
{
    /**
     * Four minutes: how long a run stands still when its worker died. A live
     * unit renews it between its calls, and while an HTTP request of one is open.
     */
    public const LEASE_MS = 240_000;

    /** Several tries within one lease, so a short outage of the store loses no unit. */
    private const RENEW_SECONDS = 30;

    /**
     * The longest one request may take. A provider class ends a call that
     * falls silent, but not one that never finishes. In this time a model
     * writes 128,000 tokens, thinking included, at 71 tokens a second.
     */
    private const MAX_CALL_SECONDS = 1_800;

    /**
     * The person waits for the answer, so the gap between two steps is only
     * as long as a worker needs to ask its other queues.
     */
    public const GAP_MS = 100;

    /** Before a failed model call is tried once more: a short fault of the provider has passed by then. */
    public const RETRY_GAP_MS = 3_000;

    /**
     * A lost lock (the person's next message writes the same chat) ends a
     * try, not the answer: the manager is opened again and the run settled
     * again. Posting and the row are safe to repeat.
     */
    public const SETTLE_TRIES = 3;

    public function __construct(
        private ChatRunStep $step,
        private ChatRunCheck $check,
        private ChatRunRecords $records,
        private ChatRunDelivery $delivery,
        private ChatRunApprovals $approvals,
        private LoggerInterface $logger,
        private ChatRunMediaWait $media,
        private ManagerRegistry $doctrine,
        private ConnectionHeartbeat $connections,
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

    public function gapMs(RunState $state): int
    {
        return 0 < self::chat($state)->modelFailures ? self::RETRY_GAP_MS : self::GAP_MS;
    }

    public function run(RunState $state, string $unit, RunClaim $claim): RunUnitResult
    {
        $chat = self::chat($state);
        try {
            return $this->connections->during($claim->renew(...), self::RENEW_SECONDS, self::MAX_CALL_SECONDS, function () use ($chat, $claim): RunUnitResult {
                $approved = $chat->approvedCall();
                $next = $this->step->run($chat, $claim);
                if (null === $next) {
                    $this->noteNotRun($chat, $approved, $claim);
                    $this->checkBeforeDelivery($chat);
                }

                return new RunUnitResult($next);
            });
        } catch (RunClaimLost $lost) {
            $this->logger->warning('Another worker took over a step of a chat run; the work of this one is dropped', ['run_id' => $claim->runId, 'seq' => $claim->seq]);

            throw $lost;
        }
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
     * the answer is posted first. A run that ended leaves no approval open.
     * Never throws: the checkpoint is already written.
     *
     * @return bool true when nothing is left to do: the answer is in its chat
     *              (or the run has none to post) and the row is up to date
     */
    public function settle(ChatRunState $state): bool
    {
        for ($try = 1;; ++$try) {
            try {
                return $this->settleOnce($state);
            } catch (RetryableException|EntityManagerClosed $e) {
                if ($try >= self::SETTLE_TRIES) {
                    $this->logger->warning('A chat run was not settled after its unit', ['run_id' => $state->runId, 'exception' => $e]);

                    return false;
                }
                $this->doctrine->resetManager();
            }
        }
    }

    /** One try; a lost lock or a closed manager goes to {@see settle()} to try again. */
    private function settleOnce(ChatRunState $state): bool
    {
        try {
            $delivered = $this->delivery->deliver($state) || $this->delivery->isDone($state);
        } catch (RetryableException|EntityManagerClosed $e) {
            throw $e;
        } catch (\Throwable $e) {
            $delivered = false;
            $this->logger->warning('A chat run was not delivered after its unit', ['run_id' => $state->runId, 'exception' => $e]);
        }
        try {
            $this->records->sync($state);
            if ($state->isTerminal()) {
                $this->approvals->closeOpen($state->runId);
            }
            if (ChatRunEnd::StoppedByUser === $state->end) {
                // Stop means stop: a film still being made is not made, and not charged.
                $this->media->cancelOpen($state);
            }
        } catch (RetryableException|EntityManagerClosed $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->warning('A chat run was not settled after its unit', ['run_id' => $state->runId, 'exception' => $e]);

            return false;
        }

        return $delivered;
    }

    /**
     * The run ended before the action its person had approved, for example
     * because long runs were switched off meanwhile. The sentence for why it
     * ended does not tell what became of that action. A person who stopped
     * the run is told nothing more. After a lost unit nobody knows whether
     * the action ran, so nothing is said about it.
     */
    private function noteNotRun(ChatRunState $state, ?int $approvalId, RunClaim $claim): void
    {
        if (null !== $approvalId && $state->isTerminal() && null === $state->answer
            && ChatRunEnd::StoppedByUser !== $state->end && $this->approvals->isUnused($approvalId) && !$claim->wasLostBefore()) {
            $state->note = ChatRunNotRun::sentence($state->locale);
        }
    }

    /** The check never keeps an answer from its chat: when it breaks, the answer goes as the model wrote it. */
    private function checkBeforeDelivery(ChatRunState $state): void
    {
        try {
            $this->check->apply($state);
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
