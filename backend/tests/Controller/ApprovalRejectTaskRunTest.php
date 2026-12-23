<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rejecting an approval is the end of the Saved Task run that waited for it.
 * Asked over HTTP, because no job follows a rejection: what the request does
 * not settle stays as it is for good.
 */
final class ApprovalRejectTaskRunTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;
    private int $taskId;
    private int $runId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->user = (new User())
            ->setMail('approval-reject-'.bin2hex(random_bytes(6)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('approval-reject')
            ->setUserLevel('PRO');
        $this->user->setCreated(date('YmdHis'));
        $this->user->setEmailVerified(true);
        $this->user->setUserDetails(['language' => 'de']);
        $this->em->persist($this->user);
        $this->em->flush();
        static::getContainer()->get(ConfigRepository::class)
            ->setValue((int) $this->user->getId(), ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_APPROVALS_ENABLED, '1');

        $task = new SavedTask((int) $this->user->getId(), 1, 'Wochenbericht');
        $this->em->persist($task);
        $this->em->flush();
        $this->taskId = (int) $task->getId();
        $run = (new SavedTaskRun($this->taskId, 'manual'))->markWaitingApproval('step_1');
        $this->em->persist($run);
        $this->em->flush();
        $this->runId = (int) $run->getId();
    }

    public function testRejectingEndsTheRunThatWaitedForTheApproval(): void
    {
        $this->reject('task_run:'.$this->runId.':step_1');

        $run = $this->em->find(SavedTaskRun::class, $this->runId);
        self::assertSame(SavedTaskRun::STATUS_FAILED, $run?->getStatus());
        self::assertSame('Der Schritt wurde abgelehnt und deshalb nicht ausgeführt.', $run->getError());
        self::assertNull($run->getWaitingNode());
        self::assertSame(1, $this->em->find(SavedTask::class, $this->taskId)?->getConsecutiveFailures());
    }

    public function testRejectingAnApprovalOfAChatMessageLeavesTheRunWaiting(): void
    {
        $this->reject('chat:'.$this->runId);

        $run = $this->em->find(SavedTaskRun::class, $this->runId);
        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run?->getStatus());
        self::assertSame(0, $this->em->find(SavedTask::class, $this->taskId)?->getConsecutiveFailures());
    }

    private function reject(string $requestedBy): void
    {
        $approval = new Approval((int) $this->user->getId(), $requestedBy, 'custom:crm_note', 'write', time() + 3600);
        $this->em->persist($approval);
        $this->em->flush();
        $this->authenticateClient($this->client, $this->user);

        $this->client->request(
            'POST',
            '/api/v1/approvals/'.$approval->getId().'/reject',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: '{}',
        );

        self::assertResponseIsSuccessful();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->clear();
    }
}
