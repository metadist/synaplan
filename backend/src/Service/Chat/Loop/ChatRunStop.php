<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * The person's Stop of a run that has not ended. The run itself stops at
 * its next step: a unit that is underway sees the stop before its next
 * paid call. What the run started in the background does not wait for
 * that step: its pictures, films and speech are stopped here, so none of
 * them lands in the chat once the run has ended, and a film is not
 * rendered on.
 */
final readonly class ChatRunStop
{
    public function __construct(
        private ChatRunStarter $starter,
        private ChatRunStore $store,
        private ChatRunReapPolicy $policy,
        private ChatRunCodeStop $scripts,
        private ChatRunMediaWait $media,
    ) {
    }

    public function stop(string $runId): void
    {
        $this->starter->stop($runId);
        $state = $this->store->load($runId);
        if (null === $state) {
            return;
        }
        // A run nobody works on has no unit to see the stop: end it here.
        $this->policy->stopIdle($state);
        // A unit that waits for a script would hold the run until the script ends: end the script.
        $this->scripts->stop($state);
        // Only the jobs are stopped here; the run's unit writes their entries as stopped when it ends.
        $this->media->cancelOpen($state);
    }

    /** Stop was asked for a run that has not ended yet; false for one that ended. */
    public function requested(string $runId, bool $ended): bool
    {
        return !$ended && $this->store->runs()->cancelRequested($runId);
    }
}
