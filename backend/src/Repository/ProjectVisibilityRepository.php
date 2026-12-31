<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Who sees what a project already holds, changed for many rows at once: at
 * the first invitation, and when a chat is shared with the project. The
 * caller holds the project's row and runs in one transaction.
 */
final readonly class ProjectVisibilityRepository
{
    /** The message a log row names stands in a chat that is not shared with the project, or is gone. */
    private const PRIVATE_TRACE = 'EXISTS (
        SELECT 1 FROM BPROJECTITEMLOG l
        LEFT JOIN BMESSAGES lm ON lm.BID = l.BMESSAGEID
        LEFT JOIN BCHATS lc ON lc.BID = lm.BCHATID
        WHERE l.BITEMID = i.BID AND l.BMESSAGEID IS NOT NULL
          AND NOT (lc.BPROJECTID <=> i.BPROJECTID AND lc.BPROJECTSHARED <=> 1))';

    /** A message has the file `f`. */
    private const CARRIED = '(f.BMESSAGEID IS NOT NULL OR EXISTS (SELECT 1 FROM BMESSAGE_FILE_ATTACHMENTS a WHERE a.BFILEID = f.BID))';

    private Connection $connection;

    public function __construct(EntityManagerInterface $em)
    {
        $this->connection = $em->getConnection();
    }

    /**
     * Before the first other person comes in: no chat is shared, and what
     * came out of a chat is the owner's alone, with everything that was read
     * from such a file or changed by such a message, and what they removed
     * from the board. What the owner put into the project by hand is for
     * everybody.
     */
    public function hideWhatChatsBrought(int $projectId, int $ownerId, string $groupKey): void
    {
        $this->closeChats($projectId);
        $this->recordFolder($projectId, $ownerId, $groupKey);
        $this->run("UPDATE BPROJECTFILES p INNER JOIN BFILES f ON f.BID = p.BFILEID AND f.BUSERID = :owner SET p.BVISIBILITY = 'private', p.BADDEDBY = :owner WHERE p.BPROJECTID = :project AND p.BORIGIN IN ('chat', 'made')", ['project' => $projectId, 'owner' => $ownerId]);
        // A row written before the origin was kept says "upload" of a file a chat brought.
        $this->run(
            "UPDATE BPROJECTFILES p INNER JOIN BFILES f ON f.BID = p.BFILEID AND f.BUSERID = :owner SET p.BVISIBILITY = 'private', p.BADDEDBY = :owner
             WHERE p.BPROJECTID = :project AND p.BORIGIN = 'upload' AND f.BSOURCE <> 'project_file' AND ".self::CARRIED,
            ['project' => $projectId, 'owner' => $ownerId],
        );
        $this->withTheirMail($projectId, 'private');
        $this->run(
            "UPDATE BPROJECTITEMS i
             LEFT JOIN BPROJECTFILES f ON i.BSOURCEKIND = 'file' AND f.BFILEID = i.BSOURCEID AND f.BPROJECTID = i.BPROJECTID
             SET i.BVISIBILITY = 'private', i.BCREATEDBY = :owner
             WHERE i.BPROJECTID = :project AND (
                 i.BSOURCEKIND = 'message'
                 OR i.BSTATE = 'dropped'
                 OR (i.BSOURCEKIND = 'file' AND (f.BFILEID IS NULL OR f.BVISIBILITY = 'private'))
                 OR (i.BSOURCEKIND = 'manual' AND i.BSOURCEUID IS NOT NULL)
                 OR ".self::PRIVATE_TRACE.')',
            ['project' => $projectId, 'owner' => $ownerId],
        );
    }

    /**
     * After a person shared a chat: its files with what came in their mail,
     * whoever in the project attached them, and what was read out of the chat
     * and out of these files. An item that another chat of theirs changed as
     * well stays theirs.
     */
    public function showWhatChatBrought(int $projectId, int $chatId, int $userId): void
    {
        $brought = "p.BPROJECTID = :project AND p.BVISIBILITY = 'private' AND (
                 p.BCHATID = :chat
                 OR EXISTS (SELECT 1 FROM BMESSAGES m WHERE m.BID = f.BMESSAGEID AND m.BCHATID = :chat)
                 OR EXISTS (SELECT 1 FROM BMESSAGE_FILE_ATTACHMENTS a INNER JOIN BMESSAGES m ON m.BID = a.BMESSAGEID WHERE a.BFILEID = p.BFILEID AND m.BCHATID = :chat))";
        $statement = $this->connection->prepare("SELECT DISTINCT p.BADDEDBY FROM BPROJECTFILES p INNER JOIN BFILES f ON f.BID = p.BFILEID WHERE $brought");
        $statement->bindValue('project', $projectId);
        $statement->bindValue('chat', $chatId);
        $people = array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
        $this->run("UPDATE BPROJECTFILES p INNER JOIN BFILES f ON f.BID = p.BFILEID SET p.BVISIBILITY = 'project' WHERE $brought", ['project' => $projectId, 'chat' => $chatId]);
        foreach (array_unique([$userId, ...$people]) as $person) {
            $this->showWhatIsOpen($projectId, $person);
        }
    }

    /** One file everybody may see now, with its attachments and what was read out of them. */
    public function showFile(int $projectId, int $fileId, int $userId): void
    {
        $this->run("UPDATE BPROJECTFILES SET BVISIBILITY = 'project' WHERE BPROJECTID = :project AND BFILEID = :file AND BADDEDBY = :user", ['project' => $projectId, 'file' => $fileId, 'user' => $userId]);
        $this->showWhatIsOpen($projectId, $userId);
    }

    /** Whether messages have the file, and none of them in a chat shared with the project. */
    public function isOnlyInPrivateChats(int $projectId, int $fileId): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM BFILES f WHERE f.BID = :file AND '.self::CARRIED.'
               AND NOT EXISTS (
                 SELECT 1 FROM BCHATS c INNER JOIN BMESSAGES m ON m.BCHATID = c.BID
                 LEFT JOIN BMESSAGE_FILE_ATTACHMENTS a ON a.BMESSAGEID = m.BID AND a.BFILEID = f.BID
                 WHERE c.BPROJECTID = :project AND c.BPROJECTSHARED = 1 AND (a.BFILEID IS NOT NULL OR m.BID = f.BMESSAGEID))'
        );
        $statement->bindValue('file', $fileId);
        $statement->bindValue('project', $projectId);

        return false !== $statement->executeQuery()->fetchOne();
    }

    /** What one person has for themselves in a project they left. */
    public function dropPrivateItemsOf(int $projectId, int $userId): void
    {
        $of = ['project' => $projectId, 'user' => $userId];
        $this->run("DELETE l FROM BPROJECTITEMLOG l INNER JOIN BPROJECTITEMS i ON i.BID = l.BITEMID WHERE i.BPROJECTID = :project AND i.BCREATEDBY = :user AND i.BVISIBILITY = 'private'", $of);
        $this->run("DELETE FROM BPROJECTITEMS WHERE BPROJECTID = :project AND BCREATEDBY = :user AND BVISIBILITY = 'private'", $of);
    }

    private function showWhatIsOpen(int $projectId, int $userId): void
    {
        $this->withTheirMail($projectId, 'project');
        $this->run(
            "UPDATE BPROJECTITEMS i
             SET i.BVISIBILITY = 'project'
             WHERE i.BPROJECTID = :project AND i.BCREATEDBY = :user AND i.BVISIBILITY = 'private' AND (
                 (i.BSOURCEKIND = 'message' AND EXISTS (
                     SELECT 1 FROM BMESSAGES m INNER JOIN BCHATS c ON c.BID = m.BCHATID
                     WHERE m.BID = i.BSOURCEID AND c.BPROJECTID = i.BPROJECTID AND c.BPROJECTSHARED = 1))
                 OR (i.BSOURCEKIND = 'file' AND EXISTS (
                     SELECT 1 FROM BPROJECTFILES f WHERE f.BFILEID = i.BSOURCEID AND f.BPROJECTID = i.BPROJECTID AND f.BVISIBILITY = 'project')))
             AND NOT ".self::PRIVATE_TRACE,
            ['project' => $projectId, 'user' => $userId],
        );
    }

    /** An attachment is as open as its mail, down to the mail inside a mail. */
    private function withTheirMail(int $projectId, string $visibility): void
    {
        do {
            $changed = $this->run(
                'UPDATE BPROJECTFILES a INNER JOIN BPROJECTFILES mail ON mail.BFILEID = a.BPARENTFILEID AND mail.BPROJECTID = a.BPROJECTID
                 SET a.BVISIBILITY = mail.BVISIBILITY, a.BADDEDBY = mail.BADDEDBY
                 WHERE a.BPROJECTID = :project AND mail.BVISIBILITY = :visibility AND a.BVISIBILITY <> :visibility',
                ['project' => $projectId, 'visibility' => $visibility],
            );
        } while ($changed > 0);
    }

    /**
     * Every file of the folder gets its row: without one nobody but the
     * owner sees it, and nothing says which chat it came from.
     */
    private function recordFolder(int $projectId, int $ownerId, string $groupKey): void
    {
        $carried = self::CARRIED;
        $this->run(
            "INSERT IGNORE INTO BPROJECTFILES (BFILEID, BPROJECTID, BGROUPBY, BORIGIN, BPARENTFILEID, BVISIBILITY, BADDEDBY, BCREATED)
             SELECT f.BID, :project, 'ai',
                    CASE WHEN f.BSOURCE = 'project_link' THEN 'link' WHEN f.BSOURCE = 'project_text' THEN 'text' WHEN f.BSOURCE = 'mail_attachment' THEN 'mail'
                         WHEN f.BSOURCE <> 'project_file' AND $carried THEN 'chat' ELSE 'upload' END,
                    IF(f.BSOURCE = 'mail_attachment' AND f.BSOURCEID REGEXP '^[0-9]{1,18}$', CAST(f.BSOURCEID AS UNSIGNED), NULL),
                    'project', :owner, UTC_TIMESTAMP()
             FROM BFILES f
             WHERE f.BUSERID = :owner AND f.BGROUPKEY = :folder AND f.BEPHEMERAL = 0
               AND NOT EXISTS (SELECT 1 FROM BPROJECTFILES p WHERE p.BFILEID = f.BID)",
            ['project' => $projectId, 'owner' => $ownerId, 'folder' => $groupKey],
        );
    }

    /**
     * Chat by chat, each by its own number: found through the project, a chat
     * that is moved in the same moment is locked the other way round, and one
     * of the two requests fails.
     */
    private function closeChats(int $projectId): void
    {
        $statement = $this->connection->prepare('SELECT BID FROM BCHATS WHERE BPROJECTID = :project AND BPROJECTSHARED = 1 ORDER BY BID');
        $statement->bindValue('project', $projectId);
        foreach ($statement->executeQuery()->fetchFirstColumn() as $chatId) {
            $this->run('UPDATE BCHATS SET BPROJECTSHARED = 0 WHERE BID = :chat AND BPROJECTID = :project', ['chat' => (int) $chatId, 'project' => $projectId]);
        }
    }

    /** @param array<string, int|string> $values */
    private function run(string $sql, array $values): int
    {
        $statement = $this->connection->prepare($sql);
        foreach ($values as $name => $value) {
            $statement->bindValue($name, $value);
        }

        return (int) $statement->executeStatement();
    }
}
