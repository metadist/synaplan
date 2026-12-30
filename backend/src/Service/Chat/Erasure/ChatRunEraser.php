<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunStore;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/** TEMPORARY until ChatRunTraces is on main. */
#[AsTaggedItem(priority: 80)]
final readonly class ChatRunEraser implements ChatDataEraserInterface
{
    public function __construct(
        private RunRepository $runs,
        private RunStepRepository $steps,
        private ChatRunApprovals $approvals,
        private ChatRunStore $store,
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
        $erasure->afterCommit(function () use ($runIds): void {
            foreach ($runIds as $runId) {
                $this->store->runs()->forget($runId);
            }
        });
        $erasure->afterCommit(fn () => $this->approvals->closeOpen(...$runIds));
    }

    public static function covers(): array
    {
        return ['BRUNS', 'BRUNSTEPS'];
    }
}
