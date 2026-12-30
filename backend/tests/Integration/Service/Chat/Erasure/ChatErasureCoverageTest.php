<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every table of the database says what happens to it when a chat is deleted.
 * A table that nobody thought of would keep the text of deleted chats, and
 * nothing else would tell.
 */
final class ChatErasureCoverageTest extends KernelTestCase
{
    /** Columns that name a chat, a message or a run. A table without a foreign key says it only this way. */
    private const NAMES_A_CHAT = '/^B(CHAT|MESSAGE|RUN)ID$/i';

    public function testEveryTableSaysWhatHappensToItWhenAChatIsDeleted(): void
    {
        $listed = [...ChatTables::covered(static::getContainer()), ...array_keys(ChatTables::KEPT), ...ChatTables::UNRELATED, ...array_keys(ChatTables::OPEN)];
        $tables = $this->tables();

        self::assertSame([], array_values(array_diff($tables, $listed)), <<<'TEXT'
            Nobody has said what happens to this table when a chat is deleted. Look at what is written into it:
            - Text of a chat, or a row that is of no use without the chat: delete it (or empty the text) in an eraser in
              src/Service/Chat/Erasure/ and name the table in that eraser's covers().
            - It takes something from a chat or names one, and has to stay: add it to ChatTables::KEPT with the reason.
            - Neither: add it to ChatTables::UNRELATED.
            TEXT);
        self::assertSame([], array_values(array_diff($listed, $tables)), 'These tables are gone. Take them off the list, or out of the covers() that names them.');
        self::assertSame([], array_keys(array_filter(array_count_values($listed), static fn (int $times): bool => $times > 1)), 'A table is on one list only.');
    }

    /** A column that is added later can turn a table that had nothing to do with chats into one that has. */
    public function testATableThatNamesAChatIsNotCalledUnrelated(): void
    {
        $naming = [];
        foreach ($this->connection()->fetchAllNumeric('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as [$table, $column]) {
            if (1 === preg_match(self::NAMES_A_CHAT, (string) $column) && \in_array($table, ChatTables::UNRELATED, true)) {
                $naming[] = $table.'.'.$column;
            }
        }

        self::assertSame([], $naming, 'This column names a chat, a message or a run. Decide whether the row goes with the chat (an eraser) or stays (ChatTables::KEPT, with the reason).');
    }

    /** One place deletes chats, so no path can forget what belongs to them. */
    public function testChatsAreDeletedInOnePlaceOnly(): void
    {
        $root = static::getContainer()->getParameter('kernel.project_dir').'/src';
        $places = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' === $file->getExtension()
                && 1 === preg_match('/->remove\(\$\w*chat\)|DELETE (\w+ )?FROM BCHATS\b|->delete\(Chat::class/i', (string) file_get_contents($file->getPathname()))) {
                $places[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }

        self::assertSame(['Repository/ChatRepository.php'], $places, 'Delete a chat through ChatDeletionService, or through ChatEraser inside a transaction of your own.');
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        /** @var list<string> $tables */
        $tables = $this->connection()->fetchFirstColumn("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME");

        return $tables;
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
