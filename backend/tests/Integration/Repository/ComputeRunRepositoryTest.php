<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Approval;
use App\Entity\ComputeRun;
use App\Repository\ComputeRunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The concurrent cap counts only runs that hold a sidecar slot, and the
 * reaper purges only runs that finished in its window.
 */
final class ComputeRunRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ComputeRunRepository $runs;
    private int $userId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->runs = static::getContainer()->get(ComputeRunRepository::class);
        $this->userId = random_int(900_000_000, 999_999_999);
    }

    public function testARunWaitingForAnApprovalHoldsNoSlot(): void
    {
        $this->storeRun(ComputeRun::STATUS_RUNNING);
        $this->storeRun(ComputeRun::STATUS_QUEUED);
        $this->storeRun(ComputeRun::STATUS_QUEUED, $this->approval());
        $this->storeRun(ComputeRun::STATUS_SUCCEEDED);
        $this->storeRun(ComputeRun::STATUS_FAILED);

        self::assertSame(2, $this->runs->countActiveForUser($this->userId));
    }

    public function testOnlyAnApprovalThatWasGivenMakesAQueuedRunHoldASlot(): void
    {
        $this->storeRun(ComputeRun::STATUS_QUEUED, $this->approval(static fn (Approval $a) => $a->markApproved(1)));
        $this->storeRun(ComputeRun::STATUS_QUEUED, $this->approval(static fn (Approval $a) => $a->markRejected(1)));
        $this->storeRun(ComputeRun::STATUS_QUEUED, $this->approval(static fn (Approval $a) => $a->markExpired()));
        $this->storeRun(ComputeRun::STATUS_QUEUED, $this->approval(static fn (Approval $a) => $a->markFailed('chat_execution_unsupported')));

        self::assertSame(1, $this->runs->countActiveForUser($this->userId));
    }

    public function testPurgeFindsOnlyRunsThatFinishedInTheWindow(): void
    {
        $now = new \DateTimeImmutable();
        $tooOld = $this->finished($now->modify('-2 hours'));
        $inWindow = $this->finished($now->modify('-15 minutes'));
        $tooNew = $this->finished($now->modify('-1 minute'));

        $found = array_map(
            static fn (ComputeRun $run): string => $run->getRunId(),
            $this->runs->findFinalRunsBetween($now->modify('-20 minutes'), $now->modify('-10 minutes')),
        );

        self::assertContains($inWindow, $found);
        self::assertNotContains($tooOld, $found);
        self::assertNotContains($tooNew, $found);
    }

    private function storeRun(string $status, ?int $approvalId = null): ComputeRun
    {
        $run = new ComputeRun($this->userId, 'q'.bin2hex(random_bytes(12)), ComputeRun::VIA_PLANNER, 'python', 'python', []);
        $run->setStatus($status);
        $run->setApprovalId($approvalId);
        $this->runs->save($run);

        return $run;
    }

    /**
     * @param (\Closure(Approval): void)|null $decide
     */
    private function approval(?\Closure $decide = null): int
    {
        $approval = new Approval($this->userId, 'task_run:1:n1', 'code_run', 'write', time() + 3600);
        if (null !== $decide) {
            $decide($approval);
        }
        $this->em->persist($approval);
        $this->em->flush();

        return (int) $approval->getId();
    }

    private function finished(\DateTimeImmutable $at): string
    {
        $run = $this->storeRun(ComputeRun::STATUS_SUCCEEDED);
        $this->em->getConnection()->update(
            'BCOMPUTERUNS',
            ['BFINISHED' => $at->format('Y-m-d H:i:s')],
            ['BID' => $run->getId()],
        );

        return $run->getRunId();
    }
}
