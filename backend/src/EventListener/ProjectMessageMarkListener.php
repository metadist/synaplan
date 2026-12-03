<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Message;
use App\Service\Project\ProjectMemoryWall;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * Every message stored while its chat is in a project carries the project
 * mark, whichever path wrote it. The mark stays when the chat leaves.
 */
#[AsDoctrineListener(event: Events::prePersist)]
final readonly class ProjectMessageMarkListener
{
    public function __construct(private ProjectMemoryWall $wall)
    {
    }

    public function prePersist(PrePersistEventArgs $event): void
    {
        $message = $event->getObject();
        if ($message instanceof Message) {
            $this->wall->mark($message);
        }
    }
}
