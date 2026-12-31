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

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param key-of<self::TABLES> $table
     */
    public function count(string $table, int $writtenBefore): int
    {
        return (int) $this->select('COUNT(*)', $table, 0, $writtenBefore)->fetchOne();
    }

    /**
     * The chats that are gone and left something, from the lowest number on.
     *
     * @param key-of<self::TABLES> $table
     *
     * @return array<int, int> how many rows name it, by chat
     */
    public function byChat(string $table, int $afterChat, int $writtenBefore, int $limit): array
    {
        /** @var array<int, int> $rows */
        $rows = $this->select('t.BCHATID, COUNT(*)', $table, $afterChat, $writtenBefore, ' GROUP BY t.BCHATID ORDER BY t.BCHATID LIMIT '.max(1, $limit))->fetchAllKeyValue();

        return array_map(intval(...), $rows);
    }

    /**
     * How many rows name one of these chats.
     *
     * @param key-of<self::TABLES> $table
     * @param list<int>            $chatIds
     */
    public function naming(string $table, array $chatIds): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE BCHATID IN (:chats)', ['chats' => $chatIds], ['chats' => ArrayParameterType::INTEGER]);
    }

    /**
     * @param key-of<self::TABLES> $table
     */
    private function select(string $what, string $table, int $afterChat, int $writtenBefore, string $rest = ''): Result
    {
        return $this->connection->executeQuery(
            'SELECT '.$what.' FROM '.$table.' t WHERE t.BCHATID > :afterChat AND t.BCHATID < (SELECT MAX(h.BID) FROM BCHATS h) AND t.'.self::TABLES[$table].' < :writtenBefore'
            .' AND NOT EXISTS (SELECT 1 FROM BCHATS c WHERE c.BID = t.BCHATID)'
            .' AND NOT EXISTS (SELECT 1 FROM BMESSAGES m WHERE m.BCHATID = t.BCHATID)'.$rest,
            ['afterChat' => max(0, $afterChat), 'writtenBefore' => $writtenBefore],
            ['afterChat' => ParameterType::INTEGER, 'writtenBefore' => ParameterType::INTEGER],
        );
    }
}
