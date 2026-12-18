<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Entity\Chat;
use App\Message\ExtractProjectItemsCommand;
use App\Repository\ConfigRepository;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Flag off is today (G0): with `PROJECTS.BOARD_ENABLED` off, or outside a
 * project, an answer queues nothing for the board.
 */
final class ProjectBoardDispatcherTest extends TestCase
{
    /** @var list<object> */
    private array $queued = [];

    public function testAnAnswerInAProjectChatQueuesTheExtraction(): void
    {
        $this->dispatcher(true)->afterAnswer($this->chat(7));

        self::assertEquals([new ExtractProjectItemsCommand(11, 3)], $this->queued);
    }

    public function testWithTheBoardOffNothingIsQueued(): void
    {
        $this->dispatcher(false)->afterAnswer($this->chat(7));

        self::assertSame([], $this->queued);
    }

    public function testOutsideAProjectNothingIsQueued(): void
    {
        $dispatcher = $this->dispatcher(true);
        $dispatcher->afterAnswer($this->chat(null));
        $dispatcher->afterAnswer(null);

        self::assertSame([], $this->queued);
    }

    public function testAQueueThatFailsNeverReachesTheAnswer(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('redis is down'));

        (new ProjectBoardDispatcher($this->config(true), $bus, new NullLogger()))->afterAnswer($this->chat(7));

        $this->addToAssertionCount(1);
    }

    private function dispatcher(bool $boardOn): ProjectBoardDispatcher
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });

        return new ProjectBoardDispatcher($this->config($boardOn), $bus, new NullLogger());
    }

    private function config(bool $boardOn): ProjectsConfig
    {
        $stored = ['ENABLED' => '1', 'BOARD_ENABLED' => $boardOn ? '1' : '0'];
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => $stored[$setting] ?? null);

        return new ProjectsConfig($repository);
    }

    private function chat(?int $projectId): Chat
    {
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(11);
        $chat->method('getUserId')->willReturn(3);
        $chat->method('getProjectId')->willReturn($projectId);

        return $chat;
    }
}
