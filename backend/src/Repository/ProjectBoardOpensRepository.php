<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProjectBoardOpens;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProjectBoardOpens>
 */
final class ProjectBoardOpensRepository extends ServiceEntityRepository
{
    private const DAY = 86400;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectBoardOpens::class);
    }

    /** One statement, so two pages that open a board at once are both counted. */
    public function record(int $projectId, \DateTimeImmutable $at): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'INSERT INTO BPROJECTBOARDOPENS (BPROJECTID, BDAY, BCOUNT) VALUES (:project, :day, 1) ON DUPLICATE KEY UPDATE BCOUNT = BCOUNT + 1'
        );
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->bindValue('day', self::day($at));
        $statement->executeStatement();
    }

    public function deleteByProject(int $projectId): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BPROJECTBOARDOPENS WHERE BPROJECTID = :project');
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->executeStatement();
    }

    /**
     * @return array{times: int, projects: int} how often boards were opened since that day, and of how many projects
     */
    public function totals(\DateTimeImmutable $since): array
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT COALESCE(SUM(BCOUNT), 0) AS times, COUNT(DISTINCT BPROJECTID) AS projects FROM BPROJECTBOARDOPENS WHERE BDAY >= :day'
        );
        $statement->bindValue('day', self::day($since));
        $row = $statement->executeQuery()->fetchAssociative() ?: ['times' => 0, 'projects' => 0];

        return ['times' => (int) $row['times'], 'projects' => (int) $row['projects']];
    }

    /**
     * Projects that are at least three weeks old, and how many of them got a
     * message from a person in their third week, apart for projects whose
     * board was opened in the first two weeks and for the others.
     *
     * An opening in the third week does not make a project one "with board":
     * it would count the use it is compared by. A project from before the
     * first opening on record is left out, because nobody counted then.
     *
     * @return array{withBoard: array{projects: int, used: int}, withoutBoard: array{projects: int, used: int}}
     */
    public function thirdWeek(\DateTimeImmutable $now): array
    {
        // The seconds since 1970 of a stored UTC time, whatever zone the session has.
        $created = "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', p.BCREATED)";
        $statement = $this->getEntityManager()->getConnection()->prepare(<<<SQL
            SELECT t.board, COUNT(*) AS projects, SUM(t.used) AS used FROM (
                SELECT
                    EXISTS (
                        SELECT 1 FROM BPROJECTBOARDOPENS o
                        WHERE o.BPROJECTID = p.BID AND o.BDAY < DATE_ADD(DATE(p.BCREATED), INTERVAL 14 DAY)
                    ) AS board,
                    EXISTS (
                        SELECT 1 FROM BCHATS c INNER JOIN BMESSAGES m ON m.BCHATID = c.BID
                        WHERE c.BPROJECTID = p.BID AND m.BDIRECT = 'IN'
                            AND m.BUNIXTIMES >= $created + :start AND m.BUNIXTIMES < $created + :end
                    ) AS used
                FROM BPROJECTS p
                WHERE p.BCREATED <= :old AND p.BCREATED >= (SELECT MIN(BDAY) FROM BPROJECTBOARDOPENS)
            ) t GROUP BY t.board
            SQL);
        $statement->bindValue('start', 14 * self::DAY, ParameterType::INTEGER);
        $statement->bindValue('end', 21 * self::DAY, ParameterType::INTEGER);
        $statement->bindValue('old', $now->setTimezone(new \DateTimeZone('UTC'))->modify('-21 days')->format('Y-m-d H:i:s'));

        $weeks = ['withBoard' => ['projects' => 0, 'used' => 0], 'withoutBoard' => ['projects' => 0, 'used' => 0]];
        foreach ($statement->executeQuery()->fetchAllAssociative() as $row) {
            $weeks[1 === (int) $row['board'] ? 'withBoard' : 'withoutBoard'] = ['projects' => (int) $row['projects'], 'used' => (int) $row['used']];
        }

        return $weeks;
    }

    private static function day(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }
}
