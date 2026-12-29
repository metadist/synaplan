<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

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
        $ownerIds = $this->runs->ownersOfAbandoned($cutoff);
        // One query for every owner, however many runs a restart left behind.
        $locales = [];
        foreach ([] === $ownerIds ? [] : $this->users->findBy(['id' => $ownerIds]) as $owner) {
            $locales[(int) $owner->getId()] = $owner->getLocale();
        }

        $ownersByLanguage = [];
        foreach ($ownerIds as $ownerId) {
            // An owner whose account is gone reads English.
            $ownersByLanguage[$locales[$ownerId] ?? 'en'][] = $ownerId;
        }

        $ended = 0;
        foreach ($ownersByLanguage as $locale => $ownerIds) {
            $ended += $this->runs->failAbandoned($cutoff, $this->wording->say(self::SENTENCE, (string) $locale), $ownerIds);
        }

        // What is left has no task any more, so nobody whose language could be asked.
        return $ended + $this->runs->failAbandoned($cutoff, $this->wording->say(self::SENTENCE, null));
    }
}
