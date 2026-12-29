<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\TransactionIsolationLevel;

/**
 * For a transaction that writes into many tables while others use them.
 *
 * MariaDB's default, REPEATABLE READ, freezes what a transaction sees at its
 * first query. A DELETE or UPDATE that then looks at a row somebody else has
 * changed since is refused with "Record has changed since last read" (1020),
 * also when the row does not match: without a fitting index, or in a small
 * table, the statement looks at every row. In READ COMMITTED each statement
 * sees what is committed when it starts, so other people's writes are no
 * reason to fail.
 */
final class ReadCommitted
{
    /**
     * The level counts from the next transaction on, so $work has to begin
     * its own. Inside one that is already open nothing changes; whoever
     * opens it has to come through here.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public static function during(Connection $connection, \Closure $work): mixed
    {
        $before = $connection->getTransactionIsolation();
        if (TransactionIsolationLevel::READ_COMMITTED === $before) {
            return $work();
        }

        try {
            // Inside the try: DBAL notes the level before it asks the server, also when the server is gone.
            $connection->setTransactionIsolation(TransactionIsolationLevel::READ_COMMITTED);

            return $work();
        } finally {
            self::restore($connection, $before);
        }
    }

    /** The connection serves the next request too, so it must not keep the level. */
    private static function restore(Connection $connection, TransactionIsolationLevel $level): void
    {
        try {
            $connection->setTransactionIsolation($level);
        } catch (DbalException) {
            // The server is gone. What $work did or threw counts, and a new connection starts with the default.
            $connection->close();
        }
    }
}
