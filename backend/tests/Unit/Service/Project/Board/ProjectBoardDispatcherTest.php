<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Message\ExtractProjectItemsCommand;
use App\Message\ExtractProjectItemsFromTalkCommand;
use App\Message\ExtractProjectItemsWhileAskingCommand;
use App\Repository\ChatRepository;
use App\Repository\ConfigRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\Board\ProjectBoardVoices;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectMembers;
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

    private int $chatOwner = 3;

    public function testAnAnswerInAProjectChatQueuesTheExtraction(): void
    {
        $this->dispatcher('1')->afterAnswer($this->chat(7), 3);

        self::assertEquals([new ExtractProjectItemsCommand(11, 3)], $this->queued);
    }

    public function testWhatThePersonAnsweredOnACardTravelsWithTheJobAndIsCut(): void
    {
        $this->dispatcher('1')->afterAnswer($this->chat(7), 3, '- time (What time on Friday?): 10:00');
        $this->dispatcher('1')->afterAnswer($this->chat(7), 3, str_repeat('ä', 5000));

        self::assertEquals(new ExtractProjectItemsCommand(11, 3, '- time (What time on Friday?): 10:00'), $this->queued[0]);
        self::assertInstanceOf(ExtractProjectItemsCommand::class, $this->queued[1]);
        self::assertSame(2000, mb_strlen($this->queued[1]->answered));
    }

    public function testARunThatAsksBackQueuesTheReadingOfWhatThePersonSaid(): void
    {
        $this->dispatcher('1')->whileAsking(11, 3, 'run-1', 'What time on Friday?');

        self::assertEquals([new ExtractProjectItemsWhileAskingCommand(11, 3, 'run-1', 'What time on Friday?')], $this->queued);
    }

    public function testARunThatAsksAgainQueuesWhatWasAnsweredBefore(): void
    {
        $this->dispatcher('1')->whileAsking(11, 3, 'run-1', 'Keep it?', '- time (What time?): 10:00');
        $this->dispatcher('1')->whileAsking(11, 3, 'run-1', 'Keep it?', str_repeat('a', 5000));

        self::assertEquals(new ExtractProjectItemsWhileAskingCommand(11, 3, 'run-1', 'Keep it?', '- time (What time?): 10:00'), $this->queued[0]);
        self::assertSame(2000, mb_strlen($this->queued[1]->answered));
    }

    public function testARunThatAsksBackQueuesNothingWithTheBoardOffForAnotherLevelOrWithoutAChat(): void
    {
        $this->dispatcher('0')->whileAsking(11, 3, 'run-1', 'What time on Friday?');
        $this->dispatcher('admins')->whileAsking(12, 4, 'run-1', 'What time on Friday?');
        $this->dispatcher('1')->whileAsking(0, 3, 'run-1', 'What time on Friday?');

        self::assertSame([], $this->queued);
    }

    public function testAQueueThatFailsNeverReachesTheRunThatAsks(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('redis is down'));

        (new ProjectBoardDispatcher($this->voices('1'), $bus, new NullLogger()))->whileAsking(11, 3, 'run-1', 'What time on Friday?');

        $this->addToAssertionCount(1);
    }

    public function testWithTheBoardOffNothingIsQueued(): void
    {
        $this->dispatcher('0')->afterAnswer($this->chat(7), 3);

        self::assertSame([], $this->queued);
    }

    public function testWithTheBoardForAdminsOnlyAnAdminsChatIsQueued(): void
    {
        $dispatcher = $this->dispatcher('admins');
        $dispatcher->afterAnswer($this->chat(7, 4), 4);
        self::assertSame([], $this->queued, 'not an admin: nothing is queued and no model is paid');

        $dispatcher->afterAnswer($this->chat(7), 3);
        self::assertEquals([new ExtractProjectItemsCommand(11, 3)], $this->queued);
    }

    public function testWithTheBoardForPaidPlansAFreeAccountsChatIsNotQueued(): void
    {
        $dispatcher = $this->dispatcher('paid');
        $dispatcher->afterAnswer($this->chat(7, 5), 5);
        self::assertSame([], $this->queued, 'a free account: nothing is queued and no model is paid');

        $dispatcher->afterAnswer($this->chat(7, 4), 4);
        self::assertEquals([new ExtractProjectItemsCommand(11, 4)], $this->queued);
    }

    public function testOutsideAProjectNothingIsQueued(): void
    {
        $dispatcher = $this->dispatcher('1');
        $dispatcher->afterAnswer($this->chat(null), 3);
        $dispatcher->afterAnswer(null, 3);

        self::assertSame([], $this->queued);
    }

    public function testAQueueThatFailsNeverReachesTheAnswer(): void
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('redis is down'));

        (new ProjectBoardDispatcher($this->voices('1'), $bus, new NullLogger()))->afterAnswer($this->chat(7), 3);

        $this->addToAssertionCount(1);
    }

    public function testWhatTheOwnerSaysToTheOthersIsReadByItself(): void
    {
        $this->dispatcher('1')->afterTalk($this->chat(7), $this->said(3));
        $this->dispatcher('1')->afterTalk($this->chat(7), $this->said(3), true);

        self::assertEquals([new ExtractProjectItemsFromTalkCommand(11, 3, 21), new ExtractProjectItemsFromTalkCommand(11, 3, 21, true)], $this->queued);
    }

    public function testNobodyElsesWordsAndNothingEmptyOutsideAProjectOrWithTheBoardOffIsRead(): void
    {
        $this->dispatcher('1')->afterTalk($this->chat(7), $this->said(4));
        $this->dispatcher('1')->afterTalk($this->chat(7), $this->said(3, ' '));
        $this->dispatcher('1')->afterTalk($this->chat(null), $this->said(3));
        $this->dispatcher('1')->afterTalk(null, $this->said(3));
        $this->dispatcher('0')->afterTalk($this->chat(7), $this->said(3));

        self::assertSame([], $this->queued);
    }

    private function said(int $personId, string $text = 'I call the notary.'): Message
    {
        $message = (new Message())->setUserId($personId)->setText($text);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 21);

        return $message;
    }

    private function dispatcher(string $board): ProjectBoardDispatcher
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });

        return new ProjectBoardDispatcher($this->voices($board), $bus, new NullLogger());
    }

    /** Nobody was invited: every chat's owner owns its project too. Chat 11 is of account 3, chat 12 of account 4. */
    private function voices(string $board): ProjectBoardVoices
    {
        $projects = $this->createStub(ProjectRepository::class);
        $projects->method('findById')->willReturnCallback(fn (): Project => new Project($this->chatOwner, 'Kitchen', 'uuid-1', 'project:uuid-1'));
        $members = $this->createStub(ProjectMembers::class);
        $members->method('has')->willReturnCallback(static fn (Project $project, int $userId): bool => $userId === $project->getUserId());
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturnCallback(fn (int $id): Chat => $this->chat(7, 12 === $id ? 4 : 3));

        return new ProjectBoardVoices($this->access($board), $projects, $members, $chats);
    }

    /** The chat's owner (3) is an admin, account 4 is on a paid plan, account 5 pays nothing. Stripe billing is set up. */
    private function access(string $board): ProjectsAccess
    {
        $stored = ['ENABLED' => '1', 'BOARD_ENABLED' => $board];
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => $stored[$setting] ?? null);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(static fn (int $id): User => (new User())->setUserLevel(match ($id) {
            3 => 'ADMIN',
            5 => 'NEW',
            default => 'PRO',
        }));

        return new ProjectsAccess(new ProjectsConfig($repository), $users, new PremiumFeatureGate(new BillingService('sk_live_test', new StripePriceMap(['PRO' => 'price_1RealPro']))));
    }

    private function chat(?int $projectId, int $ownerId = 3): Chat
    {
        $this->chatOwner = $ownerId;
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(11);
        $chat->method('getUserId')->willReturn($ownerId);
        $chat->method('getProjectId')->willReturn($projectId);

        return $chat;
    }
}
