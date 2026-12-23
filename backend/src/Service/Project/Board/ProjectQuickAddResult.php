<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Project\ProjectException;

/**
 * What became of a typed line: the items it is now, or why nothing was
 * written.
 */
final readonly class ProjectQuickAddResult
{
    /** A date without a day. */
    public const DAY_MISSING = 'day_missing';
    /** No answer of a model that could be used, and the line needs one. */
    public const NOT_READ = 'not_read';
    /** The project holds the most items it can. */
    public const PROJECT_FULL = ProjectException::PROJECT_FULL;

    /**
     * @param list<ProjectItem> $items
     */
    private function __construct(
        public array $items,
        public bool $asTyped,
        public ?string $refused,
    ) {
    }

    /**
     * @param non-empty-list<ProjectItem> $items
     */
    public static function added(array $items, bool $asTyped = false): self
    {
        return new self($items, $asTyped, null);
    }

    public static function dayMissing(): self
    {
        return new self([], false, self::DAY_MISSING);
    }

    public static function notRead(): self
    {
        return new self([], false, self::NOT_READ);
    }

    public static function projectFull(): self
    {
        return new self([], false, self::PROJECT_FULL);
    }

    public function reason(): string
    {
        return match ($this->refused) {
            self::DAY_MISSING => 'The line names no day',
            self::PROJECT_FULL => 'This project holds the most items it can',
            default => 'The line could not be read',
        };
    }
}
