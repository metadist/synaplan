<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a person who is no member any more still has in a project: their
 * chats, what they had for themselves, and their calendar address.
 */
final readonly class ProjectLeaverRepository
{
    private Connection $connection;

    public function __construct(EntityManagerInterface $em)
    {
        $this->connection = $em->getConnection();
    }

    /**
     * @return list<int> everybody but the owner who has something of their own in the project
     */
    public function peopleWithTraces(int $projectId, int $ownerId): array
    {
        $statement = $this->connection->prepare(
            "SELECT BUSERID FROM BCHATS WHERE BPROJECTID = :project AND BUSERID <> :owner
             UNION SELECT BCREATEDBY FROM BPROJECTITEMS WHERE BPROJECTID = :project AND BCREATEDBY <> :owner AND BVISIBILITY = 'private'
             UNION SELECT BUSERID FROM BPROJECTMEMBERFEEDS WHERE BPROJECTID = :project AND BUSERID <> :owner"
        );
        $statement->bindValue('project', $projectId);
        $statement->bindValue('owner', $ownerId);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }

    /**
     * @return list<int> the projects of others in which the person has something
     */
    public function projectsWithTracesOf(int $userId): array
    {
        $statement = $this->connection->prepare(
            'SELECT p.BID FROM BPROJECTS p WHERE p.BUSERID <> :user AND (
                 EXISTS (SELECT 1 FROM BCHATS c WHERE c.BPROJECTID = p.BID AND c.BUSERID = :user)
                 OR EXISTS (SELECT 1 FROM BPROJECTITEMS i WHERE i.BPROJECTID = p.BID AND i.BCREATEDBY = :user AND i.BVISIBILITY = \'private\')
                 OR EXISTS (SELECT 1 FROM BPROJECTMEMBERFEEDS f WHERE f.BPROJECTID = p.BID AND f.BUSERID = :user))'
        );
        $statement->bindValue('user', $userId);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }

    /**
     * The chat belongs to somebody else from now on. Every message keeps the
     * person who wrote it, or who asked for it.
     */
    public function handOver(int $chatId, int $toUserId): void
    {
        foreach ([
            'UPDATE BMESSAGES SET BAUTHORID = COALESCE(BAUTHORID, BUSERID), BUSERID = :to WHERE BCHATID = :chat',
            'UPDATE BCHATSUMMARIES SET BUSERID = :to WHERE BCHATID = :chat',
            // The link the person handed out and what they sorted the chat by go with them.
            "UPDATE BCHATS SET BUSERID = :to, BISPUBLIC = 0, BSHARETOKEN = NULL, BOGIMAGEPATH = NULL, BPINNED = 0, BPINNEDAT = NULL, BARCHIVED = 0, BTAGS = '[]' WHERE BID = :chat",
        ] as $sql) {
            $statement = $this->connection->prepare($sql);
            $statement->bindValue('to', $toUserId);
            $statement->bindValue('chat', $chatId);
            $statement->executeStatement();
        }
    }

    /** The project is gone: the chats of its members stay with them as ordinary chats. */
    public function releaseChats(int $projectId): void
    {
        $statement = $this->connection->prepare('UPDATE BCHATS SET BPROJECTID = NULL, BPROJECTSHARED = 0, BMEMORYMODE = NULL WHERE BPROJECTID = :project');
        $statement->bindValue('project', $projectId);
        $statement->executeStatement();
    }
}
