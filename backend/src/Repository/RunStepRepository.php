<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Run;
use App\Entity\RunStep;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The kept steps of chat runs. Rows are written with plain SQL: a step is
 * recorded from a worker in the middle of a unit, and must neither wait for
 * a flush nor write anything else the unit of work holds.
 *
 * @extends ServiceEntityRepository<RunStep>
 */
class RunStepRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RunStep::class);
    }

    /**
     * Keeps one step of a run that has its row. A second write of the same
     * run and seq changes nothing; a run without a row (an incognito run)
     * keeps none.
     */
    public function record(string $runId, int $seq, string $event, string $json, int $at): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'INSERT IGNORE INTO BRUNSTEPS (BRUNID, BSEQ, BEVENT, BDATA, BAT)'
            .' SELECT :run, :seq, :event, :data, :at FROM BRUNS WHERE BUUID = :owner LIMIT 1'
        );
        $statement->bindValue('run', $runId);
        $statement->bindValue('owner', $runId);
        $statement->bindValue('seq', $seq, ParameterType::INTEGER);
        $statement->bindValue('event', $event);
        $statement->bindValue('data', $json);
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        $statement->executeStatement();
    }

    /**
     * @return list<RunStep> in the order they happened
     */
    public function ofRun(string $runId, int $limit): array
    {
        /** @var list<RunStep> $steps */
        $steps = $this->createQueryBuilder('s')
            ->where('s.runId = :run')
            ->setParameter('run', $runId)
            ->orderBy('s.seq', 'ASC')
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();

        return $steps;
    }

    /**
     * The tool calls of the runs that wrote some replies, in the order they
     * happened. A reply names its run in a meta row. Only the tool name, the
     * outcome, and the arguments are read: the kept result text of a call is
     * up to a few thousand characters and is not needed here.
     *
     * @param list<int> $messageIds
     *
     * @return list<array{message: int, tool: string, failed: bool, declined: bool, args: string}>
     */
    public function toolCallsOfReplies(array $messageIds, string $runMetaKey, string $event): array
    {
        if ([] === $messageIds) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT mm.BMESSAGEID AS message_id,'
            ." JSON_UNQUOTE(JSON_EXTRACT(s.BDATA, '$.tool')) AS tool,"
            ." JSON_EXTRACT(s.BDATA, '$.failed') AS failed,"
            ." JSON_EXTRACT(s.BDATA, '$.declined') AS declined,"
            ." JSON_UNQUOTE(JSON_EXTRACT(s.BDATA, '$.args')) AS args"
            .' FROM BMESSAGEMETA mm'
            .' INNER JOIN BRUNSTEPS s ON s.BRUNID = mm.BMETAVALUE'
            .' WHERE mm.BMESSAGEID IN (:messages) AND mm.BMETAKEY = :key AND s.BEVENT = :event'
            .' ORDER BY mm.BMESSAGEID ASC, s.BSEQ ASC',
            ['messages' => array_values(array_unique($messageIds)), 'key' => $runMetaKey, 'event' => $event],
            ['messages' => ArrayParameterType::INTEGER],
        )->fetchAllAssociative();

        $calls = [];
        foreach ($rows as $row) {
            if (!is_string($row['tool'] ?? null)) {
                continue;
            }
            $calls[] = [
                'message' => (int) $row['message_id'],
                'tool' => $row['tool'],
                'failed' => 'true' === $row['failed'],
                'declined' => 'true' === $row['declined'],
                'args' => is_string($row['args'] ?? null) ? $row['args'] : '',
            ];
        }

        return $calls;
    }

    /**
     * @param list<string> $runIds
     */
    public function deleteForRuns(array $runIds): int
    {
        if ([] === $runIds) {
            return 0;
        }

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM BRUNSTEPS WHERE BRUNID IN (:runs)',
            ['runs' => $runIds],
            ['runs' => ArrayParameterType::STRING],
        );
    }

    /** The steps of every chat run of one chat; they quote what the chat held. */
    public function deleteForChat(int $chatId): int
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'DELETE FROM BRUNSTEPS WHERE BRUNID IN (SELECT BUUID FROM BRUNS WHERE BCHATID = :chat AND BKIND = :kind)'
        );
        $statement->bindValue('chat', $chatId, ParameterType::INTEGER);
        $statement->bindValue('kind', Run::KIND_CHAT);

        return (int) $statement->executeStatement();
    }
}
