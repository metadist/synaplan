<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Message\ReadProjectFileForBoard;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Service\Project\Board\ProjectBoardFileDispatcher;
use App\Service\Project\Board\ProjectBoardFileReading;
use App\Service\Project\ProjectsAccess;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ProjectBoardFileDispatcherTest extends TestCase
{
    /** @return iterable<string, array{?ProjectFile, bool, int}> */
    public static function files(): iterable
    {
        $row = static fn (string $origin): ProjectFile => new ProjectFile(2, 1, $origin, 7);
        yield 'an upload' => [$row(ProjectFile::ORIGIN_UPLOAD), true, 1];
        yield 'an attachment of a mail' => [$row(ProjectFile::ORIGIN_MAIL), true, 1];
        yield 'a file dropped into a chat' => [$row(ProjectFile::ORIGIN_CHAT), true, 1];
        yield 'the board is off' => [$row(ProjectFile::ORIGIN_UPLOAD), false, 0];
        yield 'made by the assistant' => [$row(ProjectFile::ORIGIN_MADE), true, 0];
        yield 'read before' => [$row(ProjectFile::ORIGIN_UPLOAD)->finishBoardRead('abc'), true, 0];
        yield 'not in the project' => [null, true, 0];
    }

    #[DataProvider('files')]
    public function testWhatIsQueued(?ProjectFile $row, bool $boardOn, int $times): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly($times))->method('dispatch')->with(self::callback(static fn (ReadProjectFileForBoard $m): bool => [1, 2, 0] === [$m->projectId, $m->fileId, $m->failures] && $m->queuedAt === $row?->getBoardQueuedAt()))->willReturn(new Envelope(new \stdClass()));

        $this->dispatcher($row, $boardOn, $bus)->indexed(1, 2);
    }

    public function testAQueueThatIsDownNeverReachesTheFile(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willThrowException(new \RuntimeException('down'));
        $row = new ProjectFile(2, 1, ProjectFile::ORIGIN_UPLOAD, 7);

        $this->dispatcher($row, true, $bus)->indexed(1, 2);

        self::assertNull($row->getBoardQueuedAt(), 'opening the project tries again');
    }

    public function testAFileThatComesBackSaysWhatItWaitsForAndItsOldMessageIsDropped(): void
    {
        $row = (new ProjectFile(2, 1, ProjectFile::ORIGIN_UPLOAD, 7))->setBoardQueued(100);
        $sent = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps) use (&$sent): Envelope {
            $sent = [$message, $stamps[0]->getDelay()];

            return new Envelope($message);
        });
        $queue = $this->dispatcher($row, true, $bus);
        $old = new ReadProjectFileForBoard(1, 2, 0, 100);
        self::assertFalse($queue->isSuperseded($old));

        $queue->again($old, ProjectBoardFileReading::NoBudget, 0, 5000);

        self::assertSame('budget', $row->getBoardWaitsFor());
        self::assertEquals([new ReadProjectFileForBoard(1, 2, 0, (int) $row->getBoardQueuedAt()), 5000], $sent);
        self::assertTrue($queue->isSuperseded($old));
        self::assertFalse($queue->isSuperseded($sent[0]));

        $queue->giveUp($sent[0]);
        self::assertSame([null, null], [$row->getBoardQueuedAt(), $row->getBoardWaitsFor()]);
    }

    private function dispatcher(?ProjectFile $row, bool $boardOn, MessageBusInterface $bus): ProjectBoardFileDispatcher
    {
        $access = $this->createStub(ProjectsAccess::class);
        $access->method('allowsBoardOwner')->willReturn($boardOn);
        $rows = $this->createStub(ProjectFileRepository::class);
        $rows->method('findInProject')->willReturn($row);
        $projects = $this->createStub(ProjectRepository::class);
        $projects->method('findById')->willReturn(new Project(7, 'Kitchen', 'u-1', 'project:u-1'));

        return new ProjectBoardFileDispatcher($access, $rows, $bus, $this->createStub(EntityManagerInterface::class), new NullLogger(), $projects);
    }
}
