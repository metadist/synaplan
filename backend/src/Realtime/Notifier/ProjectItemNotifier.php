<?php

declare(strict_types=1);

namespace App\Realtime\Notifier;

use App\Realtime\Channel\UserChannel;
use App\Realtime\Publisher\RealtimePublisherInterface;
use Psr\Log\LoggerInterface;

/**
 * Tells the person's open browser that the board of a project changed
 * (`project.item` on `user:{id}`), so the line under the answer it changed
 * after, or what a file proposes, appears without a reload. The payload holds ids only; the page
 * reads the item itself through the API, which checks access again.
 *
 * Best effort: the line is also read from the API, so the notifier never
 * throws.
 */
final readonly class ProjectItemNotifier
{
    public const EVENT = 'project.item';

    public function __construct(
        private RealtimePublisherInterface $publisher,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param int|null                                                            $messageId the answer the board changed after; null when a file was read
     * @param list<array{action: string, stage: int, item: string, kind: string}> $changes
     */
    public function wrote(string $projectUuid, int $userId, ?int $messageId, array $changes): void
    {
        foreach ($changes as $change) {
            try {
                $this->publisher->publish(new UserChannel($userId), self::EVENT, [
                    'projectId' => $projectUuid,
                    'itemUuid' => $change['item'],
                    'action' => $change['action'],
                    'messageId' => $messageId,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('ProjectItemNotifier: publish failed (ignored)', ['message_id' => $messageId, 'error' => $e->getMessage()]);

                return;
            }
        }
    }
}
