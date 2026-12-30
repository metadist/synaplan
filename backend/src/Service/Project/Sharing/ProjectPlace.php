<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\ProjectItem;
use App\Model\ProjectFileViewer;

/**
 * Where something that is written into a project belongs: in sight of
 * everybody, or of the person alone. What is private never changes what
 * everybody sees, and what everybody sees is never written with a look at
 * what is private to one of them.
 */
final readonly class ProjectPlace
{
    /**
     * @param string $visibility of what is written
     * @param int    $readerId   whose items may be read for it
     */
    private function __construct(
        public string $visibility,
        public int $readerId,
        private bool $isAlone,
    ) {
    }

    /** A project nobody was invited to: there is nobody to hide anything from. */
    public static function alone(int $userId): self
    {
        return new self(ProjectItem::VISIBILITY_PROJECT, $userId, true);
    }

    public static function forEverybody(): self
    {
        return new self(ProjectItem::VISIBILITY_PROJECT, ProjectFileViewer::EVERYBODY, false);
    }

    public static function forOne(int $userId): self
    {
        return new self(ProjectItem::VISIBILITY_PRIVATE, $userId, false);
    }

    public function isPrivate(): bool
    {
        return ProjectItem::VISIBILITY_PRIVATE === $this->visibility;
    }

    /** Whether an item that is there already may be changed from here. */
    public function mayChange(ProjectItem $item): bool
    {
        return $this->isAlone || $item->getVisibility() === $this->visibility;
    }
}
