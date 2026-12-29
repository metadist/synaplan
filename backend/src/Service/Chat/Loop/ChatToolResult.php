<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Tool\Execution\ToolLimits;

/**
 * What one tool call of a run gave back: the text for the model, or the
 * approval or the media it now waits for. A failed call still has a text for the model;
 * circle detection counts failures in a row. A declined call did not run
 * because the person did not approve it: no failure, and nothing was done.
 * An unknown one counts as failed too, but nobody may say that it did not work.
 *
 * The text reaches the transcript cut at {@see $room}: the standard
 * {@see ToolLimits::RESULT_CHARS}, or the larger room a web result was
 * sized for ({@see within()}).
 *
 * The step list shows the same text, unless the result has words of its own
 * for the person ({@see shownAs()}).
 */
final readonly class ChatToolResult
{
    /** What the model is told about a call whose worker was lost in it. */
    public const UNKNOWN = 'No result: the run broke off, and nobody knows whether this call was carried out. '
        .'If it sends, creates or changes something, do not simply make it again: find out whether it happened, or ask the person.';

    private function __construct(
        public string $text,
        public ?int $approvalId,
        public bool $failed = false,
        public ?string $title = null,
        public ?string $source = null,
        public bool $media = false,
        public int $room = ToolLimits::RESULT_CHARS,
        public bool $declined = false,
        public ?string $shown = null,
        public bool $unknown = false,
    ) {
    }

    /** The same result, sized for this room: the transcript keeps it up to there, never less than the standard. */
    public function within(int $chars): self
    {
        return new self($this->text, $this->approvalId, $this->failed, $this->title, $this->source, $this->media, max(ToolLimits::RESULT_CHARS, $chars), $this->declined, $this->shown, $this->unknown);
    }

    /** The same result, with the tool's own title and where it comes from, for the step list. */
    public function named(string $title, string $source): self
    {
        return new self($this->text, $this->approvalId, $this->failed, '' === trim($title) ? null : mb_substr(trim($title), 0, 120), $source, $this->media, $this->room, $this->declined, $this->shown, $this->unknown);
    }

    /** The same result, with a line for the model after its text. The person does not see it. */
    public function noting(string $note): self
    {
        return new self($this->text."\n".$note, $this->approvalId, $this->failed, $this->title, $this->source, $this->media, $this->room, $this->declined, $this->shown ?? $this->text, $this->unknown);
    }

    /**
     * The same result, with what its person reads when they open the step:
     * the text tells the model what to do next, in English. Empty lines are left out.
     */
    public function shownAs(string ...$lines): self
    {
        return new self($this->text, $this->approvalId, $this->failed, $this->title, $this->source, $this->media, $this->room, $this->declined, implode("\n", array_filter($lines, static fn (string $line): bool => '' !== $line)), $this->unknown);
    }

    public static function text(string $text): self
    {
        return new self($text, null);
    }

    public static function failed(string $text): self
    {
        return new self($text, null, true);
    }

    /** The worker was lost in the call: it may have been carried out, in part or not at all. */
    public static function unknown(string $locale): self
    {
        return (new self(self::UNKNOWN, null, true, unknown: true))->shownAs(ChatRunStepText::OutcomeUnknown->in($locale));
    }

    /** The person did not approve the call, or its approval ran out: it did not run. */
    public static function declined(string $text): self
    {
        return new self($text, null, declined: true);
    }

    public static function waitsFor(int $approvalId): self
    {
        if ($approvalId < 1) {
            throw new \InvalidArgumentException('An approval has an id.');
        }

        return new self('', $approvalId);
    }

    /** The call cannot go on until media the run started has ended; it runs again then. */
    public static function waitsForMedia(): self
    {
        return new self('', null, media: true);
    }

    public function waitsOnMedia(): bool
    {
        return $this->media;
    }

    public function waits(): bool
    {
        return null !== $this->approvalId;
    }
}
