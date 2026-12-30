<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Service\Chat\Loop\ChatLoopGate;
use App\Service\Chat\Run\ChatRun;
use App\Service\Chat\Run\ChatRunRecorder;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Exception\StreamCancelledException;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Message\MessageProcessor;
use App\Service\Realtime\SseWriter;

/**
 * Runs one streamed chat turn and narrates it as server-sent events.
 *
 *  1. A person over a limit gets the report, and nothing is stored, unless
 *     the message is for the other people in the chat.
 *  2. {@see StreamTurnPreparer} loads the chat; who may not write there gets
 *     the error, and nothing else happens. Where several people write, a
 *     message may have to wait: it is stored, and its turn comes later. Or it
 *     is for the others there: it is stored, and gets no answer. Then
 *     the resumable run opens (not for incognito, which keeps nothing), so a
 *     client that reloads can re-attach.
 *  3. The preparer stores the incoming message with its files.
 *  4. {@see StreamModelRouting}: a model that cannot stream takes
 *     {@see NonStreamingTurn}.
 *  5. The message pipeline runs, relayed chunk by chunk
 *     ({@see StreamChunkRelay}, {@see StreamStatusRelay}).
 *  6. A cancellation ends quietly; a failure is reported
 *     ({@see StreamFailureReporter}).
 *  7. {@see StreamReplyPersister} stores the reply and
 *     {@see StreamCompletion} sends `complete`.
 *
 * Every path closes the run. An early return, or a Throwable that is not an
 * Exception, closes it with its recorded outcome — never left "running"
 * for a client waiting on a heartbeat that will not tick again.
 */
final readonly class ChatStreamOrchestrator
{
    private const CANNOT_CONTINUE_BUFFERED = 'This model cannot continue an answer';

    public function __construct(
        private MessageProcessor $messageProcessor,
        private ChatRunService $chatRunService,
        private StreamTurnPreparer $preparer,
        private StreamModelRouting $routing,
        private NonStreamingTurn $nonStreaming,
        private StreamRelayFactory $relays,
        private StreamReplyPersister $replies,
        private StreamCompletion $completion,
        private StreamFailureReporter $failures,
        private CancelledTurns $cancelled,
    ) {
    }

    public function run(StreamTurnRequest $turn, SseWriter $sse): void
    {
        $sse->open();
        // Created inside the stream, so it measures the turn and not the
        // connection setup; `perf` reports it before `complete`.
        $perfTimer = new PerfTimer();

        $state = new StreamTurnState($turn, $perfTimer, $this->routing->intendedChat($turn->options->modelIdAsInt(), $turn->caller->user));
        $run = null;

        try {
            if (null !== $turn->rateLimitError) {
                if (!$this->preparer->storesTalk($sse, $turn, $state)) {
                    $sse->send('message', $turn->rateLimitError);
                }
            } elseif ($this->preparer->admit($sse, $turn, $state)) {
                $run = $this->openRun($sse, $turn);
                $this->stream($sse, $turn, $state, $run);
            }
        } catch (StreamCancelledException) {
            // An explicit Stop: the client stores the partial answer through
            // /save-cancelled, so the turn ends silently.
            $this->cancelled->end($turn, $state);
            $run?->finish(ChatRun::STATUS_CANCELLED);
        } catch (\Exception $e) {
            // Not inlined into finish(): a nullsafe call skips its arguments,
            // and a turn without a run (incognito) must still report.
            $errorMessageId = $this->failures->reportException($sse, $turn, $state, $e);
            $run?->finish(ChatRun::STATUS_ERROR, $errorMessageId);
        } finally {
            $state->letNextIn();
            $run?->finishFromRecordedOutcome();
            $sse->attachRun(null);
        }
    }

    private function stream(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state, ?ChatRunRecorder $run): void
    {
        if (!$this->preparer->prepare($sse, $turn, $state)) {
            return;
        }
        $state->letNextIn();

        $processingOptions = $this->routing->withContinuedModel($this->preparer->processingOptions($turn, $state), $state->continued);
        $modelId = $this->routing->expectedModelId($turn, $processingOptions, $state->intendedChat);
        if (!$this->routing->supportsStreaming($modelId)) {
            if (null !== $state->continued) {
                // The buffered path stores every reply as a message of its
                // own and knows no seam: the rest would stand beside the
                // answer it belongs to. The answer stays cut off instead.
                $sse->send('error', ['error' => self::CANNOT_CONTINUE_BUFFERED, 'trackId' => $turn->trackId]);

                return;
            }

            $this->nonStreaming->run($sse, $turn, $state, $processingOptions, $modelId);

            return;
        }

        $processingOptions[ChatLoopGate::OPTION] = true;
        $relay = $state->relay = $this->relays->chunks($sse, $turn, $state->seam);
        $this->replies->beginContinuation($state);
        try {
            $result = $this->messageProcessor->processStream(
                $state->incoming(),
                $relay->onChunk(...),
                $this->relays->statuses($sse),
                $processingOptions,
            );
        } catch (\Exception $ended) {
            // A Stop or a failure: what the continuation wrote stays in its answer.
            $this->replies->keepUnfinishedContinuation($state, $relay);

            throw $ended;
        }
        $relay->finish();

        if ($this->failures->endedWithItsAccount($sse, $turn, $state)) {
            return;
        }

        // A cancel reported as a result: the client already stored the
        // cancelled turn, and an error row on top showed two cards.
        if ($this->failures->isCancellation($result)) {
            $this->replies->keepUnfinishedContinuation($state, $relay);
            $this->cancelled->end($turn, $state);

            return;
        }

        if (!$result['success']) {
            $this->replies->keepUnfinishedContinuation($state, $relay);
            $this->failures->reportFailedResult($sse, $turn, $state, $result);

            return;
        }

        $reply = $this->replies->persist($sse, $turn, $state, $result, $relay);
        $this->completion->complete($sse, $turn, $state, $result, $reply, $relay, $run);
    }

    /**
     * Every event of the turn is mirrored into a replayable log. Incognito
     * promises that nothing of the turn is kept server-side, so it streams
     * without resume.
     */
    private function openRun(SseWriter $sse, StreamTurnRequest $turn): ?ChatRunRecorder
    {
        if ($turn->incognito) {
            return null;
        }

        $run = $this->chatRunService->begin(
            $turn->caller->runOwnerKey(),
            is_numeric($turn->chatId) ? (int) $turn->chatId : null,
            (string) $turn->trackId,
            $turn->assignedRunId,
            ctype_digit((string) $turn->input->continueMessageId) ? (int) $turn->input->continueMessageId : null,
        );
        $sse->attachRun($run);
        if (null !== $run) {
            $sse->send('run_started', ['runId' => $run->getRunId()]);
        }

        return $run;
    }
}
