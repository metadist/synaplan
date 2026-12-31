<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\Loop\ChatRunTraces;
use App\Service\Chat\Loop\LeftoverChatRuns;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The runs that worked in the chat, whoever asked for them: a run holds the
 * question it was asked and the notes it took, its steps quote what its tools
 * read, and its checkpoint in Redis holds all of it and would stay until it
 * expires. A run that still works stops at its next paid call. What a run cost
 * stays in the usage log. {@see LeftoverChatRuns} takes the runs this does not
 * reach: one that was opened while its chat was deleted, and those of chats
 * that earlier releases deleted without them.
 */
#[AsTaggedItem(priority: 80)]
final readonly class ChatRunEraser implements ChatDataEraserInterface
{
    public function __construct(
        private RunRepository $runs,
        private RunStepRepository $steps,
        private ChatRunTraces $traces,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $runIds = $erasure->runIds;
        if ([] === $runIds) {
            return;
        }
        // The runs first: a step is only kept while its run has a row.
        $this->runs->deleteByUuids($runIds);
        $this->steps->deleteForRuns($runIds);
        $erasure->afterCommit(fn () => $this->traces->erase($runIds));
    }

    public static function covers(): array
    {
        return ['BRUNS', 'BRUNSTEPS'];
    }
}
