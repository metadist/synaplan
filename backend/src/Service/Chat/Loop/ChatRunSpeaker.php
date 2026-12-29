<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Stream\ThinkingFilter;
use App\Service\Exception\StreamCancelledException;
use App\Service\Run\RunClaim;
use App\Service\Run\RunNotFound;
use App\Service\Run\RunStoreUnavailable;

/**
 * Passes the text of one model call to the run's event log while it is
 * written, so a stream following the run shows it word by word.
 *
 * Deltas are gathered into small pieces to keep the log short. What was
 * passed on is added to `$state->said`: the answer stored at the end starts
 * with exactly what the person already saw, so a reload shows the same text.
 *
 * A model that thinks in its text (`<think>…</think>`, as gpt-oss or Qwen
 * through some gateways do) keeps that out of both: the thinking is not the
 * answer, and a tag cut between two deltas is held until it is whole.
 *
 * Once another worker holds the unit, that one speaks and this one is silent.
 */
final class ChatRunSpeaker
{
    /** Characters gathered before a piece goes to the log; a line break sends it at once. */
    public const PIECE = 32;

    /** The most a run says; beyond it nothing more is streamed or kept. */
    public const MAX_SAID = 100_000;

    private string $buffer = '';

    /** A piece the store gave no answer for; it may be in the log all the same. */
    private string $unanswered = '';

    private readonly ThinkingFilter $thinking;

    private bool $spoke = false;

    /** @param int $seq the run's last event before this call */
    public function __construct(
        private readonly ChatRunEvents $events,
        private readonly ChatRunState $state,
        private readonly RunClaim $claim,
        private int $seq,
    ) {
        $this->thinking = new ThinkingFilter();
    }

    public function __invoke(string $delta): void
    {
        $this->say($this->thinking->feed($delta));
    }

    private function say(string $delta): void
    {
        if ('' === $delta) {
            return;
        }
        $line = str_contains($delta, "\n");
        if (!$this->spoke) {
            $this->spoke = true;
            $said = $this->state->said;
            // A new step continues below what the run already said.
            if ('' !== $said && !str_ends_with($said, "\n\n")) {
                $delta = (str_ends_with($said, "\n") ? "\n" : "\n\n").$delta;
            }
        }
        $this->buffer .= $delta;
        if ($line || mb_strlen($this->buffer) >= self::PIECE) {
            $this->flush();
        }
    }

    /** Sends what is left; call it once the model call returned or failed. */
    public function close(): void
    {
        $this->say($this->thinking->rest());
        $this->flush(last: true);
    }

    /** Caps a text the run says without a model call, such as the first answer made in the request. */
    public static function cap(string $text): string
    {
        return mb_substr($text, 0, self::MAX_SAID);
    }

    /**
     * A short outage of the store must not end a call that is being paid for:
     * the piece goes out with the next one. The last one is only kept for the
     * stored answer then. A run that was deleted meanwhile, with its chat,
     * has no listener any more: that ends the call like a stop, so what it
     * cost until then is billed and the provider is not blamed.
     *
     * @throws StreamCancelledException during the call, when the run is gone
     * @throws RunNotFound              after the call, when the run is gone
     */
    private function flush(bool $last = false): void
    {
        if ('' === $this->unanswered.$this->buffer) {
            return;
        }
        if ($this->claim->isLost()) {
            $this->unanswered = $this->buffer = '';

            return;
        }
        try {
            if ('' !== $this->unanswered && $this->arrived()) {
                $this->spoken();
            }
            $this->unanswered .= $this->withinRoom();
            $this->buffer = '';
            if ('' !== $this->unanswered) {
                $this->seq = $this->events->append($this->state->runId, ChatRunEvents::TEXT, ['text' => $this->unanswered]);
                $this->spoken();
            }
        } catch (RunStoreUnavailable) {
            if ($last) {
                $this->unanswered .= $this->withinRoom();
                $this->buffer = '';
                $this->spoken();
            }
        } catch (RunNotFound $gone) {
            throw $last ? $gone : new StreamCancelledException('The run was deleted during its model call.', 0, $gone);
        }
    }

    /**
     * Whether the store took the piece it did not answer for: it may have
     * done the write and lost only the answer. The piece is then in the log
     * after the last known event.
     *
     * @throws RunStoreUnavailable
     */
    private function arrived(): bool
    {
        foreach ($this->events->replay($this->state->runId, $this->seq) as $event) {
            if (ChatRunEvents::TEXT === $event['event'] && $this->unanswered === ($event['data']['text'] ?? null)) {
                $this->seq = $event['seq'];

                return true;
            }
        }

        return false;
    }

    /** The piece reached the log, or the stored answer keeps it alone. */
    private function spoken(): void
    {
        $this->state->said .= $this->unanswered;
        $this->unanswered = '';
    }

    /** The gathered text, up to what the run may still say. */
    private function withinRoom(): string
    {
        $room = self::MAX_SAID - mb_strlen($this->state->said.$this->unanswered);

        return $room > 0 ? mb_substr($this->buffer, 0, $room) : '';
    }
}
