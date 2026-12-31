<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261230120000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the migration against the test database, inside a transaction that is
 * rolled back: files a watch marked as done without reading them wait again,
 * and every other file stays as it is.
 */
final class Version20261230120000Test extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOnlyFilesNobodyReadWaitAgain(): void
    {
        $watch = $this->watch('searchable', 6);
        $unread = $this->item($watch, 'unread', $this->file());
        $olderVersion = $this->item($watch, 'twice', $this->file('v2'), 'v1');
        $newestVersion = $this->item($watch, 'twice', $this->file('v2'), 'v2');
        $read = $this->item($watch, 'read', $this->file(text: 'The contract runs until March.', vectors: 'vectorized'));
        $empty = $this->item($watch, 'empty', $this->file(vectors: 'failed'), state: 'failed');
        $replaced = $this->item($watch, 'replaced', $this->file('by-hand'));
        $task = $this->watch('task', 1);
        $copy = $this->item($task, 'copy', $this->file(vectors: 'none'));

        $this->runMigration();
        $this->runMigration();

        self::assertSame(['waiting', 'waiting'], [$this->stateOf($unread), $this->stateOf($newestVersion)]);
        self::assertSame(['done', 'done', 'failed', 'done', 'done'], array_map($this->stateOf(...), [$olderVersion, $read, $empty, $replaced, $copy]));
        self::assertSame([4, 1], [$this->doneOf($watch), $this->doneOf($task)], 'A file that waits again still counts as done, or it was taken off twice.');
    }

    /** Two watches had stored one cloud file twice. The next version goes into the newest one. */
    public function testTwoWatchesOfOneCloudFileWaitForItsNewestFile(): void
    {
        $first = $this->watch('searchable', 1);
        $second = $this->watch('searchable', 1);
        $cloudFile = ['BSOURCE' => 'nextcloud', 'BSOURCEID' => 'doc-1', 'BSOURCEINSTANCE' => 'pi_1'];
        $older = $this->file(of: $cloudFile);
        $newest = $this->file(of: $cloudFile);
        $this->file(vectors: 'none', of: $cloudFile + ['BEPHEMERAL' => 1]);
        $this->file(of: ['BSOURCEINSTANCE' => 'pi_2'] + $cloudFile);
        $items = [$this->item($first, 'doc-1', $older), $this->item($second, 'doc-1', $newest)];

        $this->runMigration();

        self::assertSame(['waiting', 'waiting'], array_map($this->stateOf(...), $items));
        self::assertSame([$newest, $newest], array_map(fn (int $item): int => (int) $this->connection->fetchOne('SELECT BFILEID FROM BCLOUDWATCHITEMS WHERE BID = ?', [$item]), $items));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BFILES WHERE BID = ?', [$older]), 'A chat may use the older file.');
    }

    public function testAWatchWithoutCountsStaysWithoutThem(): void
    {
        $watch = $this->watch('searchable', null);
        $unread = $this->item($watch, 'unread', $this->file());

        $this->runMigration();

        self::assertSame('waiting', $this->stateOf($unread));
        self::assertNull($this->connection->fetchOne('SELECT BCOUNTS FROM BCLOUDWATCHES WHERE BID = ?', [$watch]));
    }

    private function watch(string $action, ?int $done): int
    {
        $this->connection->insert('BCLOUDWATCHES', [
            'BOWNERID' => 1,
            'BTARGETID' => 'folder-'.bin2hex(random_bytes(4)),
            'BTARGETKIND' => 'folder',
            'BACTION' => $action,
            'BSTATE' => 'active',
            'BCOUNTS' => null === $done ? null : json_encode(['searchable' => 0, 'done' => $done, 'failed' => 0, 'waiting' => 0], JSON_THROW_ON_ERROR),
            'BCREATED' => 1000,
            'BUPDATED' => 1000,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /** @param array<string, string|int> $of the cloud file it is */
    private function file(string $version = 'v1', string $text = '', string $vectors = 'pending', array $of = []): int
    {
        $this->connection->insert('BFILES', $of + [
            'BUSERID' => 1,
            'BFILEPATH' => '1/notes.txt',
            'BFILETYPE' => 'txt',
            'BFILENAME' => 'notes.txt',
            'BFILESIZE' => 30,
            'BFILEMIME' => 'text/plain',
            'BFILETEXT' => $text,
            'BSOURCEETAG' => $version,
            'BVECTORSTATE' => $vectors,
            'BCREATEDAT' => 1000,
            'BUPDATEDAT' => 1000,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function item(int $watch, string $source, int $file, string $version = 'v1', string $state = 'done'): int
    {
        $this->connection->insert('BCLOUDWATCHITEMS', [
            'BWATCHID' => $watch,
            'BSOURCEID' => $source,
            'BVERSION' => $version,
            'BSTATE' => $state,
            'BFILEID' => $file,
            'BCREATED' => 1000,
            'BUPDATED' => 1000,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function stateOf(int $item): string
    {
        return (string) $this->connection->fetchOne('SELECT BSTATE FROM BCLOUDWATCHITEMS WHERE BID = ?', [$item]);
    }

    private function doneOf(int $watch): int
    {
        return (int) $this->connection->fetchOne("SELECT JSON_VALUE(BCOUNTS, '$.done') FROM BCLOUDWATCHES WHERE BID = ?", [$watch]);
    }

    /** migrations/ is outside the autoload map, so the test loads the file itself. */
    private function runMigration(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261230120000.php';
        $migration = new Version20261230120000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }
}
