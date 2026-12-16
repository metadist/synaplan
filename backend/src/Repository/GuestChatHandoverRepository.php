<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Chat;
use App\Entity\Run;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moves a guest chat to the account the guest signed in with (§0 #210).
 *
 * Every guest writes as the one shared guest account, so each statement
 * names that account: only its own rows of the one chat move, never a row
 * another account wrote.
 */
final readonly class GuestChatHandoverRepository
{
    private const GUEST_SOURCE = 'guest';

    private Connection $connection;

    public function __construct(EntityManagerInterface $em)
    {
        $this->connection = $em->getConnection();
    }

    /**
     * Whether a loop run of the chat is still queued or working.
     */
    public function hasWorkingRun(int $chatId): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM BRUNS WHERE BCHATID = :chatId AND BSTATUS IN (:queued, :running) LIMIT 1'
        );
        $statement->bindValue('chatId', $chatId);
        $statement->bindValue('queued', Run::STATUS_QUEUED);
        $statement->bindValue('running', Run::STATUS_RUNNING);

        return false !== $statement->executeQuery()->fetchOne();
    }

    /**
     * Gives the chat, its messages, the files its answers made, its runs and
     * its rolling summary to $toUserId. The chat becomes a web chat and loses the "Guest Chat • …"
     * label, so the list shows its first message until it gets a title.
     *
     * Returns false, and moves nothing, when the chat is no longer a guest
     * chat of $fromUserId. Run it inside the caller's transaction.
     */
    public function handOver(int $chatId, int $fromUserId, int $toUserId): bool
    {
        $chat = $this->connection->prepare(
            'UPDATE BCHATS SET BUSERID = :toUserId, BSOURCE = :web, BTITLE = NULL, BUPDATEDAT = :now
             WHERE BID = :chatId AND BUSERID = :fromUserId AND BSOURCE = :guest'
        );
        $chat->bindValue('toUserId', $toUserId);
        $chat->bindValue('web', Chat::SOURCE_WEB);
        $chat->bindValue('now', date('Y-m-d H:i:s'));
        $chat->bindValue('chatId', $chatId);
        $chat->bindValue('fromUserId', $fromUserId);
        $chat->bindValue('guest', self::GUEST_SOURCE);
        if (1 !== $chat->executeStatement()) {
            return false;
        }

        $this->moveRows(
            'UPDATE BFILES f
             INNER JOIN BMESSAGE_FILE_ATTACHMENTS a ON a.BFILEID = f.BID
             INNER JOIN BMESSAGES m ON m.BID = a.BMESSAGEID
             SET f.BUSERID = :toUserId
             WHERE m.BCHATID = :chatId AND f.BUSERID = :fromUserId',
            $chatId,
            $fromUserId,
            $toUserId,
        );
        $this->moveRows('UPDATE BMESSAGES SET BUSERID = :toUserId WHERE BCHATID = :chatId AND BUSERID = :fromUserId', $chatId, $fromUserId, $toUserId);
        $this->moveRows('UPDATE BRUNS SET BUSERID = :toUserId WHERE BCHATID = :chatId AND BUSERID = :fromUserId', $chatId, $fromUserId, $toUserId);
        $this->moveRows('UPDATE BRUNS SET BSTARTEDBY = :toUserId WHERE BCHATID = :chatId AND BSTARTEDBY = :fromUserId', $chatId, $fromUserId, $toUserId);
        $this->moveRows('UPDATE BCHATSUMMARIES SET BUSERID = :toUserId WHERE BCHATID = :chatId AND BUSERID = :fromUserId', $chatId, $fromUserId, $toUserId);

        return true;
    }

    private function moveRows(string $sql, int $chatId, int $fromUserId, int $toUserId): void
    {
        $statement = $this->connection->prepare($sql);
        $statement->bindValue('toUserId', $toUserId);
        $statement->bindValue('chatId', $chatId);
        $statement->bindValue('fromUserId', $fromUserId);
        $statement->executeStatement();
    }
}
