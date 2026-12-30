<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;

/**
 * A chat's runs go with the chat, wherever it is deleted and whoever asked
 * for them: a run holds the question it was asked and the notes it took, its
 * steps quote what its tools read, and its checkpoint in Redis holds all of
 * it. A run that waits for its person's answer would keep that checkpoint
 * alive without end. A run that still works stops at its next paid call.
 * What a run cost stays in the usage log. Listening on the entity covers
 * every path without each one knowing about runs. {@see LeftoverChatRuns}
 * takes the runs whose chat went before this existed.
 *
 * `preRemove`, because Doctrine has cleared the chat's ID by `postRemove`.
 */
#[AsEntityListener(event: Events::preRemove, method: 'forget', entity: Chat::class)]
final readonly class ChatRunRemoval
{
    public function __construct(
        private RunRepository $runs,
        private RunStepRepository $steps,
        private ChatRunTraces $traces,
    ) {
    }

    public function forget(Chat $chat): void
    {
        $runIds = null === $chat->getId() ? [] : $this->runs->uuidsOfChat($chat->getId());
        if ([] === $runIds) {
            return;
        }
        // The runs first: a step is only kept while its run has a row.
        $this->runs->deleteByUuids($runIds);
        $this->steps->deleteForRuns($runIds);
        $this->traces->erase($runIds);
    }
}
