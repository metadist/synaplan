<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\Widget;
use App\Message\DeleteWidgetConversations;
use App\Repository\ShareRepository;
use App\Service\Iam\ResourceKind\WidgetKind;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deletes a widget. From then on no visitor can write; what the visitors
 * wrote so far is deleted in the background ({@see DeletedWidgetCleanup}).
 */
final readonly class WidgetDeletion
{
    public function __construct(
        private ShareRepository $shares,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function delete(Widget $widget): void
    {
        $widgetId = $widget->getWidgetId();
        $this->em->wrapInTransaction(function () use ($widget): void {
            $this->shares->deleteByResource(WidgetKind::KEY, (string) $widget->getId());
            $this->em->remove($widget);
        });
        $this->logger->info('Widget deleted', ['widget_id' => $widgetId]);

        try {
            $this->bus->dispatch(new DeleteWidgetConversations($widgetId));
        } catch (\Throwable $e) {
            // The widget is gone; the hourly clean-up finds its chats without the message.
            $this->logger->error('Chats of a deleted widget were not queued for deletion', ['widget_id' => $widgetId, 'error' => $e->getMessage()]);
        }
    }
}
