<?php

declare(strict_types=1);

namespace App\Service\Iam\Erasure;

use App\Service\Project\Sharing\ProjectDepartures;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The person leaves the projects of others. Runs before the shares and the
 * chats go: a chat they shared with a project passes to its owner, and only
 * what they wrote in it is blanked.
 */
#[AsTaggedItem(priority: 165)]
final readonly class ProjectMembershipEraser implements UserDataEraserInterface
{
    public function __construct(
        private ProjectDepartures $departures,
    ) {
    }

    public function erase(UserErasure $erasure): void
    {
        $erasure->afterCommit($this->departures->erase($erasure->userId));
    }

    /** Every row it touches is another eraser's too. */
    public static function covers(): array
    {
        return [];
    }
}
