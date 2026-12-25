<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\User;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;

/**
 * Ends the runs that lost the process that owned them (restart, crash, kill),
 * so none shows "running" forever. Each owner reads why in their account
 * language.
 */
final readonly class SavedTaskAbandonedRuns
{
    private const SENTENCE = 'interrupted';

    public function __construct(
        private SavedTaskRunRepository $runs,
        private UserRepository $users,
        private SavedTaskWording $wording,
    ) {
    }

    /**
     * @param \DateTimeImmutable $cutoff a run queued or running since before this moment is abandoned
     *
     * @return int how many runs were ended
     */
    public function end(\DateTimeImmutable $cutoff): int
    {
        $ownersByLanguage = [];
        foreach ($this->runs->ownersOfAbandoned($cutoff) as $ownerId) {
            $owner = $this->users->find($ownerId);
            $ownersByLanguage[$owner instanceof User ? $owner->getLocale() : 'en'][] = $ownerId;
        }

        $ended = 0;
        foreach ($ownersByLanguage as $locale => $ownerIds) {
            $ended += $this->runs->failAbandoned($cutoff, $this->wording->say(self::SENTENCE, (string) $locale), $ownerIds);
        }

        // What is left has no task any more, so nobody whose language could be asked.
        return $ended + $this->runs->failAbandoned($cutoff, $this->wording->say(self::SENTENCE, null));
    }
}
