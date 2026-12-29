<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/**
 * The rows of a chat's runs go with the chat, wherever it is deleted: a run
 * holds the question it was asked and the notes it took, its steps quote what
 * its tools read and what the model thought about it. What a run cost stays
 * in the usage log. A run that still works finds its chat gone at its next
 * step and ends. Listening on the entity covers every path without each one
 * knowing about runs.
 *
 * `preRemove`, because Doctrine has cleared the chat's ID by `postRemove`.
 */
#[AsEntityListener(event: Events::preRemove, method: 'forget', entity: Chat::class)]
final readonly class ChatRunRemoval
{
    public function __construct(
        private RunRepository $runs,
        private RunStepRepository $steps,
    ) {
    }

    public function forget(Chat $chat): void
    {
        $id = $chat->getId();
        if (null === $id) {
            return;
        }
        // The steps first: they are found through the runs.
        $this->steps->deleteForChat((int) $id);
        $this->runs->deleteChatRunsOf((int) $id);
    }
}
