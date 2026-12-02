<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageDigest;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Message\ExtractMemoriesCommand;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Repository\OtherChatTailRepository;
use App\Service\Feedback\FeedbackMessageGate;
use App\Service\Iam\ConversationCopyService;
use App\Service\Memory\PendingMemoryExtraction;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectMemoryWall;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate G24 against the real database: what is written in a project chat is
 * marked, is never a digest candidate, is never the "other chat" tail, queues
 * no memory extraction and takes no feedback. A chat that left its project
 * behaves like a plain chat again, and the messages it wrote inside stay
 * behind the wall.
 */
final class ProjectMemoryWallStoresTest extends KernelTestCase
{
    private const OWNER_ID = 987_655_101;
    private const PROJECT_ID = 987_655_901;
    private const FAR_FUTURE = 4_000_000_000;

    private EntityManagerInterface $em;
    private MessageRepository $messages;
    private OtherChatTailRepository $tail;
    private ProjectMemoryWall $wall;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->messages = $container->get(MessageRepository::class);
        $this->tail = $container->get(OtherChatTailRepository::class);
        $this->wall = $container->get(ProjectMemoryWall::class);
    }

    public function testGateG24AMessageStoredInAProjectChatIsMarkedAndAPlainOneIsNot(): void
    {
        $inProject = $this->message($this->chat(self::PROJECT_ID), 'the worktop is oak');
        $plain = $this->message($this->chat(null), 'I like green tea');
        $this->em->clear();

        $inProject = $this->messages->find($inProject->getId());
        $plain = $this->messages->find($plain->getId());

        self::assertSame((string) self::PROJECT_ID, $inProject->getMeta(MessageMeta::KEY_PROJECT));
        self::assertNull($plain->getMeta(MessageMeta::KEY_PROJECT));
        self::assertTrue($this->wall->holds($inProject));
        self::assertFalse($this->wall->holds($plain));
    }

    public function testGateG24AChatThatLeftItsProjectIsPlainAgainButKeepsItsProjectMessagesBehindTheWall(): void
    {
        $chat = $this->chat(self::PROJECT_ID);
        $inside = $this->message($chat, 'written in the project');

        static::getContainer()->get(ProjectChatMembership::class)->move($chat, null);
        $after = $this->message($chat, 'written after leaving');
        $this->em->clear();

        self::assertFalse($this->wall->holdsChatId((int) $chat->getId()));
        self::assertTrue($this->wall->holds($this->messages->find($inside->getId())));
        self::assertFalse($this->wall->holds($this->messages->find($after->getId())));
    }

    public function testGateG24ADigestRunLeavesProjectMessagesOut(): void
    {
        $inProject = $this->message($this->chat(self::PROJECT_ID), 'ZITRONENFALTER in the project');
        $left = $this->chat(self::PROJECT_ID);
        $writtenInside = $this->message($left, 'ZITRONENFALTER before leaving');
        static::getContainer()->get(ProjectChatMembership::class)->move($left, null);
        $writtenAfter = $this->message($left, 'plain again');
        $plain = $this->message($this->chat(null), 'plain chat');

        $ids = array_map(
            static fn (Message $m): ?int => $m->getId(),
            $this->messages->findDigestCandidates(self::OWNER_ID, 0, self::FAR_FUTURE, 50),
        );

        self::assertContains($plain->getId(), $ids);
        self::assertContains($writtenAfter->getId(), $ids);
        self::assertNotContains($inProject->getId(), $ids);
        self::assertNotContains($writtenInside->getId(), $ids);
        self::assertSame(
            min($writtenAfter->getId(), $plain->getId()),
            $this->messages->lowestSkippedDigestCandidateId(self::OWNER_ID, 0, 0),
            'the quiet-hole probe sees the same candidates',
        );
    }

    public function testGateG24AProjectChatIsNeverTheOtherChatTail(): void
    {
        $current = $this->chat(null);
        $older = $this->chat(null, time() - 600);
        $this->message($older, 'tail of the plain chat');
        $projectChat = $this->chat(self::PROJECT_ID, time() + 600);
        $this->message($projectChat, 'ZITRONENFALTER in the project');

        $tail = $this->tail->findRecentOtherChatTail(self::OWNER_ID, (int) $current->getId());

        self::assertSame(['tail of the plain chat'], array_map(static fn (Message $m): string => $m->getText(), $tail));
    }

    public function testGateG24TheTailOfAChatThatLeftItsProjectHasNoProjectMessages(): void
    {
        $current = $this->chat(null);
        $left = $this->chat(self::PROJECT_ID, time() + 600);
        $this->message($left, 'ZITRONENFALTER before leaving');
        static::getContainer()->get(ProjectChatMembership::class)->move($left, null);
        $this->message($left, 'plain again');
        $this->em->clear();

        $tail = $this->tail->findRecentOtherChatTail(self::OWNER_ID, (int) $current->getId());

        self::assertSame(['plain again'], array_map(static fn (Message $m): string => $m->getText(), $tail));
    }

    public function testGateG24NoMemoryExtractionIsQueuedForAProjectMessage(): void
    {
        $pending = static::getContainer()->get(PendingMemoryExtraction::class);
        $inProject = $this->message($this->chat(self::PROJECT_ID), 'remember that I am allergic to nuts');
        $plain = $this->message($this->chat(null), 'remember that I am allergic to nuts');

        self::assertNull($pending->build($inProject, 'Noted.', [], [], false, false));
        self::assertInstanceOf(ExtractMemoriesCommand::class, $pending->build($plain, 'Noted.', [], [], false, false));
    }

    public function testGateG24AProjectMessageTakesNoFeedback(): void
    {
        $gate = static::getContainer()->get(FeedbackMessageGate::class);
        $owner = $this->createStub(User::class);
        $owner->method('getId')->willReturn(self::OWNER_ID);
        $inProject = $this->message($this->chat(self::PROJECT_ID), 'answer in the project');
        $left = $this->chat(self::PROJECT_ID);
        $writtenInside = $this->message($left, 'answer before leaving');
        static::getContainer()->get(ProjectChatMembership::class)->move($left, null);
        $plain = $this->message($this->chat(null), 'answer in a plain chat');
        $this->em->clear();

        self::assertSame(Response::HTTP_CONFLICT, $gate->refusal($owner, (int) $inProject->getId())['status'] ?? null);
        self::assertSame(Response::HTTP_CONFLICT, $gate->refusal($owner, (int) $writtenInside->getId())['status'] ?? null);
        self::assertNull($gate->refusal($owner, (int) $plain->getId()));
    }

    public function testGateG24AChatThatLeftItsProjectHandsNoProjectMessageToTheExtraction(): void
    {
        $pending = static::getContainer()->get(PendingMemoryExtraction::class);
        $chat = $this->chat(self::PROJECT_ID);
        $inside = $this->message($chat, 'ZITRONENFALTER before leaving');
        static::getContainer()->get(ProjectChatMembership::class)->move($chat, null);
        $after = $this->message($chat, 'hi');

        $command = $pending->build($after, 'Hello.', [$inside, $after], [], false, false);

        self::assertInstanceOf(ExtractMemoriesCommand::class, $command);
        self::assertSame([['role' => 'user', 'content' => 'hi']], $command->getThreadSnapshot());
    }

    public function testGateG24ADigestOfAProjectMessageIsNeverAMatch(): void
    {
        $digests = static::getContainer()->get(MessageDigestRepository::class);
        $marked = $this->message($this->chat(self::PROJECT_ID), 'ZITRONENFALTER in the project');
        $joinedLater = $this->chat(null);
        $beforeJoining = $this->message($joinedLater, 'written before the chat joined');
        $plain = $this->message($this->chat(null), 'plain chat');
        foreach ([$marked, $beforeJoining, $plain] as $i => $message) {
            $this->em->persist((new MessageDigest())
                ->setId(987_655_000_000 + $i)
                ->setUserId(self::OWNER_ID)
                ->setChatId((int) $message->getChatId())
                ->setMessageId((int) $message->getId())
                ->setTitle('ZITRONENFALTER plan')
                ->setChannel('web')
                ->setSourceDate(time())
                ->setActive(true)
                ->setCreated(time()));
        }
        $joinedLater->setProjectId(self::PROJECT_ID);
        $this->em->flush();

        $ids = [(int) $marked->getId(), (int) $beforeJoining->getId(), (int) $plain->getId()];
        $active = $digests->findActiveMatches(self::OWNER_ID, $ids, [987_655_000_000, 987_655_000_001, 987_655_000_002]);

        self::assertSame([(int) $plain->getId()], $active['message_ids']);
        self::assertSame([987_655_000_002], $active['digest_ids']);
    }

    public function testGateG24ACopyOfAProjectChatKeepsItsMessagesBehindTheWall(): void
    {
        $owner = $this->createStub(User::class);
        $owner->method('getId')->willReturn(self::OWNER_ID);
        $source = $this->chat(self::PROJECT_ID);
        $this->message($source, 'ZITRONENFALTER in the project');
        $left = $this->chat(self::PROJECT_ID);
        $this->message($left, 'ZITRONENFALTER before leaving');
        static::getContainer()->get(ProjectChatMembership::class)->move($left, null);
        $copies = static::getContainer()->get(ConversationCopyService::class);

        $copyIds = [(int) $copies->copyForUser($source, $owner)->getId(), (int) $copies->copyForUser($left, $owner)->getId()];
        $this->em->clear();

        $copied = $this->messages->findBy(['chatId' => $copyIds]);
        self::assertCount(2, $copied);
        foreach ($copied as $message) {
            self::assertFalse($this->wall->holdsChatId($message->getChatId()), 'the copy is a plain chat');
            self::assertTrue($this->wall->holds($message), 'its copied messages stay behind the wall');
        }
        $candidates = array_map(
            static fn (Message $m): ?int => $m->getId(),
            $this->messages->findDigestCandidates(self::OWNER_ID, 0, self::FAR_FUTURE, 50),
        );
        self::assertSame([], array_values(array_intersect($candidates, array_map(static fn (Message $m): ?int => $m->getId(), $copied))));
    }

    private function chat(?int $projectId, ?int $updatedAt = null): Chat
    {
        $chat = (new Chat())->setUserId(self::OWNER_ID)->setTitle('Wall chat')->setSource(Chat::SOURCE_WEB);
        $chat->setProjectId($projectId);
        if (null !== $updatedAt) {
            $chat->setUpdatedAt(new \DateTime('@'.$updatedAt));
        }
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function message(Chat $chat, string $text): Message
    {
        $message = (new Message())
            ->setUserId($chat->getUserId())
            ->setChat($chat)
            ->setText($text)
            ->setDirection('IN')
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setTopic('CHAT')
            ->setDateTime(date('YmdHis'))
            ->setUnixTimestamp(time());
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }
}
