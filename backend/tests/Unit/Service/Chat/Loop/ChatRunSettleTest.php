<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Run;
use App\Repository\ApprovalRepository;
use App\Repository\RunRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunCheck;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunMediaWait;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStep;
use App\Service\Chat\Loop\ChatRunUnitHandler;
use App\Service\Http\ConnectionHeartbeat;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Support\ChatOfOnePerson;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * A page with no stream open learns that a run ended from its row, then
 * reads the chat again. The answer must be in the chat by then, or the page
 * shows an empty answer until it is reloaded ("Keep going" did that).
 */
final class ChatRunSettleTest extends TestCase
{
    /** @var list<string> */
    private array $order = [];

    public function testTheAnswerIsInTheChatBeforeTheRowSaysTheRunEnded(): void
    {
        $this->handler()->settle($this->ended());

        self::assertSame(['answer posted', 'row synced'], $this->order);
    }

    public function testTheRowStillSaysTheRunEndedWhenPostingTheAnswerFails(): void
    {
        $this->handler(failToPost: true)->settle($this->ended());

        self::assertSame(['row synced'], $this->order, 'a run whose post failed must not look as if it still worked');
    }

    /**
     * The person's next message writes the same chat while the answer is
     * posted. A deadlock there closed the manager and dropped the answer for
     * good, so the next run saw the question unanswered and did it again.
     */
    public function testALostLockWhilePostingIsTriedAgainWithAFreshManager(): void
    {
        $settled = $this->handler(lostLocks: 1)->settle($this->ended());

        self::assertTrue($settled);
        self::assertSame(['lost lock', 'manager reset', 'answer posted', 'row synced'], $this->order);
    }

    public function testARunThatKeepsLosingItsLockIsLeftForTheReaper(): void
    {
        $settled = $this->handler(lostLocks: ChatRunUnitHandler::SETTLE_TRIES)->settle($this->ended());

        self::assertFalse($settled, 'the reaper settles it on a later pass');
        self::assertSame(ChatRunUnitHandler::SETTLE_TRIES - 1, \count(array_keys($this->order, 'manager reset', true)));
        self::assertNotContains('row synced', $this->order);
    }

    /** Another process is posting it, or died while it did: the reaper asks again until the answer is there. */
    public function testARunSomebodyElseIsDeliveringIsNotSettledYet(): void
    {
        self::assertFalse($this->handler(delivered: false)->settle($this->ended()));
        self::assertTrue($this->handler(delivered: false, done: true)->settle($this->ended()), 'delivered by another process');
    }

    /** The reaper may settle a run minutes later; the row keeps when the run really ended. */
    public function testARowSettledLateKeepsTheTimeTheRunEnded(): void
    {
        $clock = new MockClock('@1000');
        $state = $this->ended();
        $state->checkpointed(2, 1, 1020, null);
        $row = new Run($state->runId, Run::KIND_CHAT, 7, ChatRunRecords::ORIGIN, 'job', 1000);
        $row->progress(Run::STATUS_RUNNING, null, 0, 0, null, 1000);
        $runs = $this->createStub(RunRepository::class);
        $runs->method('findOneByUuid')->willReturn($row);
        $clock->sleep(460);

        (new ChatRunRecords($runs, $clock, $this->createStub(IncognitoSessions::class), ChatOfOnePerson::writers()))->sync($state);

        self::assertSame(1020, $row->getFinished());
    }

    /** A driver error as MariaDB reports a deadlock. */
    private static function deadlock(): DriverException
    {
        return new class('Deadlock found when trying to get lock') extends \RuntimeException implements DriverException {
            public function getSQLState(): string
            {
                return '40001';
            }
        };
    }

    private function ended(): ChatRunState
    {
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', 7, 11, 5, 'anthropic', 'm', 'en', '', [], 1);
        $state->finish(ChatRunEnd::Finished, 'The answer.');

        return $state;
    }

    private function handler(bool $failToPost = false, int $lostLocks = 0, bool $delivered = true, bool $done = false): ChatRunUnitHandler
    {
        $doctrine = $this->createStub(ManagerRegistry::class);
        $doctrine->method('resetManager')->willReturnCallback(function (): ObjectManager {
            $this->order[] = 'manager reset';

            return $this->createStub(ObjectManager::class);
        });
        $records = $this->createStub(ChatRunRecords::class);
        $records->method('sync')->willReturnCallback(function (): void {
            $this->order[] = 'row synced';
        });
        $delivery = $this->createStub(ChatRunDelivery::class);
        $delivery->method('deliver')->willReturnCallback(function () use ($failToPost, &$lostLocks, $delivered): bool {
            if ($lostLocks > 0) {
                --$lostLocks;
                $this->order[] = 'lost lock';

                throw new DeadlockException(self::deadlock(), null);
            }
            if ($failToPost) {
                throw new \RuntimeException('The database went away.');
            }
            if ($delivered) {
                $this->order[] = 'answer posted';
            }

            return $delivered;
        });
        $delivery->method('isDone')->willReturn($done);

        return new ChatRunUnitHandler(
            $this->createStub(ChatRunStep::class),
            $this->createStub(ChatRunCheck::class),
            $records,
            $delivery,
            new ChatRunApprovals($this->createStub(ApprovalRepository::class), new MockClock(), ApprovalArgsFactory::create()),
            new NullLogger(),
            $this->createStub(ChatRunMediaWait::class),
            $doctrine,
            new ConnectionHeartbeat(new MockClock(), new NullLogger()),
        );
    }
}
