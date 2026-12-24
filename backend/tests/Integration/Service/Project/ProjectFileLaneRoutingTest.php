<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\ProjectFile;
use App\Message\ProcessProjectFile;
use App\Message\ReadProjectFileForBoard;
use App\Repository\ProjectFileRepository;
use App\Service\Project\File\ProjectFileLane;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

/**
 * Project files travel on queues of their own, never on the queue of the
 * sign-in mails and the search index, and the waiting count the lane
 * relies on is read per project from the real table.
 */
final class ProjectFileLaneRoutingTest extends KernelTestCase
{
    private const PROJECT = 990_000_001;
    private const OTHER_PROJECT = 990_000_002;
    private const MAX_RETRIES = 5;

    private EntityManagerInterface $em;
    private ProjectFileRepository $rows;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->rows = static::getContainer()->get(ProjectFileRepository::class);
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
        parent::tearDown();
    }

    public function testAProjectFileIsRoutedToItsOwnQueueByDefault(): void
    {
        self::assertSame([ProjectFileLane::FAST], $this->routed(new Envelope(new ProcessProjectFile(1, 2))));
    }

    public function testReadingAFileForTheBoardNeverStandsInFrontOfNewFiles(): void
    {
        self::assertSame([ProjectFileLane::BULK], $this->routed(new Envelope(new ReadProjectFileForBoard(1, 2))));
    }

    public function testTheLaneCanNameEitherQueue(): void
    {
        foreach ([ProjectFileLane::FAST, ProjectFileLane::BULK] as $queue) {
            $envelope = new Envelope(new ProcessProjectFile(1, 2), [new TransportNamesStamp([$queue])]);

            self::assertSame([$queue], $this->routed($envelope));
        }
    }

    public function testBothQueuesRetryBeforeAFileIsParkedInFailed(): void
    {
        $envelope = new Envelope(new ProcessProjectFile(1, 2));
        foreach ([ProjectFileLane::FAST, ProjectFileLane::BULK] as $queue) {
            $strategy = static::getContainer()->get('messenger.retry_strategy_locator')->get($queue);
            self::assertInstanceOf(RetryStrategyInterface::class, $strategy);

            self::assertTrue($strategy->isRetryable($envelope->with(new RedeliveryStamp(self::MAX_RETRIES - 1))));
            self::assertFalse($strategy->isRetryable($envelope->with(new RedeliveryStamp(self::MAX_RETRIES))));
        }
    }

    public function testWaitingCountsOnlyFreshUnplacedFilesOfThisProject(): void
    {
        $now = time();
        $this->row(self::PROJECT, 1)->setReadQueuedAt($now);
        $this->row(self::PROJECT, 2)->setReadQueuedAt($now - 60);
        $this->row(self::PROJECT, 3)->setReadQueuedAt($now - 7200);
        $this->row(self::PROJECT, 4);
        $this->row(self::PROJECT, 5)->setReadQueuedAt($now)->placeByPerson('Offers');
        $this->row(self::PROJECT, 6)->setReadQueuedAt($now)->placeByPerson(null);
        $this->row(self::OTHER_PROJECT, 7)->setReadQueuedAt($now);
        $this->em->flush();

        self::assertSame(2, $this->rows->countWaiting(self::PROJECT, $now - ProjectFileLane::WAITING_WINDOW_SECONDS));
        self::assertSame(1, $this->rows->countWaiting(self::OTHER_PROJECT, $now - ProjectFileLane::WAITING_WINDOW_SECONDS));
    }

    /**
     * @return list<string>
     */
    private function routed(Envelope $envelope): array
    {
        $senders = static::getContainer()->get('messenger.senders_locator');
        self::assertInstanceOf(SendersLocatorInterface::class, $senders);

        return array_keys(iterator_to_array($senders->getSenders($envelope)));
    }

    private function row(int $projectId, int $fileId): ProjectFile
    {
        $row = new ProjectFile(self::PROJECT + $fileId, $projectId, ProjectFile::ORIGIN_UPLOAD, 7);
        $this->em->persist($row);

        return $row;
    }

    private function clear(): void
    {
        $this->rows->deleteByProject(self::PROJECT);
        $this->rows->deleteByProject(self::OTHER_PROJECT);
        $this->em->clear();
    }
}
