<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelRetirementSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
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
