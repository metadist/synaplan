<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ProjectBrief;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The versions of a project's brief. Rows are written with plain SQL: the
 * update runs in a worker after an answer and must not flush anything else,
 * and the unique pair of project and version decides which of two updates
 * that started from the same version is kept.
 *
 * @extends ServiceEntityRepository<ProjectBrief>
 */
class ProjectBriefRepository extends ServiceEntityRepository
{
    /** How many versions of one project stay. */
    public const KEPT = 20;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectBrief::class);
    }

    /**
     * The brief in use: the highest version of the project.
     *
     * @return array{version: int, text: string}|null
     */
    public function current(int $projectId): ?array
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT BVERSION, BTEXT FROM BPROJECTBRIEFS WHERE BPROJECTID = :project ORDER BY BVERSION DESC LIMIT 1'
        );
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $row = $statement->executeQuery()->fetchAssociative();

        return false === $row ? null : ['version' => (int) $row['BVERSION'], 'text' => (string) $row['BTEXT']];
    }

    /**
     * Writes the version after $baseVersion. False when another update wrote
     * that version first: the caller starts again from the brief as it is now.
     */
    public function writeNext(int $projectId, int $baseVersion, string $text, ?int $chatId, int $at): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        $statement = $connection->prepare(
            'INSERT INTO BPROJECTBRIEFS (BPROJECTID, BVERSION, BTEXT, BCHATID, BAT) VALUES (:project, :version, :text, :chat, :at)'
        );
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->bindValue('version', $baseVersion + 1, ParameterType::INTEGER);
        $statement->bindValue('text', $text);
        $statement->bindValue('chat', $chatId, null === $chatId ? ParameterType::NULL : ParameterType::INTEGER);
        $statement->bindValue('at', $at, ParameterType::INTEGER);
        try {
            $statement->executeStatement();
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        $prune = $connection->prepare('DELETE FROM BPROJECTBRIEFS WHERE BPROJECTID = :project AND BVERSION <= :oldest');
        $prune->bindValue('project', $projectId, ParameterType::INTEGER);
        $prune->bindValue('oldest', $baseVersion + 1 - self::KEPT, ParameterType::INTEGER);
        $prune->executeStatement();

        return true;
    }

    /**
     * Makes $text the only version of the project; an empty text means
     * the project has no brief. The version number keeps counting, so an
     * update that started from an earlier version is not written over it.
     */
    public function replaceAll(int $projectId, string $text, int $at): void
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            if ($this->replaceFrom($projectId, $this->current($projectId)['version'] ?? 0, $text, $at)) {
                return;
            }
        }
    }

    /**
     * Writes the version after $baseVersion and drops every earlier one, so
     * nothing keeps what $text leaves out. False when another update wrote
     * that version first; then nothing is dropped.
     */
    public function replaceFrom(int $projectId, int $baseVersion, string $text, int $at): bool
    {
        if (!$this->writeNext($projectId, $baseVersion, $text, null, $at)) {
            return false;
        }
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BPROJECTBRIEFS WHERE BPROJECTID = :project AND BVERSION <= :base');
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->bindValue('base', $baseVersion, ParameterType::INTEGER);
        $statement->executeStatement();

        return true;
    }

    public function deleteByProject(int $projectId): void
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('DELETE FROM BPROJECTBRIEFS WHERE BPROJECTID = :project');
        $statement->bindValue('project', $projectId, ParameterType::INTEGER);
        $statement->executeStatement();
    }
}
