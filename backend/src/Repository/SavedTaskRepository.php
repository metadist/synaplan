<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Agent;
use App\Entity\SavedTask;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SavedTask>
 */
class SavedTaskRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SavedTask::class);
    }

    /**
     * @return list<SavedTask>
     */
    public function findByOwner(int $ownerId): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->orderBy('t.updated', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findByIdAndOwner(int $id, int $ownerId): ?SavedTask
    {
        return $this->findOneBy(['id' => $id, 'ownerId' => $ownerId]);
    }

    public function findByPromptAndOwner(int $promptId, int $ownerId): ?SavedTask
    {
        return $this->findOneBy(['promptId' => $promptId, 'ownerId' => $ownerId]);
    }

    /**
     * @return list<SavedTask>
     */
    public function findAllByPromptAndOwner(int $promptId, int $ownerId): array
    {
        return $this->findBy(['promptId' => $promptId, 'ownerId' => $ownerId]);
    }

    /** Whether a task of any account runs on this prompt, or has a step that names its topic. */
    public function anyUses(int $promptId, string $topic): bool
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.promptId = :promptId OR t.graph LIKE :topic')
            ->setParameter('promptId', $promptId)
            ->setParameter('topic', '%"'.addcslashes($topic, '%_\\').'"%')
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function findEnabledChatTaskForPrompt(int $promptId, int $ownerId): ?SavedTask
    {
        return $this->createQueryBuilder('t')
            ->where('t.promptId = :promptId')
            ->andWhere('t.ownerId = :ownerId')
            ->andWhere('t.enabled = true')
            ->andWhere('t.triggerType = :type')
            ->andWhere('t.graph IS NOT NULL')
            ->setParameter('promptId', $promptId)
            ->setParameter('ownerId', $ownerId)
            ->setParameter('type', SavedTask::TRIGGER_CHAT)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Trigger-agnostic variant of {@see findEnabledChatTaskForPrompt} for Saved
     * Task RUNS: when the task itself is executed (manual, schedule, inbound
     * email), its authored step graph must be used no matter which trigger type
     * the task is configured with.
     */
    public function findEnabledGraphTaskForPrompt(int $promptId, int $ownerId): ?SavedTask
    {
        return $this->createQueryBuilder('t')
            ->where('t.promptId = :promptId')
            ->andWhere('t.ownerId = :ownerId')
            ->andWhere('t.enabled = true')
            ->andWhere('t.graph IS NOT NULL')
            ->setParameter('promptId', $promptId)
            ->setParameter('ownerId', $ownerId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<SavedTask>
     */
    public function findDueScheduled(int $limit, \DateTimeImmutable $now): array
    {
        return $this->createQueryBuilder('t')
            ->leftJoin(Agent::class, 'agent', 'WITH', 'agent.promptId = t.promptId AND agent.ownerId = t.ownerId')
            ->where('t.enabled = true')
            ->andWhere('t.triggerType = :type')
            ->andWhere('t.nextRunAt IS NOT NULL')
            ->andWhere('t.nextRunAt <= :now')
            // In parentheses of its own: the agent decides only among the tasks that are on and due.
            ->andWhere('(agent.id IS NULL OR agent.status NOT IN (:stoppedAgent))')
            ->setParameter('type', SavedTask::TRIGGER_SCHEDULE)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('stoppedAgent', Agent::STOPPED_STATUSES)
            ->orderBy('t.nextRunAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Compare-and-set claim: only succeeds if next_run_at is still the expected value.
     */
    public function claim(SavedTask $task, \DateTimeImmutable $expectedNext, \DateTimeImmutable $tentativeNext): bool
    {
        $id = $task->getId();
        if (null === $id) {
            return false;
        }

        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE BSAVEDTASKS SET BNEXTRUNAT = :next, BUPDATED = :updated WHERE BID = :id AND BNEXTRUNAT = :expected AND BENABLED = 1',
            [
                'next' => $tentativeNext->format('Y-m-d H:i:s'),
                'updated' => time(),
                'id' => $id,
                'expected' => $expectedNext->format('Y-m-d H:i:s'),
            ]
        );

        return $affected > 0;
    }

    public function findByWebhookToken(string $token): ?SavedTask
    {
        if ('' === $token) {
            return null;
        }
        // Resolve the id in SQL so the lookup stays O(1) as tasks grow; the
        // constant-time compare afterwards keeps the DB's collation out of it.
        $id = $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT BID FROM BSAVEDTASKS WHERE BTRIGGERTYPE = :type AND JSON_UNQUOTE(JSON_EXTRACT(BTRIGGERCONFIG, '$.token')) = :token LIMIT 1",
            ['type' => SavedTask::TRIGGER_WEBHOOK, 'token' => $token]
        );
        if (false === $id || null === $id) {
            return null;
        }
        $task = $this->find((int) $id);
        if (!$task instanceof SavedTask) {
            return null;
        }
        $stored = $task->getTriggerConfig()['token'] ?? null;

        return is_string($stored) && hash_equals($stored, $token) ? $task : null;
    }

    public function findEnabledInboundEmailTasks(int $ownerId, int $accountId): array
    {
        // A task on the prompt of a paused or archived agent is left out, as
        // findDueScheduled() leaves it out: a mail does not even try it.
        $tasks = $this->createQueryBuilder('t')
            ->leftJoin(Agent::class, 'agent', 'WITH', 'agent.promptId = t.promptId AND agent.ownerId = t.ownerId')
            ->where('t.ownerId = :ownerId')
            ->andWhere('t.enabled = true')
            ->andWhere('t.triggerType = :type')
            ->andWhere('(agent.id IS NULL OR agent.status NOT IN (:stoppedAgent))')
            ->setParameter('ownerId', $ownerId)
            ->setParameter('type', SavedTask::TRIGGER_INBOUND_EMAIL)
            ->setParameter('stoppedAgent', Agent::STOPPED_STATUSES)
            ->getQuery()
            ->getResult();

        return array_values(array_filter(
            $tasks,
            static fn (SavedTask $task): bool => (int) ($task->getTriggerConfig()['accountId'] ?? 0) === $accountId
        ));
    }

    /** @return list<SavedTask> */
    public function findManual(int $ownerId): array
    {
        /** @var list<SavedTask> $rows */
        $rows = $this->findBy(['ownerId' => $ownerId, 'triggerType' => SavedTask::TRIGGER_MANUAL], ['id' => 'DESC']);

        return $rows;
    }

    public function save(SavedTask $task, bool $flush = true): void
    {
        $this->getEntityManager()->persist($task);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(SavedTask $task, bool $flush = true): void
    {
        $this->getEntityManager()->remove($task);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
