<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Research\Run\ResearchModelChoice;
use App\Service\Research\Run\ResearchModelLookup;

/**
 * The model under "Choosing a topic" (SORT) checks a chat run's answer
 * against the pages it cites: the person's own choice, else the instance's.
 * It is small and cheap, and judged statements against their sources as
 * well as the chat model did. Nothing is picked when the person may not use
 * it or it is not usable now; the run then gets the free check only.
 */
final readonly class TopicChatRunCheckModel implements ChatRunCheckModel
{
    public const SLOT = 'SORT';

    /** A retired model points at its successor; a chain longer than this is broken. */
    private const MAX_SUCCESSORS = 5;

    public function __construct(
        private ResearchModelLookup $lookup,
    ) {
    }

    public function pick(ChatRunState $state): ?ResearchModelChoice
    {
        $choice = $this->lookup->slot($state->userId, self::SLOT);
        for ($i = 0; null !== $choice && $i <= self::MAX_SUCCESSORS; ++$i) {
            if (!$choice->retired) {
                return $choice->allowed && $choice->healthy ? $choice : null;
            }
            $choice = null !== $choice->successorId ? $this->lookup->byId($state->userId, $choice->successorId) : null;
        }

        return null;
    }
}
