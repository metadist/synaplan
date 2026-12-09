<?php

declare(strict_types=1);

namespace App\Service\File\Office;

/**
 * What one slide of a deck says: its title, every line of text on it, the
 * speaker notes, and how many pictures it shows.
 */
final readonly class DeckSlide
{
    /**
     * @param list<string> $lines text on the slide below the title, in reading order
     */
    public function __construct(
        public int $number,
        public string $title,
        public array $lines,
        public string $notes,
        public int $pictures,
    ) {
    }

    public function hasText(): bool
    {
        return '' !== $this->title || [] !== $this->lines || '' !== $this->notes;
    }
}
