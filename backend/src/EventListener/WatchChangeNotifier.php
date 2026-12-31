<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Message\NotifyWatchesChanged;
use App\Service\CloudWatch\WatchChangeQueue;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The identity transaction has committed by the time the response is sent, a
 * command has ended, or the worker is done with a message. A watch can stop in
 * each of the three.
 */
#[AsEventListener(event: KernelEvents::TERMINATE)]
#[AsEventListener(event: ConsoleEvents::TERMINATE)]
#[AsEventListener(event: WorkerMessageHandledEvent::class)]
final readonly class WatchChangeNotifier
{
    public function __construct(
        private WatchChangeQueue $queue,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(): void
    {
        foreach ($this->queue->pull() as $change) {
            $this->bus->dispatch(new NotifyWatchesChanged($change['instanceId'], $change['externalId']));
        }
    }
}
