<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Who wrote in a chat besides its owner, and which of their messages wait
 * for an answer. A message lies in the account of its chat (`BUSERID`) and
 * names its author (`BAUTHORID`).
 */
final readonly class SharedChatRepository
{
    /** What stands where a deleted account wrote (§0 #72). */
    public const DELETED = 'Message deleted';

    /** How many messages from the end {@see mark()} looks at: the page an app loads first. */
    private const MARKED = 50;

    private Connection $connection;

    public function __construct(EntityManagerInterface $em)
    {
        $this->connection = $em->getConnection();
    }

    public function hasOtherWriter(int $chatId): bool
    {
        return [] !== $this->otherWriters($chatId, 1);
    }

    /**
     * The people besides the owner who wrote in the chat, the first one first.
     *
     * @return list<int>
     */
    public function otherWriters(int $chatId, ?int $limit = null): array
    {
        $statement = $this->connection->prepare(
            'SELECT BAUTHORID FROM BMESSAGES
             WHERE BCHATID = :chatId AND BAUTHORID IS NOT NULL AND BAUTHORID <> BUSERID
             GROUP BY BAUTHORID ORDER BY MIN(BID)'.(null === $limit ? '' : ' LIMIT '.$limit)
        );
        $statement->bindValue('chatId', $chatId);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }

    /**
     * Changes whenever the end of the chat does: with a new message, its
     * status, its text, a file that joins it, and the version that is shown.
     */
    public function mark(int $chatId): string
    {
        $statement = $this->connection->prepare(
            'SELECT m.BID, m.BSTATUS, CRC32(m.BTEXT) AS text,
                    (SELECT COUNT(*) FROM BMESSAGE_FILE_ATTACHMENTS f WHERE f.BMESSAGEID = m.BID) AS files,
                    (SELECT CONCAT(COUNT(*), \'-\', COALESCE(SUM(CRC32(CONCAT(q.BMETAKEY, q.BMETAVALUE))), 0)) FROM BMESSAGEMETA q WHERE q.BMESSAGEID = m.BID) AS more
             FROM BMESSAGES m WHERE m.BCHATID = :chatId ORDER BY m.BID DESC LIMIT '.self::MARKED
        );
        $statement->bindValue('chatId', $chatId);

        return hash('xxh128', json_encode($statement->executeQuery()->fetchAllNumeric(), \JSON_THROW_ON_ERROR));
    }

    /** The message that waits longest for its answer. */
    public function oldestWaiting(int $chatId): ?int
    {
        $statement = $this->connection->prepare('SELECT BID FROM BMESSAGES WHERE BCHATID = :chatId AND BSTATUS = :waiting ORDER BY BID LIMIT 1');
        $statement->bindValue('chatId', $chatId);
        $statement->bindValue('waiting', Message::STATUS_WAITING);
        $id = $statement->executeQuery()->fetchOne();

        return false === $id ? null : (int) $id;
    }

    /**
     * The message no longer waits and has this status from now on. Of several
     * callers one gets a yes, so nobody is answered twice.
     */
    public function endWaiting(int $messageId, string $status): bool
    {
        $statement = $this->connection->prepare('UPDATE BMESSAGES SET BSTATUS = :status WHERE BID = :id AND BSTATUS = :waiting');
        $statement->bindValue('status', $status);
        $statement->bindValue('id', $messageId);
        $statement->bindValue('waiting', Message::STATUS_WAITING);

        return 1 === (int) $statement->executeStatement();
    }

    /** A question nobody works on any more gets no answer. One whose answer came after all keeps it. */
    public function leaveUnanswered(int $messageId): void
    {
        $statement = $this->connection->prepare("UPDATE BMESSAGES SET BSTATUS = :unanswered WHERE BID = :id AND BDIRECT = 'IN' AND BSTATUS = 'processing'");
        $statement->bindValue('unanswered', Message::STATUS_UNANSWERED);
        $statement->bindValue('id', $messageId);
        $statement->executeStatement();
    }

    /**
     * The chats with a message that has waited since before this time.
     *
     * @return list<int>
     */
    public function chatsWaitingSince(int $before): array
    {
        $statement = $this->connection->prepare('SELECT DISTINCT BCHATID FROM BMESSAGES WHERE BSTATUS = :waiting AND BUNIXTIMES < :before AND BCHATID IS NOT NULL');
        $statement->bindValue('waiting', Message::STATUS_WAITING);
        $statement->bindValue('before', $before);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }

    /**
     * Takes back what a person wrote in the chats of others. The rows stay,
     * so the chat keeps its order and the answers their question. The words
     * and the file of the message go, and so do the copies of the words:
     * where others quoted them, in what was searched for, and in what the
     * steps of the answer were given. What the AI answered stays. Of an
     * answer that is still being written nothing stays, unless it stood in the
     * chat before and was only being continued. A message that waited gets none.
     *
     * @return list<int> the chats they wrote in
     */
    public function forget(int $userId): array
    {
        $turns = 'm.BAUTHORID = :userId AND m.BUSERID <> :userId';
        $theirs = $turns." AND m.BDIRECT = 'IN'";
        $unfinished = $turns." AND m.BDIRECT = 'OUT' AND m.BSTATUS = 'processing'";
        $chats = $this->ids("SELECT DISTINCT m.BCHATID FROM BMESSAGES m WHERE $theirs AND m.BCHATID IS NOT NULL", $userId);
        // Read first: a DELETE with this join would lock the quotes of every chat until the account is gone.
        $quotes = $this->ids(
            "SELECT q.BID FROM BMESSAGEMETA source
             INNER JOIN BMESSAGES m ON m.BID = CAST(source.BMETAVALUE AS UNSIGNED)
             INNER JOIN BMESSAGEMETA q ON q.BMESSAGEID = source.BMESSAGEID AND q.BMETAKEY = 'quoted_text'
             WHERE source.BMETAKEY = 'quoted_message_id' AND $theirs",
            $userId,
        );
        $this->connection->executeStatement('DELETE FROM BMESSAGEMETA WHERE BID IN (?)', [$quotes], [ArrayParameterType::INTEGER]);

        foreach ([
            // First, so that the two after it leave these answers alone.
            "UPDATE BMESSAGES m INNER JOIN BMESSAGEMETA stood ON stood.BMESSAGEID = m.BID AND stood.BMETAKEY = '".MessageMeta::KEY_STOOD_BEFORE."' SET m.BSTATUS = 'complete' WHERE $unfinished",
            "DELETE q FROM BMESSAGEMETA q INNER JOIN BMESSAGES m ON m.BID = q.BMESSAGEID WHERE $unfinished",
            "DELETE m FROM BMESSAGES m WHERE $unfinished",
            "DELETE q FROM BMESSAGEMETA q INNER JOIN BMESSAGES m ON m.BID = q.BMESSAGEID WHERE $theirs AND q.BMETAKEY IN ('quoted_text', 'waiting_turn')",
            "DELETE q FROM BMESSAGEMETA q INNER JOIN BMESSAGES m ON m.BID = q.BMESSAGEID WHERE $turns AND q.BMETAKEY IN ('web_search_query', 'media_prompt', 'task_plan_definition')",
            "UPDATE BMESSAGE_TASKS t INNER JOIN BMESSAGES m ON m.BID = t.BMESSAGEID SET t.BRESULTREF = JSON_REMOVE(t.BRESULTREF, '$.step_input', '$.query', '$.recovery') WHERE $theirs",
            "UPDATE BSEARCHRESULTS s INNER JOIN BMESSAGES m ON m.BID = s.BMESSAGEID SET s.BQUERY = '' WHERE $theirs",
            "UPDATE BMESSAGES m SET m.BTEXT = '".self::DELETED."', m.BFILE = 0, m.BFILEPATH = '', m.BFILETYPE = '', m.BFILETEXT = '',
             m.BSTATUS = IF(m.BSTATUS IN ('".Message::STATUS_WAITING."', 'processing'), '".Message::STATUS_UNANSWERED."', m.BSTATUS) WHERE $theirs",
        ] as $sql) {
            $statement = $this->connection->prepare($sql);
            $statement->bindValue('userId', $userId);
            $statement->executeStatement();
        }

        return $chats;
    }

    /** @return list<int> */
    private function ids(string $sql, int $userId): array
    {
        $statement = $this->connection->prepare($sql);
        $statement->bindValue('userId', $userId);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }
}
