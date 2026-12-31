<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Chat;
use App\Repository\ChatRepository;
use App\Repository\GroupMemberRepository;
use App\Repository\SharedChatRepository;
use App\Repository\ShareRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Shared\ChatMembers;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\RunningAnswers;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\Shared\SharedChatTurns;
use App\Service\Chat\Shared\TalkAmongPeople;
use App\Service\Chat\Shared\WritableChats;
use App\Service\Chat\Shared\WriterNames;
use App\Service\Http\LimitWindow;
use App\Service\Iam\AccessGate;
use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Project\Board\ProjectBoardVoices;
use App\Service\Project\Sharing\ProjectSharedChats;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The rules for writing together over empty tables, for tests about a chat
 * its owner alone writes in. The rules themselves are the real ones: a stub
 * of {@see SharedChats} would hand back an empty history.
 */
final class ChatOfOnePerson
{
    /** Counts no chat as shared, and leaves messages as they are. */
    public static function shared(): SharedChats
    {
        return new SharedChats(
            self::stub(SharedChatRepository::class),
            self::stub(ShareRepository::class),
            self::stub(ChatRepository::class),
            self::stub(WriterNames::class),
            self::stub(ProjectSharedChats::class),
        );
    }

    /** Counts every chat as shared: the same chat after somebody else came in. */
    public static function joinedByOthers(): SharedChats
    {
        $rows = self::stub(SharedChatRepository::class);
        $rows->method('hasOtherWriter')->willReturn(true);
        $chats = self::stub(ChatRepository::class);
        $chats->method('find')->willReturnCallback(static function (int $id): Chat {
            $chat = new Chat();
            (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, $id);

            return $chat;
        });

        return new SharedChats($rows, self::stub(ShareRepository::class), $chats, self::stub(WriterNames::class), self::stub(ProjectSharedChats::class));
    }

    /** Lets the owner of a chat write in it, and nobody else. */
    public static function writers(): ChatWriters
    {
        return new ChatWriters(self::stub(WritableChats::class), self::stub(AccessGate::class), self::stub(UserRepository::class), self::shared(), self::stub(ChatRepository::class));
    }

    /** Nobody else may write, so every message is for the AI. */
    private static function talk(): TalkAmongPeople
    {
        return new TalkAmongPeople(
            new ChatMembers(self::stub(ChatRepository::class), self::writers(), self::stub(WritableChats::class), self::stub(SharedChatRepository::class), self::stub(ShareRepository::class), self::stub(GroupMemberRepository::class), self::stub(UserRepository::class), self::stub(ProjectSharedChats::class)),
            self::stub(EntityManagerInterface::class),
            new ProjectBoardDispatcher(self::stub(ProjectBoardVoices::class), self::stub(MessageBusInterface::class), new NullLogger()),
            new LimitWindow(self::stub(RateLimiterFactoryInterface::class), 0),
        );
    }

    /** Lets every answer of the owner start at once. */
    public static function turns(): SharedChatTurns
    {
        return new SharedChatTurns(
            self::writers(),
            self::shared(),
            self::stub(RunningAnswers::class),
            self::stub(SharedChatRepository::class),
            new LockFactory(new InMemoryStore()),
            self::stub(EntityManagerInterface::class),
            self::stub(MessageBusInterface::class),
            new NullLogger(),
            self::talk(),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T&Stub
     */
    private static function stub(string $class): object
    {
        $case = new class('chatOfOnePerson') extends TestCase {
            /**
             * @template T of object
             *
             * @param class-string<T> $class
             *
             * @return T&Stub
             */
            public function stub(string $class): object
            {
                return $this->createStub($class);
            }
        };

        return $case->stub($class);
    }
}
