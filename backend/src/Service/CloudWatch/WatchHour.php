<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\ExternalIdentity;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The files one sweep may still hand on within the hour. New files, files held
 * back before and files whose message was lost share the room of their watch,
 * and all watches of a cloud share the room of that cloud.
 */
final class WatchHour
{
    /** @var array<int, int> watch id => room */
    private array $ofWatch = [];

    /** @var array<string, int> cloud => room */
    private array $ofCloud = [];

    public function __construct(
        private readonly CloudWatchItemRepository $items,
        private readonly CloudWatchRepository $watches,
        private readonly EntityManagerInterface $entityManager,
        private readonly WatchLimits $limits,
        private readonly int $since,
    ) {
    }

    public function room(CloudWatch $watch): int
    {
        $watchId = (int) $watch->getId();
        $this->ofWatch[$watchId] ??= $this->limits->perHour($watch->isSearchable()) - $this->items->countHandedOnSince([$watchId], $this->since);
        $cloud = $this->cloudOf($watch);
        if ('' === $cloud) {
            return max(0, $this->ofWatch[$watchId]);
        }
        $this->ofCloud[$cloud] ??= WatchLimits::INSTANCE_PER_HOUR - $this->items->countHandedOnSince($this->watches->openIds($cloud), $this->since);

        return max(0, min($this->ofWatch[$watchId], $this->ofCloud[$cloud]));
    }

    /** One file of this watch is handed on. */
    public function use(CloudWatch $watch): void
    {
        $this->room($watch);
        --$this->ofWatch[(int) $watch->getId()];
        $cloud = $this->cloudOf($watch);
        if ('' !== $cloud) {
            --$this->ofCloud[$cloud];
        }
    }

    private function cloudOf(CloudWatch $watch): string
    {
        $identityId = $watch->getIdentityId();

        return null === $identityId ? '' : (string) $this->entityManager->find(ExternalIdentity::class, $identityId)?->getInstanceId();
    }
}
