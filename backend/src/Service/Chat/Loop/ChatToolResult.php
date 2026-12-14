<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * What one tool call of a run gave back: the text for the model, or the
 * approval or the media it now waits for. A failed call still has a text for the model;
 * circle detection counts failures in a row.
 */
final readonly class ChatToolResult
{
    private function __construct(
        public string $text,
        public ?int $approvalId,
        public bool $failed = false,
        public ?string $title = null,
        public ?string $source = null,
        public bool $media = false,
    ) {
    }

    /** The same result, with the tool's own title and where it comes from, for the step list. */
    public function named(string $title, string $source): self
    {
        return new self($this->text, $this->approvalId, $this->failed, '' === trim($title) ? null : mb_substr(trim($title), 0, 120), $source, $this->media);
    }

    /** The same result, with a line for the model after its text. */
    public function noting(string $note): self
    {
        return new self($this->text."\n".$note, $this->approvalId, $this->failed, $this->title, $this->source, $this->media);
    }

    public static function text(string $text): self
    {
        return new self($text, null);
    }

    public static function failed(string $text): self
    {
        return new self($text, null, true);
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
