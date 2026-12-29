<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Message;
use App\Message\PublishChatActivity;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * A finished assistant reply is one event, queued after the row is committed.
 * Streaming flushes (status still processing) and the inbound row of the same
 * turn stay quiet, so watchers reload once when the answer is saved.
 *
 * A flush inside a caller's transaction has committed nothing yet in
 * postFlush. That event goes out delayed, so a watcher that reloads on it
 * finds the answer. When the caller rolls back instead, the watcher reloads
 * and finds nothing new.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ChatTurnCompletedListener
{
    /** How long an event waits for the transaction around its flush to commit. */
    public const OPEN_TRANSACTION_DELAY_MS = 1000;

    /** @var list<int> */
    private array $pending = [];

    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unit = $args->getObjectManager()->getUnitOfWork();
        foreach ($unit->getScheduledEntityInsertions() as $entity) {
            $this->consider($entity, []);
        }
        foreach ($unit->getScheduledEntityUpdates() as $entity) {
            $this->consider($entity, $unit->getEntityChangeSet($entity));
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->pending) {
            return;
        }

        $chatIds = array_values(array_unique($this->pending));
        $this->pending = [];
        $stamps = $args->getObjectManager()->getConnection()->isTransactionActive()
            ? [new DelayStamp(self::OPEN_TRANSACTION_DELAY_MS)]
            : [];
        foreach ($chatIds as $chatId) {
            try {
                $this->bus->dispatch(new PublishChatActivity($chatId), $stamps);
            } catch (\Throwable $e) {
                $this->logger->warning('Chat turn activity dispatch failed (ignored)', [
                    'chat_id' => $chatId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param array<string, array{0: mixed, 1: mixed}> $changeSet
     */
    private function consider(object $entity, array $changeSet): void
    {
        if (!$entity instanceof Message || 'OUT' !== $entity->getDirection() || 'complete' !== $entity->getStatus()) {
            return;
        }
        // A first save, a status flip to complete, or any later change of an
        // already-complete reply. A resumed plan can replace a placeholder
        // with a shorter sentence, and watchers still need that update.
        $becameComplete = [] === $changeSet
            || (isset($changeSet['status']) && 'complete' === $changeSet['status'][1]);
        $textChanged = false;
        if (isset($changeSet['text'])) {
            $previousText = is_string($changeSet['text'][0] ?? null) ? $changeSet['text'][0] : '';
            $currentText = is_string($changeSet['text'][1] ?? null) ? $changeSet['text'][1] : '';
            $textChanged = $currentText !== $previousText;
        }
        if (!$becameComplete && !$textChanged) {
            return;
        }

        $chatId = $entity->getChatId();
        if (null === $chatId || $chatId <= 0) {
            return;
        }

        $this->pending[] = $chatId;
    }
}
