<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Chat;
use App\Repository\ShareRepository;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * "Can write" on a chat was given for the project it is in. When the chat
 * leaves that project or goes to another one, those people may still read it
 * and take a copy, but no longer write, whichever path moved it. Coming back
 * does not give the level back.
 */
#[AsEntityListener(event: Events::preUpdate, method: 'moved', entity: Chat::class)]
final readonly class ChatLeavesProjectListener
{
    public function __construct(private ShareRepository $shares)
    {
    }

    public function moved(Chat $chat, PreUpdateEventArgs $event): void
    {
        if ($event->hasChangedField('projectId')) {
            $this->shares->lower(ConversationKind::KEY, (string) $chat->getId(), Permission::Edit, Permission::Use);
        }
    }
}
