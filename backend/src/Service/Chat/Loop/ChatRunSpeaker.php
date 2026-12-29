<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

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

    private const OPEN = '<think>';
    private const CLOSE = '</think>';

    private string $buffer = '';

    /** Text not yet sorted into answer or thinking: it may end in part of a tag. */
    private string $raw = '';

    private bool $thinking = false;

    /** After a thinking block the white space that follows it is not the answer either. */
    private bool $afterThinking = false;

    private bool $spoke = false;

    public function __construct(
        private readonly ChatRunEvents $events,
        private readonly ChatRunState $state,
        private readonly RunClaim $claim,
    ) {
    }

    public function __invoke(string $delta): void
    {
        $this->say($this->visible($delta));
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
        // A tag that never became whole was text; a block that never closed was thinking.
        $rest = $this->thinking ? '' : $this->raw;
        $this->raw = '';
        $this->say($this->afterThinking ? ltrim($rest) : $rest);
        $this->flush(last: true);
    }

    /** The part of the text gathered so far that is answer and can no longer turn into a tag. */
    private function visible(string $delta): string
    {
        $this->raw .= $delta;
        $out = '';
        while ('' !== $this->raw) {
            $tag = $this->thinking ? self::CLOSE : self::OPEN;
            $at = stripos($this->raw, $tag);
            if (false !== $at) {
                if (!$this->thinking) {
                    $out .= $this->answer(substr($this->raw, 0, $at));
                }
                $this->raw = substr($this->raw, $at + \strlen($tag));
                $this->thinking = !$this->thinking;
                $this->afterThinking = !$this->thinking;
                continue;
            }
            $keep = self::partialTag($this->raw, $tag);
            $ready = substr($this->raw, 0, \strlen($this->raw) - $keep);
            $this->raw = substr($this->raw, \strlen($ready));
            if (!$this->thinking) {
                $out .= $this->answer($ready);
            }
            break;
        }

        return $out;
    }

    private function answer(string $text): string
    {
        if ($this->afterThinking) {
            $text = ltrim($text);
            $this->afterThinking = '' === $text;
        }

        return $text;
    }

    /** How many bytes at the end of the text could be the start of the tag. */
    private static function partialTag(string $text, string $tag): int
    {
        for ($n = min(\strlen($tag) - 1, \strlen($text)); $n > 0; --$n) {
            if (0 === strncasecmp(substr($text, -$n), $tag, $n)) {
                return $n;
            }
        }

        return 0;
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
        if ('' === $this->buffer) {
            return;
        }
        $room = self::MAX_SAID - mb_strlen($this->state->said);
        $piece = $room > 0 ? mb_substr($this->buffer, 0, $room) : '';
        $this->buffer = '';
        if ('' === $piece || $this->claim->isLost()) {
            return;
        }
        try {
            $this->events->append($this->state->runId, ChatRunEvents::TEXT, ['text' => $piece]);
        } catch (RunStoreUnavailable) {
            if (!$last) {
                $this->buffer = $piece;

                return;
            }
        } catch (RunNotFound $gone) {
            throw $last ? $gone : new StreamCancelledException('The run was deleted during its model call.', 0, $gone);
        }
        $this->state->said .= $piece;
    }
}
