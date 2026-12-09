<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Repository\RunStepRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/**
 * The kept steps of a chat's runs go with the chat, wherever it is deleted:
 * they quote what its tools read and what the model thought about it.
 * Listening on the entity covers every path without each one knowing about
 * runs.
 *
 * `preRemove`, because Doctrine has cleared the chat's ID by `postRemove`.
 */
#[AsEntityListener(event: Events::preRemove, method: 'forget', entity: Chat::class)]
final readonly class ChatRunStepsRemoval
{
    public function __construct(private RunStepRepository $steps)
    {
    }

    public function forget(Chat $chat): void
    {
        $id = $chat->getId();
        if (null !== $id) {
            $this->steps->deleteForChat((int) $id);
        }
    }
}
