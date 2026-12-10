<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261210143000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the Gemini 3.5 Transcribe correction against the test database.
 * Each case seeds the row the way it existed before the correction, inside a
 * rolled-back transaction, then applies the edit an operator might have made.
 *
 * The cases hold their own copy of the row this migration authored, so a later
 * edit of the catalog row leaves them green.
 */
final class Version20261210143000Test extends KernelTestCase
{
    private const BID = 360;

    /** The row before the correction: the audio rate, nothing for the transcript. */
    private const PREVIOUS_PRICE_IN = 0.003;
    private const PREVIOUS_PRICE_OUT = 0.0;
    private const PREVIOUS_OUT_UNIT = '-';
    private const PREVIOUS_DESCRIPTION = 'Google Gemini 3.5 Transcribe - speech-to-text. ~$0.003/min of audio.';

    /** The catalog row as it was authored with this migration on 2026-12-10. */
    private const MIGRATION_ERA_ROW = [
        'id' => self::BID,
        'service' => 'Google',
        'name' => 'Gemini 3.5 Transcribe',
        'tag' => 'sound2text',
        'selectable' => 1,
        'active' => 1,
        'providerId' => 'gemini-3.5-transcribe',
        'priceIn' => 0.003,
        'inUnit' => 'permin',
        'priceOut' => 0.002,
        'outUnit' => 'permin',
        'quality' => 9,
        'rating' => 1,
        'json' => [
            'description' => 'Google Gemini 3.5 Transcribe - speech-to-text. ~$0.005/min of audio.',
            'pricing_mode' => 'per_second',
            'params' => ['model' => 'gemini-3.5-transcribe'],
            'features' => [],
        ],
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id', ['id' => self::BID]);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testItAuthorsTheRateWithTheFingerprintTheSeederExpects(): void
    {
        $this->givenPreviousRow();

        $this->runMigration();

        $this->assertCorrected();
        self::assertSame([], $this->openIntervals());
    }

    /**
     * Google charges $0.003 for the audio of a minute and $0.002 for its
     * transcript. Before the correction the same minute cost $0.003.
     */
    public function testAMinuteOfAudioIsBilledWithItsTranscript(): void
    {
        $this->givenPreviousRow();

        $this->runMigration();

        $this->assertAMinuteCostsHalfACent('model');
    }

    /**
     * The corrected row stays under catalog management: after a seed it is the
     * catalog's row and carries the catalog's fingerprint. A row the migration
     * froze would be preserved with a fingerprint that matches neither.
     */
    public function testTheSeederKeepsManagingACorrectedRow(): void
    {
        $this->givenPreviousRow();
        $this->runMigration();

        self::getContainer()->get(ModelSeeder::class)->seed();

        $this->assertRowIs($this->catalogRow());
    }

    /**
     * A matching fingerprint alone does not make a row the previous one. A row
     * seeded at another rate is not this migration's to correct.
     */
    public function testARowSeededAtAnotherRateIsLeftAlone(): void
    {
        $other = $this->previousRow();
        $other['priceIn'] = 0.004;
        ModelCatalog::upsert($this->connection, $other);
        $before = $this->fetchRow();

        $this->runMigration();

        self::assertSame($before, $this->fetchRow());
    }

    public function testANonPriceAdminEditKeepsTheWholeRow(): void
    {
        $this->givenPreviousRow();
        $this->connection->executeStatement("UPDATE BMODELS SET BNAME = 'Our Transcribe' WHERE BID = :id", ['id' => self::BID]);

        $this->runMigration();

        $row = $this->fetchRow();
        self::assertSame('Our Transcribe', $row['BNAME']);
        self::assertEqualsWithDelta(self::PREVIOUS_PRICE_OUT, (float) $row['BPRICEOUT'], 1e-9);
        self::assertSame(self::PREVIOUS_OUT_UNIT, $row['BOUTUNIT']);
    }

    public function testAnOperatorPriceIsKept(): void
    {
        $this->givenPreviousRow();
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEIN = 0.004 WHERE BID = :id', ['id' => self::BID]);

        $this->runMigration();

        $row = $this->fetchRow();
        self::assertEqualsWithDelta(0.004, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(self::PREVIOUS_PRICE_OUT, (float) $row['BPRICEOUT'], 1e-9);
    }

    public function testALegacyRowThatMatchesThePreviousSnapshotIsCorrected(): void
    {
        $this->givenPreviousRow();
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BJSON = JSON_REMOVE(BJSON, '$.__catalog_fingerprint') WHERE BID = :id",
            ['id' => self::BID],
        );

        $this->runMigration();

        $this->assertCorrected();
    }

    public function testALegacyRowAnOperatorEditedIsKept(): void
    {
        $this->givenPreviousRow();
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BJSON = JSON_SET(JSON_REMOVE(BJSON, '$.__catalog_fingerprint'), '$.description', 'Our speech model') WHERE BID = :id",
            ['id' => self::BID],
        );

        $this->runMigration();

        $row = $this->fetchRow();
        self::assertEqualsWithDelta(self::PREVIOUS_PRICE_OUT, (float) $row['BPRICEOUT'], 1e-9);
        self::assertSame('Our speech model', $this->decodeJson($row)['description']);
    }

