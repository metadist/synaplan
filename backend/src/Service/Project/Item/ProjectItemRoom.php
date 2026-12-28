<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

/**
 * How many more items a project takes while several are written in a row.
 * Without a limit there is always room.
 */
final class ProjectItemRoom
{
    /**
     * @param int|null $left the places left, null without a limit
     */
    public function __construct(private ?int $left)
    {
    }

    /** @phpstan-impure */
    public function takes(int $more = 1): bool
    {
        return null === $this->left || $more <= $this->left;
    }

    /** An item was written. */
    public function fill(): void
    {
        if (null !== $this->left) {
            --$this->left;
        }
    }

    /** An item made way. */
    public function free(): void
    {
        if (null !== $this->left) {
            ++$this->left;
        }
    }
}
