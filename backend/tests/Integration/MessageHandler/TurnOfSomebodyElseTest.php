<?php

declare(strict_types=1);

namespace App\Tests\Integration\MessageHandler;

use App\AI\Pipeline\UsageHookConfig;
use App\AI\Pipeline\UsageHookMode;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Message\ProcessMessageCommand;
use App\MessageHandler\ProcessMessageCommandHandler;
use App\Service\Chat\ConversationSummaryRefreshDispatcher;
use App\Service\Message\MessageProcessor;
use App\Service\RateLimitService;
use App\Tests\Trait\CreatesTestEntities;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The turn of a message that somebody else wrote into a chat. Its answer
 * lies in the account of the chat and so does the summary of the chat. The
 * turn itself is at the writer's expense. The model is scripted; the
 * handler, the rows and the usage log are real.
 */
#[AllowMockObjectsWithoutExpectations]
final class TurnOfSomebodyElseTest extends KernelTestCase
{
    use CreatesTestEntities;

    private const TRACKING_ID = 4244;

    private User $owner;
    private User $writer;
    private Chat $chat;

    protected function setUp(): void
    {
        self::bootKernel();
        UsageHookConfig::setModeOverride(UsageHookMode::Legacy);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->owner = $this->createUser('turn-chat-owner');
        $this->writer = $this->createUser('turn-chat-writer');
        $this->chat = $this->persistEntity((new Chat())->setUserId((int) $this->owner->getId())->setTitle('Kitchen niche'));
    }

    protected function tearDown(): void
    {
        UsageHookConfig::setModeOverride(null);
        $this->em->getConnection()->executeStatement('DELETE FROM BMESSAGES WHERE BTRACKID = ? AND BUSERID = ?', [self::TRACKING_ID, (int) $this->owner->getId()]);
        $this->removeCreatedEntities();

        parent::tearDown();
    }

    public function testTheAnswerLiesWithTheChatAndTheCostWithTheWriter(): void
    {
        $owner = (int) $this->owner->getId();
        $writer = (int) $this->writer->getId();
        $question = $this->persistEntity((new Message())
            ->setUserId($owner)
            ->setAuthorId($writer)
            ->setChat($this->chat)
            ->setTrackingId(self::TRACKING_ID)
            ->setProviderIndex('WEB')
            ->setMessageType('WEB')
            ->setDirection('IN')
            ->setStatus('queued')
            ->setText('How wide is the niche?'));

        $processor = $this->createMock(MessageProcessor::class);
        $processor->method('process')->willReturn([
            'success' => true,
            'classification' => ['topic' => 'general', 'language' => 'en'],
            'response' => ['content' => 'Two metres.', 'metadata' => [
                'provider' => 'test',
                'model' => 'test-model',
                'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 3, 'total_tokens' => 15],
            ]],
        ]);
        $summaries = $this->createMock(ConversationSummaryRefreshDispatcher::class);
        $summaries->expects(self::once())->method('dispatch')->with((int) $this->chat->getId(), $owner);

        (new ProcessMessageCommandHandler(
            $this->em,
            $processor,
            $summaries,
            static::getContainer()->get(RateLimitService::class),
            new NullLogger(),
        ))(new ProcessMessageCommand((int) $question->getId(), $owner));

        self::assertSame([
            ['BDIRECT' => 'IN', 'BUSERID' => $owner, 'BAUTHORID' => $writer],
            ['BDIRECT' => 'OUT', 'BUSERID' => $owner, 'BAUTHORID' => null],
        ], $this->em->getConnection()->fetchAllAssociative(
            'SELECT BDIRECT, BUSERID, BAUTHORID FROM BMESSAGES WHERE BTRACKID = ? AND BUSERID = ? ORDER BY BID',
            [self::TRACKING_ID, $owner],
        ));
        self::assertSame(
            [$writer],
            array_map(
                static fn (mixed $id): int => (int) $id,
                $this->em->getConnection()->fetchFirstColumn('SELECT BUSERID FROM BUSELOG WHERE BUSERID IN (?, ?)', [$owner, $writer]),
            ),
            'who writes pays, not the account the chat lies in',
        );
    }
}