    public function testVisibilityFlagsSurviveTheCorrection(): void
    {
        $this->givenPreviousRow();
        $this->connection->executeStatement('UPDATE BMODELS SET BSELECTABLE = 0, BACTIVE = 0 WHERE BID = :id', ['id' => self::BID]);

        $this->runMigration();

        $row = $this->fetchRow();
        self::assertSame(0, (int) $row['BSELECTABLE']);
        self::assertSame(0, (int) $row['BACTIVE']);
        self::assertEqualsWithDelta(0.002, (float) $row['BPRICEOUT'], 1e-9);
    }

    /**
     * An install that skipped releases still has the text of an older catalog
     * version, with the fingerprint of that seed. The seeder would apply the
     * catalog to it, so the migration does as well.
     */
    public function testARowSeededByAnOlderCatalogVersionIsCorrected(): void
    {
        $older = $this->previousRow();
        $older['json']['description'] = 'Description of an earlier catalog version';
        ModelCatalog::upsert($this->connection, $older);

        $this->runMigration();

        $this->assertCorrected();
    }

    /**
     * A price set in the admin form: the price column, the `priceKnown` mark
     * the form adds to the row and an open admin interval. Neither the
     * migration nor the seed that follows it may take the price back.
     */
    public function testAPriceSetInTheAdminFormSurvivesTheMigrationAndTheSeed(): void
    {
        $this->givenPreviousRow();
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BPRICEIN = 0.004, BJSON = JSON_SET(BJSON, '$.meta', JSON_OBJECT('import', JSON_OBJECT('priceKnown', TRUE))) WHERE BID = :id",
            ['id' => self::BID],
        );
        $this->givenInterval('admin', 0.004, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-12-01 00:00:00');
        $edited = $this->fetchRow();

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($edited, $this->fetchRow());
        $open = $this->openIntervals();
        self::assertCount(1, $open);
        self::assertSame('admin', $open[0]['BSOURCE']);
        self::assertEqualsWithDelta(0.004, (float) $open[0]['BPRICEIN'], 1e-9);
    }

    /**
     * The price sync skips this row: LiteLLM lists it per token. Should a
     * sync ever stamp it, the seeder decides about it, not this migration.
     */
    public function testARowAPriceSyncStampedIsLeftToTheSeeder(): void
    {
        $previous = $this->previousRow();
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($previous, $previous));
        $before = $this->fetchRow();

        $this->runMigration();

