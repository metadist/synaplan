<?php

declare(strict_types=1);

namespace App\Model;

/**
 * A place in the list of a project's items, which is handed out in parts:
 * what is still ahead comes first, then the rest, each half the newest
 * first. A reader sends the place back as it got it. The item itself may be
 * gone by then: only its position counts, and what is shown is filtered anew.
 */
final readonly class ProjectItemPlace implements \Stringable
{
    public const AHEAD = 0;
    public const BEHIND = 1;

    public function __construct(
        /** One of {@see AHEAD} and {@see BEHIND} */
        public int $half,
        public int $id,
    ) {
    }

    /** Null for anything that is not a place. */
    public static function fromString(string $place): ?self
    {
        if (1 !== preg_match('/^([01])-([1-9]\d{0,17})$/D', $place, $parts)) {
            return null;
        }

        return new self((int) $parts[1], (int) $parts[2]);
    }

    public function __toString(): string
    {
        return $this->half.'-'.$this->id;
    }
}
