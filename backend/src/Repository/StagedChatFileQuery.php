<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use Doctrine\DBAL\Connection;

/**
 * Files attached in the chat whose message has not been sent, or waits for
 * its turn in a chat several people write in.
 */
final readonly class StagedChatFileQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * How many of them the account's limit for reading files has not counted.
     * A file sent in an incognito chat stays marked like one that waits, so
     * the usage row decides.
     *
     * @param int $since Unix time; older files whose message was never sent are left behind and hold nothing
     */
    public function countNotCounted(int $userId, int $since): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM BFILES f
              WHERE f.BUSERID = :user AND f.BSOURCE = 'chat_attachment'
                AND ((f.BEPHEMERAL = 1 AND f.BCREATEDAT >= :since)
                    OR EXISTS (
                        SELECT 1 FROM BMESSAGE_FILE_ATTACHMENTS a
                          JOIN BMESSAGES m ON m.BID = a.BMESSAGEID
                         WHERE a.BFILEID = f.BID AND m.BSTATUS = :waiting
                    ))
                AND NOT EXISTS (
                    SELECT 1 FROM BUSELOG u
                     WHERE u.BUSERID = :user AND u.BACTION = 'FILE_ANALYSIS'
                       AND JSON_EXTRACT(u.BMETADATA, '$.file_id') = f.BID
                )",
            ['user' => $userId, 'since' => $since, 'waiting' => Message::STATUS_WAITING],
        );
    }
}
