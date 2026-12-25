<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelRetirementSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20260820120000;
use DoctrineMigrations\Version20261224110000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the return of the two xAI speech rows against the test database
 * (#4078). Each case writes the rows as the retirement of 2026-08-20 left
 * them, runs the real migration, and reads the rows back, inside a
 * rolled-back transaction.
 *
 * The migration must reach the retired rows wherever they sit and nothing
 * else: switching on a row that holds another model, or one that was retired
 * for another reason, would offer a model the install cannot serve.
 *
 * The last cases are the upgrade in one step from a release before
 * 2026-08-20: the August migration is replayed on a database the retirement
 * seeder has never written to, without a seed in between.
 */
final class Version20261224110000Test extends KernelTestCase
{
    private const TTS_BID = 320;
    private const STT_BID = 321;

    /** An id no catalog entry has, for a row an install holds elsewhere. */
    private const OTHER_BID = 990320;

    private const RETIRED_ON = '2026-08-20';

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

    /**
     * @return iterable<string, array{0: int, 1: string, 2: string}>
     */
    public static function retiredSpeechRows(): iterable
    {
        yield 'Grok TTS' => [self::TTS_BID, 'text2sound', 'grok-tts'];
        yield 'Grok STT' => [self::STT_BID, 'sound2text', 'grok-stt'];
    }

    #[DataProvider('retiredSpeechRows')]
    public function testARowRetiredOn20260820IsActiveAndSelectableAfterwards(int $bid, string $tag, string $providerId): void
    {
        $this->givenRow($bid, $tag, $providerId, self::RETIRED_ON);

        $this->runMigration();

        self::assertSame(
            ['BACTIVE' => 1, 'BSELECTABLE' => 1, 'BISDEFAULT' => 0, 'BRETIREDON' => null],
            $this->readRow($bid),
        );
    }

    /**
     * The catalog of this release no longer records the retirement, so the
     * seed that follows the migrations leaves the row as the migration wrote
     * it. With the entries still in ModelCatalog::RETIREMENTS the seeder
     * would stamp the row again on every start.
     */
    #[DataProvider('retiredSpeechRows')]
    public function testTheRetirementSeederLeavesTheRowOnAfterwards(int $bid, string $tag, string $providerId): void
    {
        $this->givenRow($bid, $tag, $providerId, self::RETIRED_ON);

        $this->runMigration();
        new ModelRetirementSeeder($this->connection, new NullLogger())->seed();

        self::assertFalse(ModelCatalog::isRetired($bid));
        self::assertSame(
            ['BACTIVE' => 1, 'BSELECTABLE' => 1, 'BISDEFAULT' => 0, 'BRETIREDON' => null],
            $this->readRow($bid),
        );
    }

    /**
     * The BPROVID guard: the retirement seeder skips a row whose id holds
     * another model, and so does its way back.
     */
    public function testARowWhoseIdHoldsAnotherModelIsNotTouched(): void
    {
        $this->givenRow(self::STT_BID, 'sound2text', 'some-other-upstream-model', self::RETIRED_ON);

        $this->runMigration();

        self::assertSame(
            ['BACTIVE' => 0, 'BSELECTABLE' => 0, 'BISDEFAULT' => 0, 'BRETIREDON' => self::RETIRED_ON],
            $this->readRow(self::STT_BID),
        );
    }

    /**
     * Provider ids differ by case for some providers, and the column's
     * collation would call `Grok-TTS` the same text.
     */
    public function testAProviderIdThatDiffersByCaseIsAnotherModel(): void
    {
        $this->givenRow(self::TTS_BID, 'text2sound', 'Grok-TTS', self::RETIRED_ON);

        $this->runMigration();

        self::assertSame(self::RETIRED_ON, $this->readRow(self::TTS_BID)['BRETIREDON']);
        self::assertSame(0, $this->readRow(self::TTS_BID)['BACTIVE']);
    }

    /**
     * Only the retirement of 2026-08-20 is taken back. A row that carries
     * another date was retired by another record, for another reason.
     */
    public function testARowRetiredOnAnotherDateStaysRetired(): void
    {
        $this->givenRow(self::TTS_BID, 'text2sound', 'grok-tts', '2026-11-27');

        $this->runMigration();

        self::assertSame(
            ['BACTIVE' => 0, 'BSELECTABLE' => 0, 'BISDEFAULT' => 0, 'BRETIREDON' => '2026-11-27'],
            $this->readRow(self::TTS_BID),
        );
    }

    /**
     * The same endpoint under another capability is another row of the
     * catalog, or none of it.
     */
    public function testARowOfAnotherCapabilityIsNotTouched(): void
    {
        $this->givenRow(self::TTS_BID, 'chat', 'grok-tts', self::RETIRED_ON);

        $this->runMigration();

        self::assertSame(0, $this->readRow(self::TTS_BID)['BACTIVE']);
        self::assertSame(self::RETIRED_ON, $this->readRow(self::TTS_BID)['BRETIREDON']);
    }

    /**
     * An install may hold the row under another id than the catalog's
     * (#3745): the row is found by what it is.
     */
    public function testTheRowIsFoundUnderAnotherId(): void
    {
        $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = :id', ['id' => self::OTHER_BID]);
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BPROVID = 'held-by-another-model' WHERE BID = :id",
            ['id' => self::TTS_BID],
        );
        $this->givenRow(self::OTHER_BID, 'text2sound', 'grok-tts', self::RETIRED_ON);

        $this->runMigration();

        self::assertSame(
            ['BACTIVE' => 1, 'BSELECTABLE' => 1, 'BISDEFAULT' => 0, 'BRETIREDON' => null],
            $this->readRow(self::OTHER_BID),
        );
    }

    /**
     * A health record of a retired row can only repeat the 404 that retired
     * it, and it would keep the row offline after its return. The record of
     * a row the migration leaves alone stays.
     */
    public function testTheHealthRecordOfARestoredRowIsDeleted(): void
    {
        $this->givenRow(self::TTS_BID, 'text2sound', 'grok-tts', self::RETIRED_ON);
        $this->givenRow(self::STT_BID, 'sound2text', 'some-other-upstream-model', self::RETIRED_ON);
        $this->givenOfflineHealthRecord(self::TTS_BID);
        $this->givenOfflineHealthRecord(self::STT_BID);

        $this->runMigration();

        self::assertFalse($this->hasHealthRecord(self::TTS_BID));
        self::assertTrue($this->hasHealthRecord(self::STT_BID));
    }

    /**
     * Migrations run on every node. A second run finds no retirement of
     * 2026-08-20 any more, so a row an administrator switched off after the
     * first run stays off, and a health record written since stays.
     */
    public function testASecondRunWritesNothing(): void
    {
        $this->givenRow(self::STT_BID, 'sound2text', 'grok-stt', self::RETIRED_ON);

        $this->runMigration();
        $this->connection->executeStatement(
            'UPDATE BMODELS SET BACTIVE = 0, BSELECTABLE = 0 WHERE BID = :id',
            ['id' => self::STT_BID],
        );
        $this->givenOfflineHealthRecord(self::STT_BID);
        $this->runMigration();

        self::assertSame(
            ['BACTIVE' => 0, 'BSELECTABLE' => 0, 'BISDEFAULT' => 0, 'BRETIREDON' => null],
            $this->readRow(self::STT_BID),
        );
        self::assertTrue($this->hasHealthRecord(self::STT_BID));
    }

    /**
     * Upgraded in one step from before 2026-08-20: the August migration
     * switches the row off, no seed stamps a date, and this release's catalog
     * no longer records the retirement. Without its own rule the row would
     * stay off for good.
     */
    #[DataProvider('retiredSpeechRows')]
    public function testARowTheAugustMigrationSwitchedOffIsBackWhenNoSeedRanInBetween(int $bid, string $tag, string $providerId): void
    {
        $this->givenADatabaseTheRetirementSeederNeverWroteTo();
        $this->givenRowFromBeforeAugust($bid, $tag, $providerId);
        $this->givenOfflineHealthRecord($bid);

        $this->replayTheAugustMigration();
        self::assertSame(
            ['BACTIVE' => 0, 'BSELECTABLE' => 0, 'BISDEFAULT' => 0, 'BRETIREDON' => null],
            $this->readRow($bid),
        );
        $this->runMigration();
        new ModelRetirementSeeder($this->connection, new NullLogger())->seed();

        self::assertSame(
            ['BACTIVE' => 1, 'BSELECTABLE' => 1, 'BISDEFAULT' => 0, 'BRETIREDON' => null],
            $this->readRow($bid),
        );
        self::assertFalse($this->hasHealthRecord($bid));
    }

    /** The two dates Version20260923190000 writes itself are on such a database too. */
    public function testTheDatesTheSeptemberMigrationWritesDoNotCountAsASeed(): void
    {
        $this->givenADatabaseTheRetirementSeederNeverWroteTo();
        $this->connection->executeStatement("UPDATE BMODELS SET BRETIREDON = '2026-06-25' WHERE BID IN (190, 228)");
        $this->givenRowFromBeforeAugust(self::TTS_BID, 'text2sound', 'grok-tts');

        $this->replayTheAugustMigration();
        $this->runMigration();

        self::assertSame(1, $this->readRow(self::TTS_BID)['BACTIVE']);
        self::assertSame(1, $this->readRow(self::TTS_BID)['BSELECTABLE']);
    }

    /**
     * On a database the seeder has written to, a row without a date that is
     * off was switched off by an administrator: the seeder would have dated
     * a retired one.
     */
    public function testARowAnAdministratorSwitchedOffStaysOffWhereTheSeederHasRun(): void
    {
        self::assertNotFalse(
            $this->connection->fetchOne('SELECT 1 FROM BMODELS WHERE BRETIREDON IS NOT NULL AND BID NOT IN (190, 228, 320, 321) LIMIT 1'),
            'the test database is seeded: its retired rows carry their dates',
        );
        $this->givenRowFromBeforeAugust(self::TTS_BID, 'text2sound', 'grok-tts');
        $this->connection->executeStatement('UPDATE BMODELS SET BACTIVE = 0, BSELECTABLE = 0 WHERE BID = :id', ['id' => self::TTS_BID]);
        $this->givenOfflineHealthRecord(self::TTS_BID);

        $this->runMigration();

        self::assertSame(
            ['BACTIVE' => 0, 'BSELECTABLE' => 0, 'BISDEFAULT' => 0, 'BRETIREDON' => null],
            $this->readRow(self::TTS_BID),
        );
        self::assertTrue($this->hasHealthRecord(self::TTS_BID));
    }

    /**
     * What the August migration did not write is not taken back, also on a
     * database without a seed: a row that is only hidden or only switched
     * off, a row an administrator added for the same endpoint, and a row
     * whose id holds another model.
     *
     * @param array{BACTIVE: int, BSELECTABLE: int} $flags
     */
    #[DataProvider('rowsTheAugustMigrationDidNotWrite')]
    public function testARowTheAugustMigrationDidNotWriteIsNotTouched(int $bid, string $providerId, array $flags): void
    {
        $this->givenADatabaseTheRetirementSeederNeverWroteTo();
        if (self::OTHER_BID === $bid) {
            $this->connection->executeStatement('DELETE FROM BMODELS WHERE BID = :id', ['id' => $bid]);
        }
        $this->givenRowFromBeforeAugust($bid, 'text2sound', $providerId);
        $this->connection->executeStatement(
            'UPDATE BMODELS SET BACTIVE = :active, BSELECTABLE = :selectable WHERE BID = :id',
            ['active' => $flags['BACTIVE'], 'selectable' => $flags['BSELECTABLE'], 'id' => $bid],
        );

        $this->runMigration();

        self::assertSame($flags + ['BISDEFAULT' => 0, 'BRETIREDON' => null], $this->readRow($bid));
    }

    /**
     * @return iterable<string, array{0: int, 1: string, 2: array{BACTIVE: int, BSELECTABLE: int}}>
     */
    public static function rowsTheAugustMigrationDidNotWrite(): iterable
    {
        yield 'hidden from the pickers, still active' => [self::TTS_BID, 'grok-tts', ['BACTIVE' => 1, 'BSELECTABLE' => 0]];
        yield 'switched off, still selectable' => [self::TTS_BID, 'grok-tts', ['BACTIVE' => 0, 'BSELECTABLE' => 1]];
        yield 'a row an administrator added for the same endpoint' => [self::OTHER_BID, 'grok-tts', ['BACTIVE' => 0, 'BSELECTABLE' => 0]];
        yield 'the id holds another model' => [self::TTS_BID, 'some-other-upstream-model', ['BACTIVE' => 0, 'BSELECTABLE' => 0]];
    }

    /**
     * The row as ModelRetirementSeeder left it: off, not selectable, no
     * default, the retirement date stamped.
     */
    private function givenRow(int $bid, string $tag, string $providerId, string $retiredOn): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BISDEFAULT, BSHOWWHENFREE, BJSON, BRETIREDON)
                VALUES (:id, 'xAI', 'migration fixture', :tag, 0, 0, :providerId, 0.10, 'perhour', 0, '-', 9, 1, 0, 0, '{}', :retiredOn)
                ON DUPLICATE KEY UPDATE BSERVICE = 'xAI', BTAG = VALUES(BTAG), BPROVID = VALUES(BPROVID),
                    BACTIVE = 0, BSELECTABLE = 0, BISDEFAULT = 0, BRETIREDON = VALUES(BRETIREDON), BSUCCESSORID = NULL
                SQL,
            ['id' => $bid, 'tag' => $tag, 'providerId' => $providerId, 'retiredOn' => $retiredOn],
        );
    }

    /** The row as a seed before 2026-08-20 wrote it: on, selectable, and without a retirement date. */
    private function givenRowFromBeforeAugust(int $bid, string $tag, string $providerId): void
    {
        $this->givenRow($bid, $tag, $providerId, self::RETIRED_ON);
        $this->connection->executeStatement(
            'UPDATE BMODELS SET BACTIVE = 1, BSELECTABLE = 1, BRETIREDON = NULL WHERE BID = :id',
            ['id' => $bid],
        );
    }

    /**
     * Version20260820150000 adds BRETIREDON empty, and only the retirement
     * seeder fills it. Before its first run no row carries a date.
     */
    private function givenADatabaseTheRetirementSeederNeverWroteTo(): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET BRETIREDON = NULL WHERE BRETIREDON IS NOT NULL');
    }

    private function replayTheAugustMigration(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20260820120000.php';
        $august = new Version20260820120000($this->connection, new NullLogger());
        $august->up(new Schema());

        foreach ($august->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function givenOfflineHealthRecord(int $bid): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO BMODELHEALTH (BMODELID, BSTATE, BSOURCE, BKIND, BMESSAGE)
                VALUES (:id, 'offline', 'probe', 'permanent', 'The provider no longer serves this model.')
                ON DUPLICATE KEY UPDATE BSTATE = 'offline', BSOURCE = 'probe', BKIND = 'permanent'
                SQL,
            ['id' => $bid],
        );
    }

    private function hasHealthRecord(int $bid): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM BMODELHEALTH WHERE BMODELID = :id', ['id' => $bid]);
    }

    /**
     * @return array{BACTIVE: int, BSELECTABLE: int, BISDEFAULT: int, BRETIREDON: string|null}
     */
    private function readRow(int $bid): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BACTIVE, BSELECTABLE, BISDEFAULT, BRETIREDON FROM BMODELS WHERE BID = :id',
            ['id' => $bid],
        );
        self::assertIsArray($row, "BMODELS row {$bid} is missing.");

        return [
            'BACTIVE' => (int) $row['BACTIVE'],
            'BSELECTABLE' => (int) $row['BSELECTABLE'],
            'BISDEFAULT' => (int) $row['BISDEFAULT'],
            'BRETIREDON' => null === $row['BRETIREDON'] ? null : (string) $row['BRETIREDON'],
        ];
    }

    private function runMigration(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes(),
            );
        }
    }

    /**
     * migrations/ is outside the composer autoload map — Doctrine discovers
     * these files by path at runtime, so the test has to load it itself.
     */
    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261224110000.php';

        return new Version20261224110000($this->connection, new NullLogger());
    }
}
