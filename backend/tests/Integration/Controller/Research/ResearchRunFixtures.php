<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Research;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Research\Run\ResearchBudget;
use App\Service\Research\Run\ResearchBudgetConfig;
use App\Service\Research\Run\ResearchConfig;
use App\Service\Research\Run\ResearchDepth;
use App\Service\Research\Run\ResearchRunRef;
use App\Service\Research\Run\ResearchRunState;
use App\Service\Research\Run\ResearchStateStore;

/**
 * Research settings and runs for the controller tests. The settings are
 * database rows and roll back with the test; runs live in Redis, so every
 * account that got a run has its runs dropped again in tearDown.
 */
trait ResearchRunFixtures
{
    /** @var list<int> */
    private array $researchUsers = [];

    private function setResearch(bool $enabled, int $maxActiveRuns = 5): void
    {
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, ResearchConfig::GROUP, ResearchConfig::ENABLED, $enabled ? '1' : '0');
        $config->setValue(0, ResearchConfig::GROUP, ResearchConfig::MAX_ACTIVE_RUNS, (string) $maxActiveRuns);
    }

    /**
     * A run that was started and is still briefing: nobody works on it, so it
     * stays active until it is stopped.
     */
    private function activeRun(User $user, string $question): ResearchRunState
    {
        $this->researchUsers[] = (int) $user->getId();
        $depth = ResearchDepth::Quick;
        $state = ResearchRunState::open(
            ResearchRunRef::start((int) $user->getId(), $depth, $question),
            ResearchBudget::for($depth, ResearchBudgetConfig::defaults($depth)),
        );
        $this->researchStore()->save($state);

        return $state;
    }

    private function researchStore(): ResearchStateStore
    {
        return static::getContainer()->get(ResearchStateStore::class);
    }

    private function forgetResearchRuns(): void
    {
        foreach (array_unique($this->researchUsers) as $userId) {
            $this->researchStore()->deleteUser($userId);
        }
        $this->researchUsers = [];
    }
}