        self::assertSame($before, $this->fetchRow());
    }

    public function testAnOpenAdminIntervalKeepsTheRowAndItsHistory(): void
    {
        $this->givenPreviousRow();
        $this->givenInterval('admin', self::PREVIOUS_PRICE_IN, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-12-01 00:00:00');

        $this->runMigration();

        self::assertEqualsWithDelta(self::PREVIOUS_PRICE_OUT, (float) $this->fetchRow()['BPRICEOUT'], 1e-9);
        $open = $this->openIntervals();
        self::assertCount(1, $open);
        self::assertSame('admin', $open[0]['BSOURCE']);
    }

    /**
     * Billing reads an open interval before the row, so the row alone would
     * keep billing the audio rate only.
     */
    public function testAnOpenIntervalAtThePreviousRateMovesWithTheRow(): void
    {
        $this->givenPreviousRow();
        $this->givenInterval('litellm', self::PREVIOUS_PRICE_IN, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-10-01 00:00:00', '2026-12-01 00:00:00');
        $this->givenInterval('litellm', self::PREVIOUS_PRICE_IN, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-12-01 00:00:00');

        $this->runMigration();

        $this->assertCorrected();
        $this->assertBillsTheCatalogRateFromHistory();
        $earlier = $this->connection->fetchAssociative(
            "SELECT BPRICEOUT, BOUTUNIT, BVALID_TO FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_FROM = '2026-10-01 00:00:00'",
            ['id' => self::BID],
        );
        self::assertIsArray($earlier);
        self::assertEqualsWithDelta(self::PREVIOUS_PRICE_OUT, (float) $earlier['BPRICEOUT'], 1e-9);
        self::assertSame(self::PREVIOUS_OUT_UNIT, $earlier['BOUTUNIT']);
        self::assertSame('2026-12-01 00:00:00', $earlier['BVALID_TO']);
    }

    /**
     * The row is the one the seeder wrote on the day of the migration, for
     * example after a seed run by hand. Its open interval still follows.
     */
    public function testARowTheSeederAlreadyCorrectedGetsItsHistoryMoved(): void
    {
        ModelCatalog::upsert($this->connection, self::MIGRATION_ERA_ROW);
        $this->givenInterval('litellm', self::PREVIOUS_PRICE_IN, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-12-01 00:00:00');

        $this->runMigration();

        $this->assertBillsTheCatalogRateFromHistory();
    }

    /**
     * The seeder places a catalog model under another id when its own id is
     * taken. A different model at id 360 with the same prices must not turn
     * into Gemini Transcribe.
     */
    public function testAnotherModelThatHoldsTheIdIsLeftAlone(): void
    {
        $other = $this->previousRow();
        $other['service'] = 'Acme';
        $other['name'] = 'Acme Speech';
        $other['providerId'] = 'acme-speech-1';
        ModelCatalog::upsert($this->connection, $other);
        $this->givenInterval('litellm', self::PREVIOUS_PRICE_IN, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-12-01 00:00:00');
        $before = $this->fetchRow();

        $this->runMigration();

        self::assertSame($before, $this->fetchRow());
        $open = $this->openIntervals();
        self::assertCount(1, $open);
        self::assertSame('litellm', $open[0]['BSOURCE']);
    }

    /**
     * The admin form can change a column and leave BJSON as it was. Neither
     * the row nor its history may follow the correction then.
     *
     * @return iterable<string, array{string}>
     */
    public static function editsAfterTheRead(): iterable
    {
        yield 'provider id' => ["BPROVID = 'gemini-3.5-transcribe-custom'"];
        yield 'name' => ["BNAME = 'Our Transcribe'"];
        yield 'input price' => ['BPRICEIN = 0.004'];
        yield 'output unit' => ["BOUTUNIT = 'persec'"];
        yield 'description' => ["BJSON = JSON_SET(BJSON, '$.description', 'edited after the read')"];
    }

    #[DataProvider('editsAfterTheRead')]
    public function testAChangeAfterTheReadIsNotOverwritten(string $edit): void
    {
        $this->givenPreviousRow();
        $this->givenInterval('litellm', self::PREVIOUS_PRICE_IN, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-12-01 00:00:00');
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = :id', ['id' => self::BID]);
        $edited = $this->fetchRow();

        $this->executeQueued($migration);

        self::assertSame($edited, $this->fetchRow());
        $open = $this->openIntervals();
        self::assertCount(1, $open);
        self::assertSame('litellm', $open[0]['BSOURCE']);
        self::assertEqualsWithDelta(self::PREVIOUS_PRICE_OUT, (float) $open[0]['BPRICEOUT'], 1e-9);
    }

    public function testItIsIdempotent(): void
    {
        $this->givenPreviousRow();
        $this->givenInterval('litellm', self::PREVIOUS_PRICE_IN, self::PREVIOUS_PRICE_OUT, self::PREVIOUS_OUT_UNIT, '2026-12-01 00:00:00');

        $this->runMigration();
        $first = $this->fetchRow();
        $history = $this->history();
        $this->runMigration();

        self::assertSame($first, $this->fetchRow());
        self::assertSame($history, $this->history());
    }

    private function givenPreviousRow(): void
    {
        ModelCatalog::upsert($this->connection, $this->previousRow());
    }

    private function givenInterval(string $source, float $in, float $out, string $outUnit, string $from, ?string $to = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."VALUES (:id, :in, 'permin', :out, :outUnit, NULL, :source, :from, :to, :from)",
            ['id' => self::BID, 'in' => $in, 'out' => $out, 'outUnit' => $outUnit, 'source' => $source, 'from' => $from, 'to' => $to],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openIntervals(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT BSOURCE, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL',
            ['id' => self::BID],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function history(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id ORDER BY BID',
            ['id' => self::BID],
        );
    }

    private function assertCorrected(): void
    {
        $this->assertRowIs(self::MIGRATION_ERA_ROW);
    }

    /**
     * The stored row holds $expected, and the seeder would still manage it:
     * the fingerprint it carries is the one of $expected and the one its own
     * catalog-owned columns hash to.
     *
     * @param array<string, mixed> $expected catalog row
     */
    private function assertRowIs(array $expected): void
    {
        $row = $this->fetchRow();
        self::assertEqualsWithDelta((float) $expected['priceIn'], (float) $row['BPRICEIN'], 1e-9);
        self::assertSame($expected['inUnit'], $row['BINUNIT']);
        self::assertEqualsWithDelta((float) $expected['priceOut'], (float) $row['BPRICEOUT'], 1e-9);
        self::assertSame($expected['outUnit'], $row['BOUTUNIT']);

        $json = $this->decodeJson($row);
        $stored = $json['__catalog_fingerprint'] ?? null;
        self::assertSame(ModelCatalog::fingerprint($expected), $stored);
        self::assertSame($stored, ModelCatalog::fingerprint([
            'service' => $row['BSERVICE'],
            'name' => $row['BNAME'],
            'tag' => $row['BTAG'],
            'providerId' => $row['BPROVID'],
            'priceIn' => $row['BPRICEIN'],
            'inUnit' => $row['BINUNIT'],
            'priceOut' => $row['BPRICEOUT'],
            'outUnit' => $row['BOUTUNIT'],
            'quality' => $row['BQUALITY'],
            'rating' => $row['BRATING'],
            'json' => $json,
        ]));
        unset($json['__catalog_fingerprint']);
        self::assertSame($expected['json'], $json);
    }

    /**
     * One open interval at the catalog rate, and billing takes it from there.
     */
    private function assertBillsTheCatalogRateFromHistory(): void
    {
        $open = $this->openIntervals();
        self::assertCount(1, $open);
        self::assertSame('catalog', $open[0]['BSOURCE']);
        self::assertSame(['permin', 'permin'], [$open[0]['BINUNIT'], $open[0]['BOUTUNIT']]);
        self::assertNull($open[0]['BCACHEPRICEIN']);

        $this->assertAMinuteCostsHalfACent('history');
    }

    /**
     * The usage writers hand a transcription to the cost calculation as its
     * audio length. Sixty seconds are $0.003 of audio and $0.002 of transcript.
     */
    private function assertAMinuteCostsHalfACent(string $priceSource): void
    {
        $costs = self::getContainer()->get(CostCalculationService::class);
        $cost = $costs->calculateMediaUsageCost(self::BID, $costs->getPricingMode(self::BID), ['duration_seconds' => 60.0]);

        self::assertSame($priceSource, $cost->priceSnapshot['source']);
        self::assertSame(['0.005000', '0.003000', '0.002000'], [$cost->totalCost, $cost->inputCost, $cost->outputCost]);
    }

    /**
     * @return array<string, mixed>
     */
    private function previousRow(): array
    {
        $previous = self::MIGRATION_ERA_ROW;
        $previous['priceIn'] = self::PREVIOUS_PRICE_IN;
        $previous['priceOut'] = self::PREVIOUS_PRICE_OUT;
        $previous['outUnit'] = self::PREVIOUS_OUT_UNIT;
        $previous['json']['description'] = self::PREVIOUS_DESCRIPTION;

        return $previous;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BSELECTABLE, BACTIVE, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => self::BID],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function decodeJson(array $row): array
    {
        $decoded = json_decode((string) $row['BJSON'], true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * The row as the catalog holds it today, which is what the seeder applies.
     *
     * @return array<string, mixed>
     */
    private function catalogRow(): array
    {
        foreach (ModelCatalog::all() as $row) {
            if (self::BID === $row['id']) {
                return $row;
            }
        }
        self::fail('BID '.self::BID.' is not in ModelCatalog');
    }

    private function runMigration(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->executeQueued($migration);
    }

    private function executeQueued(AbstractMigration $migration): void
    {
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes()
            );
        }
    }

    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261210143000.php';

        return new Version20261210143000($this->connection, new NullLogger());
    }
}
