<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Digest;

use App\Entity\Message;
use App\Entity\MessageDigest;
use App\Entity\MessageMeta;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Digest\MessageDigestMaintenance;
use App\Service\VectorSearch\QdrantClientInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class MessageDigestMaintenanceTest extends TestCase
{
    private const USER_ID = 7;

    private MessageDigestRepository&MockObject $digestRepository;
    private MessageDigestConfig&Stub $config;
    private QdrantClientInterface&MockObject $qdrantClient;
    private MessageDigestMaintenance $maintenance;

    protected function setUp(): void
    {
        $this->digestRepository = $this->createMock(MessageDigestRepository::class);
        $this->config = $this->createStub(MessageDigestConfig::class);
        $this->qdrantClient = $this->createMock(QdrantClientInterface::class);

        $this->maintenance = $this->maintenanceWith($this->createStub(MessageRepository::class));
    }

    public function testUnderCapUserIsNotPruned(): void
    {
        $this->config->method('getMaxPerUser')->willReturn(5000);
        $this->digestRepository->method('countActiveForUser')->willReturn(4999);

        $this->digestRepository->expects(self::never())->method('findOldestActive');
        $this->digestRepository->expects(self::never())->method('deactivateByIds');
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        self::assertSame(0, $this->maintenance->pruneOverflow(self::USER_ID));
    }

    public function testOverflowDeactivatesOldestAndDeletesTheirPoints(): void
    {
        $this->config->method('getMaxPerUser')->willReturn(5000);
        $this->digestRepository->expects(self::atLeastOnce())->method('countActiveForUser')->willReturn(5002);

        $oldest = [$this->digest(101), $this->digest(102)];
        $this->digestRepository->method('findOldestActive')
            ->willReturnOnConsecutiveCalls($oldest, []);

        $deactivated = [];
        $this->digestRepository->method('deactivateByIds')
            ->willReturnCallback(static function (array $ids) use (&$deactivated): int {
                $deactivated[] = $ids;

                return count($ids);
            });

        $deletedPoints = [];
        $this->qdrantClient->expects(self::atLeastOnce())->method('deleteDigests')
            ->willReturnCallback(static function (array $pointIds) use (&$deletedPoints): void {
                $deletedPoints[] = $pointIds;
            });

        self::assertSame(2, $this->maintenance->pruneOverflow(self::USER_ID));
        self::assertSame([[101, 102]], $deactivated);
        self::assertSame([['dig_7_101', 'dig_7_102']], $deletedPoints);
    }

    public function testPruneToleratesQdrantOutage(): void
    {
        $this->config->method('getMaxPerUser')->willReturn(100);
        $this->digestRepository->method('countActiveForUser')->willReturn(101);
        $this->digestRepository->method('findOldestActive')
            ->willReturnOnConsecutiveCalls([$this->digest(55)], []);
        $this->digestRepository->expects(self::once())->method('deactivateByIds')->willReturn(1);

        $this->qdrantClient->expects(self::once())->method('deleteDigests')
            ->willThrowException(new \RuntimeException('qdrant down'));

        // DB soft-delete already happened; the orphaned vector is filtered by
        // the active payload flag and cleared by the next reindex.
        self::assertSame(1, $this->maintenance->pruneOverflow(self::USER_ID));
    }

    /** The points follow the commit, so they are the caller's. */
    public function testTheDigestsOfDeletedChatsAreDeactivatedAndNamed(): void
    {
        $this->digestRepository->expects(self::once())->method('findActiveIdsByChats')->with(self::USER_ID, [42, 43])->willReturn([201, 202]);
        $this->digestRepository->expects(self::once())->method('deactivateByIds')->with([201, 202])->willReturn(2);
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        self::assertSame([201, 202], $this->maintenance->deactivateRowsOfChats(self::USER_ID, [42, 43]));
    }

    public function testChatsWithoutDigestsAreANoOp(): void
    {
        $this->digestRepository->method('findActiveIdsByChats')->willReturn([]);
        $this->digestRepository->expects(self::never())->method('deactivateByIds');
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        self::assertSame([], $this->maintenance->deactivateRowsOfChats(self::USER_ID, [42]));
    }

    /** A digest can belong to somebody who is not in the chat any more, so each point is deleted for its own account. */
    public function testForgottenDigestsGoWithTheirPoints(): void
    {
        $this->digestRepository->expects(self::once())->method('forgetTitlesOfChats')->with([42])->willReturn([201 => 7, 202 => 8, 203 => 7]);
        $points = [];
        $this->qdrantClient->method('deleteDigests')->willReturnCallback(static function (array $pointIds) use (&$points): void {
            $points[] = $pointIds;
        });
        $rows = [];
        $this->digestRepository->method('deleteForgotten')->willReturnCallback(static function (array $ids) use (&$rows): int {
            $rows[] = $ids;

            return \count($ids);
        });

        self::assertSame(3, $this->maintenance->deleteForgotten($this->maintenance->forgetChats([42])));

        self::assertSame([['dig_7_201', 'dig_7_203'], ['dig_8_202']], $points);
        self::assertSame([[201, 203], [202]], $rows);
    }

    /** The reindex and the nightly job find a point that is left only by its row. Nobody waits for Qdrant once per account. */
    public function testARowStaysWhileItsPointCannotBeDeleted(): void
    {
        $this->qdrantClient->expects(self::once())->method('deleteDigests')->willThrowException(new \RuntimeException('qdrant down'));
        $this->digestRepository->expects(self::never())->method('deleteForgotten');

        self::assertSame(0, $this->maintenance->deleteForgotten([201 => 7, 202 => 8]));
    }

    public function testDeactivateOwnedRemovesOnlyThatPoint(): void
    {
        $this->digestRepository->method('findActiveOwnedId')->willReturn(55);
        $this->digestRepository->expects(self::once())->method('deactivateByIds')->with([55])->willReturn(1);

        $batches = [];
        $this->qdrantClient->expects(self::never())->method('deleteDigest');
        $this->qdrantClient->method('deleteDigests')
            ->willReturnCallback(static function (array $pointIds) use (&$batches): void {
                $batches[] = $pointIds;
            });

        self::assertTrue($this->maintenance->deactivateOwned(self::USER_ID, 55));
        self::assertSame([['dig_7_55']], $batches);
    }

    public function testDeactivateOwnedIsANoOpWhenTheRowIsNotActiveForThisUser(): void
    {
        $this->digestRepository->method('findActiveOwnedId')->willReturn(null);

        $this->digestRepository->expects(self::never())->method('deactivateByIds');
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        self::assertFalse($this->maintenance->deactivateOwned(self::USER_ID, 55));
    }

    public function testDeactivateAllDeletesPointsInBatches(): void
    {
        $pages = [
            0 => [$this->digest(10), $this->digest(11)],
            11 => [$this->digest(20)],
        ];
        $this->digestRepository->expects(self::exactly(3))->method('findActiveForUserAfterId')
            ->willReturnCallback(function (int $userId, int $afterId, int $limit) use ($pages): array {
                self::assertSame(self::USER_ID, $userId);
                self::assertSame(500, $limit);

                return $pages[$afterId] ?? [];
            });

        $deactivated = [];
        $this->digestRepository->expects(self::exactly(2))->method('deactivateByIds')
            ->willReturnCallback(static function (array $ids) use (&$deactivated): int {
                $deactivated[] = $ids;

                return count($ids);
            });

        $batches = [];
        $this->qdrantClient->expects(self::never())->method('deleteDigest');
        $this->qdrantClient->expects(self::exactly(2))->method('deleteDigests')
            ->willReturnCallback(static function (array $pointIds) use (&$batches): void {
                $batches[] = $pointIds;
            });

        self::assertSame(3, $this->maintenance->deactivateAllActive(self::USER_ID));
        self::assertSame([[10, 11], [20]], $deactivated);
        self::assertSame([['dig_7_10', 'dig_7_11'], ['dig_7_20']], $batches);
    }

    public function testDeactivateAllWithNothingIsANoOp(): void
    {
        $this->digestRepository->method('findActiveForUserAfterId')->willReturn([]);

        $this->digestRepository->expects(self::never())->method('deactivateByIds');
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        self::assertSame(0, $this->maintenance->deactivateAllActive(self::USER_ID));
    }

    public function testAMessageWhoseMemoryChangedIsMarkedAndLosesItsDigest(): void
    {
        $message = $this->message(self::USER_ID);
        $messages = $this->createMock(MessageRepository::class);
        $messages->expects(self::once())->method('find')->with(900)->willReturn($message);
        $messages->expects(self::once())->method('save')->with($message);
        $this->digestRepository->expects(self::once())->method('findActiveByUserAndMessageIds')
            ->with(self::USER_ID, [900])
            ->willReturn([$this->digest(90)]);
        $this->digestRepository->expects(self::once())->method('deactivateByIds')->with([90])->willReturn(1);
        $this->qdrantClient->expects(self::once())->method('deleteDigests')->with(['dig_7_90']);

        self::assertTrue($this->maintenanceWith($messages)->retireSupersededMessage(self::USER_ID, 900));
        self::assertSame('1', $message->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
    }

    public function testAMessageWithoutADigestIsStillMarkedSoItGetsNone(): void
    {
        $message = $this->message(self::USER_ID);
        $messages = $this->createMock(MessageRepository::class);
        $messages->method('find')->willReturn($message);
        $messages->expects(self::once())->method('save')->with($message);
        $this->digestRepository->method('findActiveByUserAndMessageIds')->willReturn([]);
        $this->digestRepository->expects(self::never())->method('deactivateByIds');
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        self::assertTrue($this->maintenanceWith($messages)->retireSupersededMessage(self::USER_ID, 900));
        self::assertSame('1', $message->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
    }

    public function testAMarkedMessageIsNotWrittenAgain(): void
    {
        $message = $this->message(self::USER_ID);
        $message->setMeta(MessageMeta::KEY_MEMORY_SUPERSEDED, '1');
        $messages = $this->createMock(MessageRepository::class);
        $messages->method('find')->willReturn($message);
        $messages->expects(self::never())->method('save');
        $this->digestRepository->expects(self::once())->method('findActiveByUserAndMessageIds')->willReturn([]);
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        self::assertTrue($this->maintenanceWith($messages)->retireSupersededMessage(self::USER_ID, 900));
    }

    public function testAMessageOfAnotherAccountOrAMissingOneIsLeftAlone(): void
    {
        $foreign = $this->message(self::USER_ID + 1);
        $messages = $this->createMock(MessageRepository::class);
        $messages->method('find')->willReturnOnConsecutiveCalls($foreign, null);
        $messages->expects(self::never())->method('save');
        $this->digestRepository->expects(self::never())->method('findActiveByUserAndMessageIds');
        $this->digestRepository->expects(self::never())->method('deactivateByIds');
        $this->qdrantClient->expects(self::never())->method('deleteDigests');

        $maintenance = $this->maintenanceWith($messages);

        self::assertFalse($maintenance->retireSupersededMessage(self::USER_ID, 900));
        self::assertNull($foreign->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED));
        self::assertFalse($maintenance->retireSupersededMessage(self::USER_ID, 901));
    }

    private function maintenanceWith(MessageRepository $messages): MessageDigestMaintenance
    {
        return new MessageDigestMaintenance(
            $this->digestRepository,
            $this->config,
            $this->qdrantClient,
            new NullLogger(),
            $messages,
        );
    }

    private function message(int $userId): Message
    {
        $message = new Message();
        $message->setUserId($userId);

        return $message;
    }

    private function digest(int $id): MessageDigest
    {
        $digest = new MessageDigest();
        $digest->setId($id)
            ->setUserId(self::USER_ID)
            ->setChatId(42)
            ->setMessageId($id * 10)
            ->setTitle('digest '.$id)
            ->setChannel('web')
            ->setSourceDate(1_700_000_000)
            ->setActive(true)
            ->setCreated(1_700_000_000);

        return $digest;
    }
}
