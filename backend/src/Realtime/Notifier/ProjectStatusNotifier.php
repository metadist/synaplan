<?php

declare(strict_types=1);

namespace App\Realtime\Notifier;

use App\Realtime\Channel\UserChannel;
use App\Realtime\Publisher\RealtimePublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Tells the person's open browser that the status of a project's board
 * was written again (`project.status` on `user:{id}`), so the Overview
 * shows it without a reload. The payload holds the project's id only; the
 * page reads the status through the API, which checks access again.
 *
 * Best effort: the page reads the status when it opens too, so the
 * notifier never throws.
 */
final readonly class ProjectStatusNotifier
{
    public const EVENT = 'project.status';

    public function __construct(
        private RealtimePublisherInterface $publisher,
        private LoggerInterface $logger,
    ) {
    }

    public function wrote(string $projectUuid, int $userId): void
    {
        try {
            $this->publisher->publish(new UserChannel($userId), self::EVENT, ['projectId' => $projectUuid]);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectStatusNotifier: publish failed (ignored)', ['error' => $e->getMessage()]);
        }
    }
}
