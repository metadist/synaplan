<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageDigest;
use App\Entity\User;
use App\Message\ExtractMemoriesCommand;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Repository\OtherChatTailRepository;
use App\Service\Feedback\FeedbackMessageGate;
use App\Service\Memory\PendingMemoryExtraction;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectMemoryWall;
use App\Tests\Trait\SharedChatFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Gate G10, with G24: a chat several people write in reads no personal
 * memory and writes none, is never digested and is never the "other chat"
 * tail. In its project the project's wall holds it. It keeps to itself after
 * it left the project too, because the words of others stay in it. Only what
 * its owner wrote before anybody else could is the owner's own again.
 */
final class SharedChatMemoryTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private const FAR_FUTURE = 4_000_000_000;

    private EntityManagerInterface $em;
    private User $ana;
    private User $ben;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function whereTheChatIs(): iterable
    {
        yield 'in its project' => [false];
        yield 'after it left the project' => [true];
    }

    #[DataProvider('whereTheChatIs')]
    public function testGateG10NothingOfASharedChatReachesAnybodysMemory(bool $left): void
    {
        $chat = $this->sharedChat($left);
        $messages = [$this->said($chat, 'I am allergic to nuts.'), $this->said($chat, 'I like green tea.', $this->ben)];
        $answer = $this->said($chat, 'Noted.', $this->ben, 'OUT');
        $wall = static::getContainer()->get(ProjectMemoryWall::class);
        $extraction = static::getContainer()->get(PendingMemoryExtraction::class);

        self::assertTrue($wall->holdsChat($chat));
        foreach ($messages as $message) {
            self::assertTrue($wall->holds($message), $message->getText());
            self::assertNull($extraction->build($message, 'Noted.', [$message], [], false, false), $message->getText());
        }
        foreach ([$this->ana, $this->ben] as $person) {
            self::assertNotNull(static::getContainer()->get(FeedbackMessageGate::class)->refusal($person, (int) $answer->getId()), 'no example is learned from it');
        }
    }

    #[DataProvider('whereTheChatIs')]
    public function testGateG10ASharedChatIsNotDigested(bool $left): void
    {
        $chat = $this->sharedChat($left);
        $ids = [];
        foreach ([null, $this->ben] as $i => $author) {
            $message = $this->said($chat, 'ZITRONENFALTER', $author);
            $ids[] = (int) $message->getId();
            $this->em->persist((new MessageDigest())
                ->setId(987_655_000_100 + $i)
                ->setUserId((int) $this->ana->getId())
                ->setChatId((int) $chat->getId())
                ->setMessageId((int) $message->getId())
                ->setTitle('ZITRONENFALTER')
                ->setChannel('web')
                ->setSourceDate(time())
                ->setActive(true)
                ->setCreated(time()));
        }
        $this->em->flush();
        $repository = static::getContainer()->get(MessageRepository::class);

        foreach ([$this->ana, $this->ben] as $person) {
            self::assertSame([], self::ids($repository->findDigestCandidates((int) $person->getId(), 0, self::FAR_FUTURE, 50)));
            self::assertNull($repository->lowestSkippedDigestCandidateId((int) $person->getId(), 0, 0));
        }
        self::assertSame([], static::getContainer()->get(MessageDigestRepository::class)
            ->findActiveMatches((int) $this->ana->getId(), $ids, [987_655_000_100, 987_655_000_101])['message_ids'], 'a digest that is there all the same is not found');
    }

    #[DataProvider('whereTheChatIs')]
    public function testGateG10ASharedChatIsNeverTheTailOfAnother(bool $left): void
    {
        $chat = $this->sharedChat($left);
        $message = $this->said($chat, 'ZITRONENFALTER', secondsAgo: 5);
        $chat->setUpdatedAt(new \DateTime('+1 hour'));
        $current = $this->newChat($this->ana);
        $this->em->flush();
        $tail = static::getContainer()->get(OtherChatTailRepository::class);

        foreach ([$this->ana, $this->ben] as $person) {
            self::assertSame([], self::ids($tail->findRecentOtherChatTail((int) $person->getId(), (int) $current->getId())));
            self::assertSame([], self::ids($tail->findQuotable((int) $person->getId(), [(int) $message->getId()])));
        }
    }

    public function testOnlyWhatTheOwnerWroteAloneIsTheirsAgainAfterItLeft(): void
    {
        $chat = $this->newChat($this->ana);
        $alone = $this->said($chat, 'I like green tea.', $this->ana, secondsAgo: 120);
        $membership = static::getContainer()->get(ProjectChatMembership::class);
        $membership->move($chat, $this->newProject($this->ana)->getUuid());
        $this->shareChat($chat, $this->ben);
        $this->said($chat, 'I am allergic to nuts.', $this->ben, secondsAgo: 90);
        $membership->move($chat, null);
        $this->said($chat, 'What do I have to leave out?', $this->ana);
        $this->said($chat, 'Nuts.', $this->ana, 'OUT', 30);

        self::assertSame([$alone->getId()], self::ids(static::getContainer()->get(MessageRepository::class)->findDigestCandidates((int) $this->ana->getId(), 0, self::FAR_FUTURE, 50)));
        self::assertSame([$alone->getId()], self::ids(static::getContainer()->get(OtherChatTailRepository::class)->findRecentOtherChatTail((int) $this->ana->getId(), (int) $this->newChat($this->ana)->getId())));
    }

    /** The control: what the wall lets through once only the owner ever wrote in the chat. */
    public function testAChatNobodyElseWroteInIsAPlainChatAgainAfterItLeft(): void
    {
        $chat = $this->newChat($this->ana, $this->newProject($this->ana));
        $this->shareChat($chat, $this->ben);
        static::getContainer()->get(ProjectChatMembership::class)->move($chat, null);
        $message = $this->said($chat, 'I like green tea.', $this->ana);
        $current = $this->newChat($this->ana);

        self::assertFalse(static::getContainer()->get(ProjectMemoryWall::class)->holds($message));
        self::assertInstanceOf(ExtractMemoriesCommand::class, static::getContainer()->get(PendingMemoryExtraction::class)->build($message, 'Noted.', [$message], [], false, false));
        self::assertSame([$message->getId()], self::ids(static::getContainer()->get(MessageRepository::class)->findDigestCandidates((int) $this->ana->getId(), 0, self::FAR_FUTURE, 50)));
        self::assertSame([$message->getId()], self::ids(static::getContainer()->get(OtherChatTailRepository::class)->findRecentOtherChatTail((int) $this->ana->getId(), (int) $current->getId())));
    }

    /**
     * @param array<Message> $messages
     *
     * @return list<?int>
     */
    private static function ids(array $messages): array
    {
        return array_map(static fn (Message $message): ?int => $message->getId(), array_values($messages));
    }

    private function sharedChat(bool $left): Chat
    {
        $chat = $this->newChat($this->ana, $this->newProject($this->ana));
        $this->shareChat($chat, $this->ben);
        $this->said($chat, 'How wide is the niche?', $this->ben, secondsAgo: 90);
        if ($left) {
            static::getContainer()->get(ProjectChatMembership::class)->move($chat, null);
        }

        return $chat;
    }
}
