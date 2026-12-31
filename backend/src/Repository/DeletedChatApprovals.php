<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Approval;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * What stays of the approvals a chat asked for when the chat is deleted: that
 * somebody decided on a tool, when, and how it ended. What was asked for goes.
 *
 * An approval names who asked in one text column (`chat:<message id>`,
 * `chat_run:<run id>`), and no index helps there. So the rows are looked up
 * first, without a lock, and then changed by their ids: a statement that
 * searches and changes at once would lock the approvals of everybody.
 */
final readonly class DeletedChatApprovals
{
    /** Kept on an approval that was still open when its chat was deleted. */
    public const CHAT_DELETED = 'chat_deleted';

    private const AT_ONCE = 500;

    private const ITS_MESSAGE = 'CAST(SUBSTRING(a.BREQUESTEDBY, 6) AS SIGNED)';

    private const NO_MESSAGE = ' AND NOT EXISTS (SELECT 1 FROM BMESSAGES m WHERE m.BID = '.self::ITS_MESSAGE.')'
        .' AND NOT EXISTS (SELECT 1 FROM BMESSAGEMETA n WHERE n.BMESSAGEID = '.self::ITS_MESSAGE.')';

    /** The two tables are not sorted alike everywhere, and MariaDB refuses to compare them then. */
    private const ITS_RUN = 'CONVERT(SUBSTRING(a.BREQUESTEDBY, 10) USING utf8mb4) COLLATE utf8mb4_unicode_ci';

    /** Has something to empty or to close. */
    private const HOLDS_SOMETHING = '(a.BARGS IS NOT NULL OR a.BPREVIEW IS NOT NULL OR a.BSTATUS IN (:pending, :approved))';

    private const LEFTOVER = 'a.BCREATED < :createdBefore AND '.self::HOLDS_SOMETHING
        ." AND ((a.BREQUESTEDBY REGEXP '^chat:[1-9][0-9]{0,17}$'"
        .' AND '.self::ITS_MESSAGE.' < (SELECT MAX(h.BID) FROM BMESSAGES h)'
        .self::NO_MESSAGE.')'
        ." OR (a.BREQUESTEDBY REGEXP '^chat_run:[0-9A-Z]{26}$'"
        .' AND '.self::ITS_RUN.' < (SELECT MAX(h.BUUID) FROM BRUNS h)'
        .' AND NOT EXISTS (SELECT 1 FROM BRUNS r WHERE r.BUUID = '.self::ITS_RUN.')'
        // LEFT(), because MariaDB asks a long text once per approval and a short one once for all.
        .' AND '.self::ITS_RUN.' NOT IN (SELECT LEFT(k.BMETAVALUE, 26) FROM BMESSAGEMETA k WHERE k.BMETAKEY = :namesItsRun)))';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The approvals that messages of these chats asked for. Only the messages
     * lead to the chat, so it is asked while they are still there.
     *
     * @param list<int> $chatIds
     *
     * @return list<int>
     */
    public function askedByMessagesOf(array $chatIds): array
    {
        if ([] === $chatIds) {
            return [];
        }

        return array_map(intval(...), $this->connection->fetchFirstColumn(
            "SELECT a.BID FROM BAPPROVALS a JOIN BMESSAGES m ON m.BID = CAST(SUBSTRING(a.BREQUESTEDBY, 6) AS SIGNED) WHERE a.BREQUESTEDBY LIKE 'chat:%' AND m.BCHATID IN (:chats)",
            ['chats' => $chatIds],
            ['chats' => ArrayParameterType::INTEGER],
        ));
    }

    /**
     * @param list<string> $requesters
     *
     * @return list<int>
     */
    public function askedBy(array $requesters): array
    {
        $ids = [];
        foreach (array_chunk($requesters, self::AT_ONCE) as $chunk) {
            array_push($ids, ...array_map(intval(...), $this->connection->fetchFirstColumn(
                'SELECT BID FROM BAPPROVALS WHERE BREQUESTEDBY IN (:requesters)',
                ['requesters' => $chunk],
                ['requesters' => ArrayParameterType::STRING],
            )));
        }

        return $ids;
    }

    /**
     * Approvals that still hold what was asked for although the message or the
     * run that asked is gone; both go only with their chat. `chat:0` asked
     * without a message and is none. As with {@see LeftoverChatRows}, what is
     * not below the highest message or run is missing, not deleted. So is a
     * message that still has meta rows, and a run that a message still names.
     *
     * @param string $namesItsRun the key under which a message names its run
     *
     * @return list<int>
     */
    public function leftovers(string $namesItsRun, int $createdBefore, int $limit): array
    {
        return array_map(intval(...), $this->connection->executeQuery(
            'SELECT a.BID FROM BAPPROVALS a WHERE '.self::LEFTOVER.' ORDER BY a.BID LIMIT '.max(1, $limit),
            $this->leftoverParameters($namesItsRun, $createdBefore),
            ['createdBefore' => ParameterType::INTEGER],
        )->fetchFirstColumn());
    }

    /**
     * Asked right before they are emptied, and by key only: finding them took
     * a while, and a message or a run can be back by now.
     *
     * @param list<int> $ids what {@see self::leftovers()} found
     *
     * @return list<int>
     */
    public function stillLeft(array $ids): array
    {
        return array_map(intval(...), $this->connection->executeQuery(
            'SELECT a.BID FROM BAPPROVALS a WHERE a.BID IN (:ids)'
            .self::NO_MESSAGE.' AND NOT EXISTS (SELECT 1 FROM BRUNS r WHERE r.BUUID = '.self::ITS_RUN.')',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        )->fetchFirstColumn());
    }

    /**
     * @param list<string> $requesters
     */
    public function countToForget(array $requesters): int
    {
        return (int) $this->connection->executeQuery(
            'SELECT COUNT(*) FROM BAPPROVALS a WHERE a.BREQUESTEDBY IN (:requesters) AND '.self::HOLDS_SOMETHING,
            ['requesters' => $requesters, 'pending' => Approval::STATUS_PENDING, 'approved' => Approval::STATUS_APPROVED],
            ['requesters' => ArrayParameterType::STRING],
        )->fetchOne();
    }

    /** How many {@see self::leftovers()} would find without a limit. */
    public function countLeftovers(string $namesItsRun, int $createdBefore): int
    {
        return (int) $this->connection->executeQuery(
            'SELECT COUNT(*) FROM BAPPROVALS a WHERE '.self::LEFTOVER,
            $this->leftoverParameters($namesItsRun, $createdBefore),
            ['createdBefore' => ParameterType::INTEGER],
        )->fetchOne();
    }

    /**
     * @return array<string, int|string>
     */
    private function leftoverParameters(string $namesItsRun, int $createdBefore): array
    {
        return [
            'createdBefore' => $createdBefore,
            'pending' => Approval::STATUS_PENDING,
            'approved' => Approval::STATUS_APPROVED,
            'namesItsRun' => $namesItsRun,
        ];
    }

    /**
     * Empties the approvals. One nobody answered expires, one that was
     * approved failed, because its call will not run any more.
     *
     * @param list<int> $ids
     */
    public function forget(array $ids, int $now): void
    {
        foreach (array_chunk($ids, self::AT_ONCE) as $chunk) {
            // The status last: the lines above it ask what it was.
            $this->connection->executeStatement(
                'UPDATE BAPPROVALS SET BARGS = NULL, BPREVIEW = NULL,
                 BRESULTREF = CASE WHEN BSTATUS IN (:pending, :approved) THEN :reason ELSE BRESULTREF END,
                 BDECIDEDAT = CASE WHEN BSTATUS = :pending THEN :now ELSE BDECIDEDAT END,
                 BSTATUS = CASE BSTATUS WHEN :pending THEN :expired WHEN :approved THEN :failed ELSE BSTATUS END
                 WHERE BID IN (:ids)',
                [
                    'pending' => Approval::STATUS_PENDING,
                    'approved' => Approval::STATUS_APPROVED,
                    'expired' => Approval::STATUS_EXPIRED,
                    'failed' => Approval::STATUS_FAILED,
                    'reason' => self::CHAT_DELETED,
                    'now' => $now,
                    'ids' => $chunk,
                ],
                ['now' => ParameterType::INTEGER, 'ids' => ArrayParameterType::INTEGER],
            );
        }
    }
}
