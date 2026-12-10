<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Chat;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A deleted chat of a project must not live on in the project's brief,
 * whichever path deleted it: once the deletion is written, the brief is
 * queued to be written again from the chats that are left.
 */
#[AsDoctrineListener(event: Events::postRemove)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ProjectBriefChatRemovalListener implements ResetInterface
{
    /** @var array<int, int> project id => owner id */
    private array $left = [];

    public function __construct(private readonly ProjectBriefDispatcher $brief)
    {
    }

    public function postRemove(PostRemoveEventArgs $event): void
    {
        $chat = $event->getObject();
        if ($chat instanceof Chat && null !== $chat->getProjectId()) {
            $this->left[$chat->getProjectId()] = $chat->getUserId();
        }
    }

    public function postFlush(): void
    {
        $left = $this->left;
        $this->left = [];
        foreach ($left as $projectId => $userId) {
            $this->brief->afterChatLeft($projectId, $userId);
        }
    }

    public function reset(): void
    {
        $this->left = [];
    }
}
