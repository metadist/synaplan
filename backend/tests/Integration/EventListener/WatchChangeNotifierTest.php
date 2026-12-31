<?php

declare(strict_types=1);

namespace App\Tests\Integration\EventListener;

use App\Message\NotifyWatchesChanged;
use App\Message\ReadWatchedFile;
use App\Service\CloudWatch\WatchChangeQueue;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A watch stops on the worker or in a command as well as in a request. The
 * cloud is told in each case, or it goes on showing a watch that ended.
 */
final class WatchChangeNotifierTest extends KernelTestCase
{
    public function testTheCloudIsToldAfterAWorkerMessage(): void
    {
        $this->queue()->add('pi_worker', 'ada');

        static::getContainer()->get('event_dispatcher')->dispatch(new WorkerMessageHandledEvent(new Envelope(new ReadWatchedFile(1)), 'async_index'));

        self::assertSame(['pi_worker'], $this->told());
    }

    public function testTheCloudIsToldAfterACommand(): void
    {
        $this->queue()->add('pi_command', 'ada');

        static::getContainer()->get('event_dispatcher')->dispatch(new ConsoleTerminateEvent(new Command('app:test'), new ArrayInput([]), new NullOutput(), 0), ConsoleEvents::TERMINATE);

        self::assertSame(['pi_command'], $this->told());
    }

    private function queue(): WatchChangeQueue
    {
        return static::getContainer()->get(WatchChangeQueue::class);
    }

    /** @return list<string> */
    private function told(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async_index');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $told = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof NotifyWatchesChanged) {
                $told[] = $message->instanceId;
            }
        }

        return $told;
    }
}
