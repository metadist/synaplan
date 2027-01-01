<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat;

use App\Entity\Message;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Repository\ChatTranscriptQuery;
use App\Service\Chat\ChatDeletionService;
use App\Service\MessagesGateway\ApiSessionChats;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** In the real database, since the ids it gives decide the order within a second. */
final class ApiSessionChatsTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private ApiSessionChats $chats;
    private User $owner;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->chats = static::getContainer()->get(ApiSessionChats::class);
        $this->owner = $this->newUser('api-session-chats');
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testTheChatShowsEveryRequestInItsOrderAndTheSummaryLast(): void
    {
        $at = time();
        $chat = $this->chats->write($this->owner, null, 'kilo-code', SummarizeApiSessionCommand::newId(), 'Fix the parser', 'Done.', 'en', $at);
        $this->chats->writeSummary((int) $chat->getId(), 'The parser is fixed.', 'z-ai/glm-5.3', 'en');
        $this->chats->write($this->owner, $chat, 'kilo-code', SummarizeApiSessionCommand::newId(), 'Add a test', 'Added.', 'en', $at);
        $this->chats->write($this->owner, $chat, 'kilo-code', SummarizeApiSessionCommand::newId(), '', 'Both tests pass.', 'en', $at);
        $now = time();
        $this->em->clear();

        $all = static::getContainer()->get(ChatTranscriptQuery::class)->all((int) $chat->getId());

        self::assertSame(
            ['Fix the parser', 'Done.', 'Add a test', 'Added.', 'Both tests pass.', '[Session log] The parser is fixed.'],
            array_map(static fn (Message $message): string => (string) $message->getText(), $all),
        );
        self::assertLessThanOrEqual($now + 1, $all[5]->getUnixTimestamp(), 'a message the person writes now stands behind all of them');
    }

    public function testARequestIsFoundUntilItsChatIsDeleted(): void
    {
        $id = SummarizeApiSessionCommand::newId();
        $at = time();
        $chatId = (int) $this->chats->write($this->owner, null, 'kilo-code', $id, 'Fix the parser', 'Done.', 'en', $at)->getId();

        self::assertSame($chatId, $this->chats->messageOf($this->owner, $id)?->getChatId());
        $chat = $this->chats->find($this->owner, $chatId, 0);
        self::assertNotNull($chat);
        self::assertNull($this->chats->find($this->newUser('api-session-other'), $chatId, 0));

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->owner->getId(), $chat);
        $this->em->clear();

        self::assertNull($this->chats->messageOf($this->owner, $id));
        self::assertTrue($this->chats->isDeleted($chatId));
    }
}
