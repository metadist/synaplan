<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Exception\StreamCancelledException;
use App\Service\Media\MediaCancellationStore;

/**
 * Stop, seen from inside a step.
 *
 * A step that streams its model answer without showing it sends no chunk
 * through the relay that normally notices Stop. Such a step asks here, on
 * every beat of the stream and before it starts work again.
 */
final readonly class TurnStop
{
    public function __construct(
        private MediaCancellationStore $cancellations,
    ) {
    }

    /**
     * @throws StreamCancelledException when the person pressed Stop for this turn
     */
    public function check(NodeContext $context): void
    {
        $trackId = $context->options['track_id'] ?? null;
        if (!\is_scalar($trackId) || '' === trim((string) $trackId)) {
            return;
        }

        if ($this->cancellations->isCancelled(Message::personOf($context->message), trim((string) $trackId))) {
            throw new StreamCancelledException('Stream cancelled by user');
        }
    }
}
