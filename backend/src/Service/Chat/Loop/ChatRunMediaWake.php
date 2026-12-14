<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Run\RunNotFound;

/**
 * Wakes a run that waits for its media. A job of the run that ends asks
 * for it at once; the reaper asks again on every tick, so a lost signal
 * costs a minute, never the run. A run is woken only when the call it
 * waits on can go on, so a wake never costs a model call for nothing.
 */
final readonly class ChatRunMediaWake
{
    public function __construct(
        private ChatRunStore $store,
        private ChatRunMediaWait $wait,
        private ChatRunWorld $world,
        private ChatRunUnitHandler $handler,
        private MessengerChatRunUnitBus $bus,
        private ChatRunEvents $events,
    ) {
    }

    /** A job of this account ended for this run. */
    public function jobEnded(string $runId, int $userId): bool
    {
        $state = $this->store->load($runId);
        if (null === $state || $state->userId !== $userId) {
            return false;
        }

        return $this->check($state);
    }

    /** Resumes the run when it waits for media and the call it waits on can go on. */
    public function check(ChatRunState $state): bool
    {
        if (!self::waitsForMedia($state)) {
            return false;
        }
        $scope = $this->world->resolve($state);
        // A run whose person or chat is gone resumes at once: its next unit ends it.
        if ($scope instanceof ChatRunScope && !$this->wait->ready($scope, $state)) {
            return false;
        }
        $saved = $this->store->runs()->underClaim($state, ChatRunUnitHandler::LEASE_MS, function ($fresh): bool {
            $fresh = ChatRunUnitHandler::chat($fresh);
            if (!self::waitsForMedia($fresh)) {
                return false;
            }
            $fresh->resume();
            try {
                $this->events->append($fresh->runId, ChatRunEvents::RESUMED, ['reason' => ChatRunState::WAIT_MEDIA]);
            } catch (RunNotFound) {
                return false;
            }

            return true;
        });
        if (null === $saved) {
            return false;
        }
        $saved = ChatRunUnitHandler::chat($saved);
        $this->handler->settle($saved);
        $this->bus->dispatch($saved->runId, ChatRunStep::UNIT, $saved->expectedSeq(), 0);

        return true;
    }

    private static function waitsForMedia(ChatRunState $state): bool
    {
        return ChatRunStatus::Waiting === $state->status && ChatRunState::WAIT_MEDIA === $state->waitReason;
    }
}
