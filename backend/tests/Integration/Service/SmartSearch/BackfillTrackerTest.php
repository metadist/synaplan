<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\SmartSearch;

use App\Message\SearchReindexUserMessage;
use App\Repository\ConfigRepository;
use App\Repository\SearchIndexRepository;
use App\Service\SmartSearch\Index\BackfillTracker;
use App\Service\SmartSearch\Index\SearchDocument;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The first full index build runs once per user, whatever rows the index
 * listener wrote before that user's first search. Each tracker gets its own
 * empty cache; the database part is rolled back after every test.
 */
final class BackfillTrackerTest extends KernelTestCase
{
    private const USER_ID = 987_654_322;

    private InMemoryTransport $transport;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->transport = static::getContainer()->get('messenger.transport.async_index');
        $this->transport->reset();
    }

    public function testAUserWithRowsButNoFinishedBuildGetsOne(): void
    {
        // The listener indexed one edited chat; the older chats never were.
        static::getContainer()->get(SearchIndexRepository::class)
            ->upsert(new SearchDocument(self::USER_ID, 'chat', '1', 'Edited after the upgrade', '', time()));

        self::assertTrue($this->tracker()->ensure(self::USER_ID));
        self::assertSame([self::USER_ID], $this->queuedBuilds());
    }

    public function testAPendingBuildIsQueuedOnlyOnce(): void
    {
        $tracker = $this->tracker();

        self::assertTrue($tracker->ensure(self::USER_ID));
        self::assertTrue($tracker->ensure(self::USER_ID));
        self::assertSame([self::USER_ID], $this->queuedBuilds());
    }

    public function testAFinishedBuildOutlivesTheCache(): void
    {
        $this->tracker()->markDone(self::USER_ID);

        self::assertFalse($this->tracker()->ensure(self::USER_ID));
        self::assertSame([], $this->queuedBuilds());
    }

    public function testAFailedBuildIsNotQueuedByEverySearch(): void
    {
        $tracker = $this->tracker();
        $tracker->ensure(self::USER_ID);
        $tracker->markFailed(self::USER_ID);

        self::assertFalse($tracker->ensure(self::USER_ID));
        self::assertSame([self::USER_ID], $this->queuedBuilds());
    }

    public function testABuildOfAnOlderVersionRunsAgain(): void
    {
        static::getContainer()->get(ConfigRepository::class)
            ->upsertValue(self::USER_ID, BackfillTracker::CONFIG_GROUP, BackfillTracker::CONFIG_SETTING, '0');

        self::assertTrue($this->tracker()->ensure(self::USER_ID));
        self::assertSame([self::USER_ID], $this->queuedBuilds());
    }

    private function tracker(): BackfillTracker
    {
        return new BackfillTracker(
            static::getContainer()->get(ConfigRepository::class),
            static::getContainer()->get(MessageBusInterface::class),
            new ArrayAdapter(),
            new NullLogger(),
        );
    }

    /**
     * @return list<int>
     */
    private function queuedBuilds(): array
    {
        $userIds = [];
        foreach ($this->transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof SearchReindexUserMessage) {
                $userIds[] = $message->userId;
            }
        }

        return $userIds;
    }
}
