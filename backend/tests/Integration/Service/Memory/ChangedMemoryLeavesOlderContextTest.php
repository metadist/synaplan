<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Memory;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageDigest;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Entity\UserMemory;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Repository\OtherChatTailRepository;
use App\Repository\UserMemoryRepository;
use App\Service\Digest\DigestSearchService;
use App\Service\Digest\GoneMemoryQuotes;
use App\Service\Memory\UserMemoryService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * #3527 against the real database: once a memory is changed or deleted, the
 * message it was taken from stops coming back as older context. Its digest
 * is inactive, it is marked so it gets no new one, and another chat does
 * not quote it. The messages around it stay.
 */
final class ChangedMemoryLeavesOlderContextTest extends KernelTestCase
{
    private const OWNER_ID = 987_655_301;
    private const MEMORY_ID = 1_987_655_301_000;
    private const DIGEST_ID = 1_987_655_301_500;

    private EntityManagerInterface $em;
    private MessageRepository $messages;
    private MessageDigestRepository $digests;
    private OtherChatTailRepository $tail;
    private UserMemoryRepository $memories;
    private UserMemoryService $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->messages = $container->get(MessageRepository::class);
        $this->digests = $container->get(MessageDigestRepository::class);
        $this->tail = $container->get(OtherChatTailRepository::class);
        $this->memories = $container->get(UserMemoryRepository::class);
        $this->service = $container->get(UserMemoryService::class);
    }

    public function testAnEditedMemoryTakesTheMessageItCameFromOutOfTheOlderContext(): void
    {
        [$source, $current] = $this->aMemoryWithItsSourceMessage();

        $this->service->updateMemory(self::MEMORY_ID, $this->owner(), 'Lieblingsfarbe ist grün');
        $this->em->clear();

        $this->assertLeftTheOlderContext($source, $current);
        self::assertSame('Lieblingsfarbe ist grün', $this->memories->findForUser(self::MEMORY_ID, self::OWNER_ID)?->getValue());
    }

    public function testADeletedMemoryTakesTheMessageItCameFromOutOfTheOlderContext(): void
    {
        [$source, $current] = $this->aMemoryWithItsSourceMessage();

        $this->service->deleteMemory(self::MEMORY_ID, $this->owner());
        $this->em->clear();

        $this->assertLeftTheOlderContext($source, $current);
        self::assertNull($this->memories->findForUser(self::MEMORY_ID, self::OWNER_ID));
    }

    /**
     * The answers that were written from the memory cite it. While the
     * memory is there, another chat may quote them: the memory's line in
     * the prompt is the current state. Once it is deleted nothing corrects
     * them, so they are quoted no longer.
     */
    public function testADeletedMemoryTakesTheAnswersWrittenFromItOutOfTheOlderContext(): void
    {
        $this->aMemoryWithoutASource();
        $other = $this->chat(time() - 600);
        $this->message($other, 'Welche Farbe mag ich?');
        $this->message($other, 'Deine Lieblingsfarbe ist Teal [Memory:'.self::MEMORY_ID.'].', 'OUT');
        $this->message($other, 'Und ich wohne in Münster.');
        $current = (int) $this->chat(time())->getId();
        $search = static::getContainer()->get(DigestSearchService::class);

        self::assertSame(
            ['Welche Farbe mag ich?', 'Deine Lieblingsfarbe ist Teal.', 'Und ich wohne in Münster.'],
            array_column($search->recentOtherChatTail(self::OWNER_ID, $current), 'excerpt'),
            'quoted without its citation while the memory is there',
        );

        $this->service->deleteMemory(self::MEMORY_ID, $this->owner());
        $this->em->clear();

        self::assertSame(
            ['Welche Farbe mag ich?', 'Und ich wohne in Münster.'],
            array_column($search->recentOtherChatTail(self::OWNER_ID, $current), 'excerpt'),
        );
    }

    /**
     * An answer can state a memory without citing it. A web chat reply notes
     * the memories its turn had in the prompt, and once one of them is
     * deleted it is quoted no longer, as a digest hit or in the tail.
     */
    public function testADeletedMemoryTakesTheRepliesThatHadItInThePromptOutOfTheOlderContext(): void
    {
        $this->aMemoryWithoutASource();
        $other = $this->chat(time() - 600);
        $this->message($other, 'Welche Farbe mag ich?');
        $reply = $this->message($other, 'Deine Lieblingsfarbe ist Teal.', 'OUT');
        $reply->setMeta(MessageMeta::KEY_MEMORIES_LOADED, (string) self::MEMORY_ID);
        $this->em->flush();
        $current = (int) $this->chat(time())->getId();
        $search = static::getContainer()->get(DigestSearchService::class);
        $quotes = static::getContainer()->get(GoneMemoryQuotes::class);

        self::assertCount(2, $search->recentOtherChatTail(self::OWNER_ID, $current));
        self::assertSame([], $quotes->amongMessages(self::OWNER_ID, [(int) $reply->getId()]));

        $this->service->deleteMemory(self::MEMORY_ID, $this->owner());
        $this->em->clear();

        self::assertSame(['Welche Farbe mag ich?'], array_column($search->recentOtherChatTail(self::OWNER_ID, $current), 'excerpt'));
        self::assertSame([(int) $reply->getId() => true], $quotes->amongMessages(self::OWNER_ID, [(int) $reply->getId()]));
    }

    /**
     * An answer written before the person changed the memory states the old
     * value. The turn that would quote it may not have the memory in its
     * prompt, so it is quoted no longer. One written after the change is.
     */
    public function testAChangedMemoryTakesTheAnswersWrittenBeforeTheChangeOutOfTheOlderContext(): void
    {
        $this->aMemoryWithoutASource();
        $other = $this->chat(time() - 600);
        $this->message($other, 'Welche Farbe mag ich?');
        $this->message($other, 'Deine Lieblingsfarbe ist Teal [Memory:'.self::MEMORY_ID.'].', 'OUT', time() - 600);
        $current = (int) $this->chat(time())->getId();
        $search = static::getContainer()->get(DigestSearchService::class);

        $this->service->updateMemory(self::MEMORY_ID, $this->owner(), 'Lieblingsfarbe ist grün');
        $this->message($other, 'Und jetzt?');
        $this->message($other, 'Deine Lieblingsfarbe ist Grün [Memory:'.self::MEMORY_ID.'].', 'OUT', time() + 60);
        $this->em->clear();

        self::assertSame(
            ['Welche Farbe mag ich?', 'Und jetzt?', 'Deine Lieblingsfarbe ist Grün.'],
            array_column($search->recentOtherChatTail(self::OWNER_ID, $current), 'excerpt'),
        );
    }

    /**
     * A memory can change while a reply is being written. The reply is then
     * stored after the change and still states the value from before. It
     * notes the memory as its turn read it, and that time shows the change:
     * the reply is quoted no longer. A reply that read the memory as it is
     * now stays.
     */
    public function testAReplyWrittenWhileItsMemoryChangedIsQuotedNoLonger(): void
    {
        $readAt = time() - 86400;
        $this->aMemoryWithoutASource($readAt);
        $other = $this->chat(time() - 600);
        $this->message($other, 'Welche Farbe mag ich?');
        $this->service->updateMemory(self::MEMORY_ID, $this->owner(), 'Lieblingsfarbe ist grün');
        $changedAt = $this->memories->findActiveChangeTimes(self::OWNER_ID)[self::MEMORY_ID];
        $stale = $this->message($other, 'Deine Lieblingsfarbe ist Teal [Memory:'.self::MEMORY_ID.'].', 'OUT', $changedAt + 5);
        $stale->setMeta(MessageMeta::KEY_MEMORIES_LOADED, self::MEMORY_ID.':'.$readAt);
        $fresh = $this->message($other, 'Deine Lieblingsfarbe ist Grün [Memory:'.self::MEMORY_ID.'].', 'OUT', $changedAt);
        $fresh->setMeta(MessageMeta::KEY_MEMORIES_LOADED, self::MEMORY_ID.':'.$changedAt);
        $this->em->flush();
        $this->em->clear();

        $gone = static::getContainer()->get(GoneMemoryQuotes::class)->amongMessages(self::OWNER_ID, [(int) $stale->getId(), (int) $fresh->getId()]);

        self::assertSame([(int) $stale->getId() => true], $gone);
    }

    /**
     * Without a note the time a reply was stored decides. One stored in the
     * very second of the change may be from before it, so it is not quoted.
     */
    public function testAnAnswerStoredInTheSecondOfTheChangeIsQuotedNoLonger(): void
    {
        $changedAt = time() - 120;
        $this->aMemoryWithoutASource($changedAt);
        $other = $this->chat(time() - 600);
        $same = $this->message($other, 'Deine Lieblingsfarbe ist Teal [Memory:'.self::MEMORY_ID.'].', 'OUT', $changedAt);
        $later = $this->message($other, 'Deine Lieblingsfarbe ist Teal [Memory:'.self::MEMORY_ID.'].', 'OUT', $changedAt + 1);

        $gone = static::getContainer()->get(GoneMemoryQuotes::class)->amongMessages(self::OWNER_ID, [(int) $same->getId(), (int) $later->getId()]);

        self::assertSame([(int) $same->getId() => true], $gone);
    }

    /**
     * The digest job can be at work on the message while the person changes
     * the memory. Its digest of the old value must not land after that.
     */
    public function testTheMessageOfAChangedMemoryGetsNoNewDigest(): void
    {
        [$source] = $this->aMemoryWithItsSourceMessage();
        $this->service->updateMemory(self::MEMORY_ID, $this->owner(), 'Lieblingsfarbe ist grün');

        $late = (new MessageDigest())
            ->setUserId(self::OWNER_ID)
            ->setChatId((int) $this->messages->find($source)?->getChatId())
            ->setMessageId($source)
            ->setTitle('Lieblingsfarbe ist Teal')
            ->setChannel('web')
            ->setSourceDate(time())
            ->setActive(true)
            ->setCreated(time());

        self::assertNull($this->digests->upsert($late, static fn (): int => self::DIGEST_ID + 1));
        self::assertSame([], $this->digests->findActiveByUserAndMessageIds(self::OWNER_ID, [$source]));
    }

    public function testARenamedMemoryKeepsItsMessage(): void
    {
        [$source, $current] = $this->aMemoryWithItsSourceMessage();

        $this->service->updateMemory(self::MEMORY_ID, $this->owner(), 'Lieblingsfarbe ist Teal', key: 'colour');
        $this->em->clear();

        self::assertCount(1, $this->digests->findActiveByUserAndMessageIds(self::OWNER_ID, [$source]));
        self::assertNull($this->messages->find($source)?->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
        self::assertSame(
            ['Merk dir: meine Lieblingsfarbe ist Teal.', 'Und ich wohne in Münster.'],
            $this->tailOf($current),
        );
    }

    /**
     * @return array{0: int, 1: int} the id of the source message and of the chat the person writes in now
     */
    private function aMemoryWithItsSourceMessage(): array
    {
        $other = $this->chat(time() - 600);
        $source = $this->message($other, 'Merk dir: meine Lieblingsfarbe ist Teal.');
        $this->message($other, 'Und ich wohne in Münster.');
        $current = $this->chat(time());

        $digest = (new MessageDigest())
            ->setUserId(self::OWNER_ID)
            ->setChatId((int) $other->getId())
            ->setMessageId((int) $source->getId())
            ->setTitle('Lieblingsfarbe ist Teal')
            ->setChannel('web')
            ->setSourceDate($source->getUnixTimestamp())
            ->setActive(true)
            ->setCreated(time());
        self::assertNotNull($this->digests->upsert($digest, static fn (): int => self::DIGEST_ID));

        $this->memories->save(new UserMemory(
            id: self::MEMORY_ID,
            userId: self::OWNER_ID,
            category: 'preferences',
            key: 'favorite_color',
            value: 'Lieblingsfarbe ist Teal',
            source: UserMemory::SOURCE_AUTO_DETECTED,
            messageId: (int) $source->getId(),
        ));
        self::assertCount(1, $this->digests->findActiveByUserAndMessageIds(self::OWNER_ID, [(int) $source->getId()]));

        return [(int) $source->getId(), (int) $current->getId()];
    }

    /**
     * @param int|null $changedAt when the memory was last changed; a day ago unless a case needs the very second
     */
    private function aMemoryWithoutASource(?int $changedAt = null): void
    {
        $this->memories->save(new UserMemory(
            id: self::MEMORY_ID,
            userId: self::OWNER_ID,
            category: 'preferences',
            key: 'favorite_color',
            value: 'Lieblingsfarbe ist Teal',
            source: UserMemory::SOURCE_AUTO_DETECTED,
            updated: $changedAt ?? time() - 86400,
        ));
    }

    private function assertLeftTheOlderContext(int $source, int $current): void
    {
        self::assertSame([], $this->digests->findActiveByUserAndMessageIds(self::OWNER_ID, [$source]), 'its digest is inactive');
        self::assertSame(
            [$source],
            $this->digests->findDigestedMessageIds(self::OWNER_ID, [$source]),
            'the row stays, so the digest job does not write it again',
        );
        self::assertSame('1', $this->messages->find($source)?->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
        self::assertSame([$source], $this->digests->findSupersededMessageIds([$source, $current]), 'the digest job finds it in one query for its batch');
        self::assertSame(['Und ich wohne in Münster.'], $this->tailOf($current), 'another chat quotes the rest of that chat only');
    }

    /**
     * @return list<string>
     */
    private function tailOf(int $currentChatId): array
    {
        return array_map(
            static fn (Message $message): string => $message->getText(),
            $this->tail->findRecentOtherChatTail(self::OWNER_ID, $currentChatId),
        );
    }

    private function owner(): User
    {
        $owner = $this->createStub(User::class);
        $owner->method('getId')->willReturn(self::OWNER_ID);

        return $owner;
    }

    private function chat(int $updatedAt): Chat
    {
        $chat = (new Chat())->setUserId(self::OWNER_ID)->setTitle('Memory chat')->setSource(Chat::SOURCE_WEB);
        $chat->setUpdatedAt(new \DateTime('@'.$updatedAt));
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function message(Chat $chat, string $text, string $direction = 'IN', ?int $written = null): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setText($text)
            ->setDirection($direction)
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setTopic('CHAT')
            ->setDateTime(date('YmdHis'))
            ->setUnixTimestamp($written ?? time());
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
