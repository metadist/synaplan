<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;

/**
 * Rows that name a chat which is gone, in the tables without a foreign key to
 * the chats. A chat is taken for gone only below the highest one there is and
 * while no message names it: while a backup is played back, chats can be
 * missing that were never deleted.
 *
 * Finding them reads whole tables. Whoever deletes asks once more right before
 * for the few that were found, because a chat can have come back meanwhile.
 */
final readonly class LeftoverChatRows
{
    /** Each table with the column that tells how old a row is. */
    private const TABLES = [
        'BDESKTOPJOBS' => 'BCREATED',
        'BMESSAGEDIGESTS' => 'BCREATED',
        'BCHATSUMMARIES' => 'BUPDATED',
        'BWIDGET_SESSIONS' => 'BCREATED',
    ];

    /**
     * A digest stays while its message exists, which old releases took out of
     * its chat instead of deleting it. The row is how the digest run knows that
     * it had this message; without it, the message would be digested once more.
     */
    private const ITS_MESSAGE_IS_GONE = ' AND NOT EXISTS (SELECT 1 FROM BMESSAGES o WHERE o.BID = t.BMESSAGEID)';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param key-of<self::TABLES> $table
     */
    public function count(string $table, int $writtenBefore): int
    {
        return (int) $this->select('COUNT(*)', $table, $writtenBefore)->fetchOne();
    }

    /**
     * The chats that are gone and left something, from the lowest number on.
     *
     * @param key-of<self::TABLES> $table
     * @param int                  $limit how many rows; the last chat is not cut in two
     *
     * @return array<int, int> how many rows name it, by chat
     */
    public function byChat(string $table, int $writtenBefore, int $limit): array
    {
        $found = [];
        $rows = 0;
        foreach ($this->select('t.BCHATID, COUNT(*)', $table, $writtenBefore, ' GROUP BY t.BCHATID ORDER BY t.BCHATID LIMIT '.max(1, $limit))->fetchAllKeyValue() as $chatId => $count) {
            if ($rows >= $limit) {
                break;
            }
            $found[(int) $chatId] = (int) $count;
            $rows += (int) $count;
        }

        return $found;
    }

    /**
     * @param list<int> $chatIds
     *
     * @return list<int> those of them that neither exist nor are named by a message
     */
    public function stillGone(array $chatIds): array
    {
        $there = $this->connection->executeQuery(
            'SELECT BID FROM BCHATS WHERE BID IN (:chats) UNION SELECT BCHATID FROM BMESSAGES WHERE BCHATID IN (:chats)',
            ['chats' => $chatIds],
            ['chats' => ArrayParameterType::INTEGER],
        )->fetchFirstColumn();

        return array_values(array_diff($chatIds, array_map(intval(...), $there)));
    }

    /**
     * Those with a title first. While Qdrant is away, the ones without stay,
     * and would take the place of the others every night.
     *
     * @return array<int, int> whose they are, by digest id
     */
    public function digests(int $writtenBefore, int $limit): array
    {
        return $this->owners($writtenBefore, " ORDER BY t.BTITLE = '', t.BID LIMIT ".max(1, $limit));
    }

    /**
     * @param list<int> $digestIds
     *
     * @return array<int, int> those of them that are still left over: whose they are, by digest id
     */
    public function digestsStillLeft(array $digestIds, int $writtenBefore): array
    {
        return $this->owners($writtenBefore, ' AND t.BID IN (:ids)', ['ids' => $digestIds]);
    }

    /**
     * @param array<string, int|list<int>> $parameters
     *
     * @return array<int, int>
     */
    private function owners(int $writtenBefore, string $which, array $parameters = []): array
    {
        /** @var array<int, int> $owners */
        $owners = $this->select('t.BID, t.BUSERID', 'BMESSAGEDIGESTS', $writtenBefore, $which, $parameters)->fetchAllKeyValue();

        return array_map(intval(...), $owners);
    }

    /**
     * @param key-of<self::TABLES>         $table
     * @param array<string, int|list<int>> $parameters
     */
    private function select(string $what, string $table, int $writtenBefore, string $which = '', array $parameters = []): Result
    {
        $parameters['writtenBefore'] = $writtenBefore;

        return $this->connection->executeQuery(
            'SELECT '.$what.' FROM '.$table.' t WHERE t.BCHATID > 0 AND t.BCHATID < (SELECT MAX(h.BID) FROM BCHATS h) AND t.'.self::TABLES[$table].' < :writtenBefore'
            .' AND NOT EXISTS (SELECT 1 FROM BCHATS c WHERE c.BID = t.BCHATID)'
            .' AND NOT EXISTS (SELECT 1 FROM BMESSAGES m WHERE m.BCHATID = t.BCHATID)'
            .('BMESSAGEDIGESTS' === $table ? self::ITS_MESSAGE_IS_GONE : '').$which,
            $parameters,
            array_map(static fn (int|array $value): ParameterType|ArrayParameterType => \is_array($value) ? ArrayParameterType::INTEGER : ParameterType::INTEGER, $parameters),
        );
    }
}
