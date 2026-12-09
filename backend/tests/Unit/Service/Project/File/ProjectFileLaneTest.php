<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Message\ProcessProjectFile;
use App\Repository\ProjectFileRepository;
use App\Service\Project\File\ProjectFileLane;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * A big drop in one project must not hold up a small drop in another: only
 * the first files a project has waiting travel on the fast queue.
 */
final class ProjectFileLaneTest extends TestCase
{
    /** @var list<array{int, string}> file ID and the queue it was sent to */
    private array $sent = [];

    public function testTheFirstFilesOfADropGoFastAndTheRestGoBulk(): void
    {
        $this->lane(waiting: 150)->handOver(3, range(1, 150));

        self::assertCount(150, $this->sent);
        self::assertSame(array_fill(0, ProjectFileLane::FAST_FILES, ProjectFileLane::FAST), \array_slice($this->queues(), 0, ProjectFileLane::FAST_FILES));
        self::assertSame([ProjectFileLane::BULK], array_values(array_unique(\array_slice($this->queues(), ProjectFileLane::FAST_FILES))));
        self::assertSame(range(1, 150), array_column($this->sent, 0), 'the files keep their order');
    }

    public function testASmallDropGoesFast(): void
    {
        $this->lane(waiting: 3)->handOver(3, [11, 12, 13]);

        self::assertSame([ProjectFileLane::FAST, ProjectFileLane::FAST, ProjectFileLane::FAST], $this->queues());
    }

    public function testAFileAddedWhileABigDropWaitsGoesBulk(): void
    {
        $this->lane(waiting: 141)->handOver(3, [200]);

        self::assertSame([ProjectFileLane::BULK], $this->queues());
    }

    public function testFilesAlreadyWaitingTakeTheirShareOfTheFastQueue(): void
    {
        $this->lane(waiting: 12)->handOver(3, [1, 2, 3, 4]);

        self::assertSame([ProjectFileLane::FAST, ProjectFileLane::FAST, ProjectFileLane::BULK, ProjectFileLane::BULK], $this->queues());
    }

    public function testTheCountIsAskedForThisProjectOnly(): void
    {
        $rows = $this->createMock(ProjectFileRepository::class);
        $rows->expects(self::once())->method('countWaiting')->with(42, self::greaterThan(time() - ProjectFileLane::WAITING_WINDOW_SECONDS - 5))->willReturn(1);

        (new ProjectFileLane($this->bus(), $rows))->handOver(42, [1]);

        self::assertSame([ProjectFileLane::FAST], $this->queues());
    }

    public function testNothingToHandOverAsksNothing(): void
    {
        $rows = $this->createMock(ProjectFileRepository::class);
        $rows->expects(self::never())->method('countWaiting');

        (new ProjectFileLane($this->bus(), $rows))->handOver(42, []);

        self::assertSame([], $this->sent);
    }

    private function lane(int $waiting): ProjectFileLane
    {
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('countWaiting')->willReturn($waiting);

        return new ProjectFileLane($this->bus(), $rows);
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []): Envelope {
            self::assertInstanceOf(ProcessProjectFile::class, $message);
            self::assertCount(1, $stamps);
            self::assertInstanceOf(TransportNamesStamp::class, $stamps[0]);
            self::assertCount(1, $stamps[0]->getTransportNames());
            $this->sent[] = [$message->fileId, $stamps[0]->getTransportNames()[0]];

            return new Envelope($message, $stamps);
        });

        return $bus;
    }

    /**
     * @return list<string>
     */
    private function queues(): array
    {
        return array_column($this->sent, 1);
    }
}
