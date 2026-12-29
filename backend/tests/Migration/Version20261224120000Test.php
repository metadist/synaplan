<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Model\SpeechTokenUsage;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Executes the move of the Gemini TTS rows from a price per character to
 * Google's rates per token (#4034) against the test database. Each case
 * stores a row the way ModelSeeder did before the move, inside a rolled-back
 * transaction, then applies the edit an operator might have made.
 *
 * The clock is set: the catalog hands out the side of Google's price step of
 * 2027-01-01 that is in force, and a case names the side it is about.
 */
final class Version20261224120000Test extends KernelTestCase
{
    private const FLASH = 'gemini-3.8-flash-tts';
    private const FLASH_LITE = 'gemini-3.8-flash-lite-tts';

    private const BEFORE_THE_STEP = '2026-12-24 12:00:00';
    private const AFTER_THE_STEP = '2027-01-02 12:00:00';

    /** Per character, as the catalog held the rows: through 2026-12-31 and from 2027-01-01. */
    private const PER_CHARACTER = [
        self::FLASH => [self::BEFORE_THE_STEP => 0.000015, self::AFTER_THE_STEP => 0.00003],
        self::FLASH_LITE => [self::BEFORE_THE_STEP => 0.00001, self::AFTER_THE_STEP => 0.00002],
    ];

    /** Google's rates per 1M tokens: text input, audio output. */
    private const PER_TOKEN = [
        self::FLASH => [self::BEFORE_THE_STEP => [0.50, 9.00], self::AFTER_THE_STEP => [1.00, 18.00]],
        self::FLASH_LITE => [self::BEFORE_THE_STEP => [0.50, 6.00], self::AFTER_THE_STEP => [1.00, 12.00]],
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        Clock::set(new MockClock(new \DateTimeImmutable(self::BEFORE_THE_STEP, new \DateTimeZone('UTC'))));
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement(
            'DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID IN (SELECT BID FROM BMODELS WHERE BPROVID IN (:flash, :lite))',
            ['flash' => self::FLASH, 'lite' => self::FLASH_LITE],
        );
        // Both rows start at a price that is neither side of the step in any
        // unit, which the migration leaves alone in both directions. A case
        // then stores the row it is about, and sees only that row written.
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BPRICEIN = 0.123, BINUNIT = 'perChar', BPRICEOUT = 0, BOUTUNIT = 'perChar' WHERE BPROVID IN (:flash, :lite)",
            ['flash' => self::FLASH, 'lite' => self::FLASH_LITE],
        );
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        Clock::set(new NativeClock());

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rowsAndSides(): iterable
    {
        yield 'Flash, through 2026-12-31' => [self::FLASH, self::BEFORE_THE_STEP];
        yield 'Flash-Lite, through 2026-12-31' => [self::FLASH_LITE, self::BEFORE_THE_STEP];
        yield 'Flash, from 2027-01-01' => [self::FLASH, self::AFTER_THE_STEP];
        yield 'Flash-Lite, from 2027-01-01' => [self::FLASH_LITE, self::AFTER_THE_STEP];
    }

    #[DataProvider('rowsAndSides')]
    public function testARowBilledPerCharacterEndsOnGooglesTokenRatesAndKeepsFollowingTheCatalog(string $providerId, string $at): void
    {
        $this->at($at);
        $this->givenThePerCharacterRow($providerId, $at);

        $this->runMigration();

        $catalogRow = $this->catalogRow($providerId);
        $row = $this->fetchRow($providerId);
        self::assertEqualsWithDelta(self::PER_TOKEN[$providerId][$at][0], (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(self::PER_TOKEN[$providerId][$at][1], (float) $row['BPRICEOUT'], 1e-9);
        self::assertSame(['per1M', 'per1M'], [$row['BINUNIT'], $row['BOUTUNIT']]);
        $json = self::json($row);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $json[ModelCatalog::FINGERPRINT_KEY] ?? null);
        unset($json[ModelCatalog::FINGERPRINT_KEY], $json[ModelCatalog::ORIGIN_KEY]);
        self::assertSame($catalogRow['json'], $json, 'An unedited row ends on the catalog row, key for key.');
        self::assertSame(25, $json[SpeechTokenUsage::RATE_KEY]);

        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame($row, $this->fetchRow($providerId), 'The seeder has nothing left to change.');
    }

    /**
     * The migration ran in December, nothing was seeded since: the row still
     * holds the rates through 2026-12-31, and the first seed of the new year
     * writes the rates from 2027-01-01.
     */
    public function testAMovedRowFollowsThePriceStepOfTheNewYear(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->runMigration();

        $this->at(self::AFTER_THE_STEP);
        self::getContainer()->get(ModelSeeder::class)->seed();

        $row = $this->fetchRow(self::FLASH);
        self::assertEqualsWithDelta(1.00, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(18.00, (float) $row['BPRICEOUT'], 1e-9);
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function editsThatAreNotThePrice(): iterable
    {
        yield 'the name' => ["BNAME = 'Our voice'", 'BNAME', 'Our voice'];
        yield 'the voice' => ["BJSON = JSON_SET(BJSON, '$.params.voice', 'Puck')", 'voice', 'Puck'];
        yield 'the description' => ["BJSON = JSON_SET(BJSON, '$.description', 'Our voice')", 'description', 'Our voice'];
        yield 'a key of their own' => ["BJSON = JSON_SET(BJSON, '$.note', 'ask Ada')", 'note', 'ask Ada'];
    }

    /**
     * An operator who changed the voice did not set a price. The price moves,
     * or the row would stay on a rate per character that no longer follows
     * Google's step; everything else stays theirs, and the seeder still
     * leaves the row alone.
     */
    #[DataProvider('editsThatAreNotThePrice')]
    public function testARowAnOperatorEditedElsewhereKeepsTheEditAndGetsTheTokenRates(string $edit, string $field, mixed $value): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $staleFingerprint = self::json($this->fetchRow(self::FLASH))[ModelCatalog::FINGERPRINT_KEY];
        $this->edit(self::FLASH, $edit);

        $this->runMigration();

        $row = $this->fetchRow(self::FLASH);
        $json = self::json($row);
        self::assertSame([0.50, 9.00, 'per1M', 'per1M'], [(float) $row['BPRICEIN'], (float) $row['BPRICEOUT'], $row['BINUNIT'], $row['BOUTUNIT']]);
        self::assertArrayNotHasKey('pricing_mode', $json);
        self::assertArrayNotHasKey('mode_prices', $json);
        self::assertSame(25, $json[SpeechTokenUsage::RATE_KEY]);
        self::assertSame($value, 'BNAME' === $field ? $row['BNAME'] : ('voice' === $field ? $json['params']['voice'] : $json[$field]));
        self::assertSame($staleFingerprint, $json[ModelCatalog::FINGERPRINT_KEY], 'The row stays an operator\'s: its mark is not renewed.');

        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame($row, $this->fetchRow(self::FLASH), 'The seeder leaves an operator\'s row alone.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pricesOfAnOperator(): iterable
    {
        yield 'another price per character' => ['BPRICEIN = 0.00002'];
        yield 'a price for the output' => ['BPRICEOUT = 0.00001'];
        yield 'another unit' => ["BINUNIT = 'per1000chars', BOUTUNIT = 'per1000chars'"];
        yield 'another pricing mode' => ["BJSON = JSON_SET(BJSON, '$.pricing_mode', 'per_request')"];
        yield 'no pricing mode' => ["BJSON = JSON_REMOVE(BJSON, '$.pricing_mode')"];
    }

    #[DataProvider('pricesOfAnOperator')]
    public function testAPriceAnOperatorSetIsKeptWithTheWholeRow(string $edit): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->edit(self::FLASH, $edit);
        $edited = $this->fetchRow(self::FLASH);

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
        self::assertSame($edited, $this->fetchRow(self::FLASH));
    }

    /**
     * A row without a stored fingerprint that equals the catalog is adopted
     * by the next seed; the migration writes no mark of its own.
     */
    public function testARowWithoutAFingerprintMovesAndIsAdoptedByTheNextSeed(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->edit(self::FLASH, "BJSON = JSON_REMOVE(BJSON, '$.__catalog_fingerprint')");

        $this->runMigration();

        $json = self::json($this->fetchRow(self::FLASH));
        self::assertArrayNotHasKey(ModelCatalog::FINGERPRINT_KEY, $json);
        self::assertSame($this->catalogRow(self::FLASH)['json'], $json);

        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame(
            ModelCatalog::fingerprint($this->catalogRow(self::FLASH)),
            self::json($this->fetchRow(self::FLASH))[ModelCatalog::FINGERPRINT_KEY] ?? null,
        );
    }

    /**
     * A price set and set back in the admin leaves an open interval at the
     * row's own price. Billing reads an interval before the row, and a price
     * per character read as a price per token bills next to nothing.
     */
    public function testAnOpenIntervalThatRepeatsTheRowsPriceEndsWithTheUnit(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->givenAnOpenInterval(self::FLASH, 0.000015, 'perChar');

        $this->runMigration();

        self::assertSame('per1M', $this->fetchRow(self::FLASH)['BINUNIT']);
        self::assertSame(0, $this->openIntervals(self::FLASH), 'No per-character price is left in force.');
    }

    /**
     * An open interval at another price is the price in force, and an
     * operator's. The row stays per character, and the seed that follows the
     * migrations must not move it to token rates either.
     */
    public function testAnotherPriceInForceKeepsTheRowPerCharacterThroughTheNextSeedToo(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->givenAnOpenInterval(self::FLASH, 0.00004, 'perChar');

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        $row = $this->fetchRow(self::FLASH);
        $json = self::json($row);
        self::assertSame([0.000015, 'perChar'], [(float) $row['BPRICEIN'], $row['BINUNIT']]);
        self::assertSame('per_character', $json['pricing_mode']);
        self::assertArrayNotHasKey(SpeechTokenUsage::RATE_KEY, $json);
        self::assertArrayNotHasKey(ModelCatalog::FINGERPRINT_KEY, $json, 'Without its mark the seeder keeps the row as the operator\'s.');
        self::assertSame(1, $this->openIntervals(self::FLASH));
    }

    public function testAnotherPriceInForceOnAnOperatorsRowWritesNothing(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->edit(self::FLASH, "BNAME = 'Our voice'");
        $this->givenAnOpenInterval(self::FLASH, 0.00004, 'perChar');

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    public function testASecondRunWritesNothing(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->givenThePerCharacterRow(self::FLASH_LITE, self::BEFORE_THE_STEP);
        $this->runMigration();

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function editsAfterTheRead(): iterable
    {
        yield 'a price' => ['BPRICEIN = 0.00002'];
        yield 'a unit' => ["BINUNIT = 'per1000chars'"];
        yield 'the voice' => ["BJSON = JSON_SET(BJSON, '$.params.voice', 'Puck')"];
        yield 'the case of the description' => ["BJSON = JSON_SET(BJSON, '$.description', UPPER(JSON_VALUE(BJSON, '$.description')))"];
        yield 'the case of the name' => ['BNAME = UPPER(BNAME)'];
    }

    /** addSql runs after up() returns: an edit that landed in between is not overwritten. */
    #[DataProvider('editsAfterTheRead')]
    public function testAnEditAfterTheReadIsNotOverwritten(string $edit): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        self::assertNotSame([], $migration->getSql());
        $this->edit(self::FLASH, $edit);
        $edited = $this->fetchRow(self::FLASH);

        $this->executeQueued($migration);

        self::assertSame($edited, $this->fetchRow(self::FLASH));
    }

    /** An empty object of an operator's own stays an object, and the order of the keys stays theirs. */
    public function testTheJsonOfAnOperatorIsRewrittenAsItWasWritten(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->edit(self::FLASH, "BJSON = JSON_SET(BJSON, '$.meta', JSON_OBJECT(), '$.note', 'ünïcode / slash')");

        $this->runMigration();

        $raw = (string) $this->fetchRow(self::FLASH)['BJSON'];
        self::assertStringContainsString('"meta":{}', str_replace(' ', '', $raw));
        self::assertStringContainsString('ünïcode / slash', $raw);
        self::assertSame(
            ['description', 'params', 'features', 'meta', 'note', SpeechTokenUsage::RATE_KEY, ModelCatalog::FINGERPRINT_KEY],
            array_keys(self::json($this->fetchRow(self::FLASH))),
        );
    }

    /** Back on a release that bills by the character, the row is its own again. */
    #[DataProvider('rowsAndSides')]
    public function testDownRestoresTheRowTheSeederOfTheOlderReleaseManages(string $providerId, string $at): void
    {
        $this->at($at);
        $this->givenThePerCharacterRow($providerId, $at);
        $before = $this->fetchRow($providerId);
        $this->runMigration();

        $migration = $this->loadMigration();
        $migration->down(new Schema());
        $this->executeQueued($migration);

        $row = $this->fetchRow($providerId);
        self::assertSame(self::json($before), self::json($row));
        self::assertSame(
            [(float) $before['BPRICEIN'], (float) $before['BPRICEOUT'], $before['BINUNIT'], $before['BOUTUNIT']],
            [(float) $row['BPRICEIN'], (float) $row['BPRICEOUT'], $row['BINUNIT'], $row['BOUTUNIT']],
        );
    }

    public function testDownLeavesARowAnOperatorPricedPerTokenAlone(): void
    {
        $this->givenThePerCharacterRow(self::FLASH, self::BEFORE_THE_STEP);
        $this->runMigration();
        $this->edit(self::FLASH, 'BPRICEOUT = 10');
        $edited = $this->fetchRow(self::FLASH);

        $migration = $this->loadMigration();
        $migration->down(new Schema());

        self::assertSame([], $migration->getSql());
        self::assertSame($edited, $this->fetchRow(self::FLASH));
    }

    private function at(string $time): void
    {
        Clock::set(new MockClock(new \DateTimeImmutable($time, new \DateTimeZone('UTC'))));
    }

    /**
     * The row as ModelCatalog authored it until 2026-12-24, at the side of
     * the price step the catalog handed out at $at.
     */
    private function givenThePerCharacterRow(string $providerId, string $at): void
    {
        $perCharacter = self::PER_CHARACTER[$providerId][$at];
        $row = $this->catalogRow($providerId);
        $row['priceIn'] = $perCharacter;
        $row['inUnit'] = 'perChar';
        $row['priceOut'] = 0;
        $row['outUnit'] = 'perChar';
        $json = $row['json'];
        unset($json[SpeechTokenUsage::RATE_KEY]);
        $row['json'] = ['description' => $json['description'], 'pricing_mode' => 'per_character', 'mode_prices' => ['input_cost_per_character' => $perCharacter]]
            + $json;

        ModelCatalog::upsert($this->connection, $row);

        $stored = $this->fetchRow($providerId);
        self::assertEqualsWithDelta($perCharacter, (float) $stored['BPRICEIN'], 1e-12);
        self::assertSame(['description', 'pricing_mode', 'mode_prices', 'params', 'features', ModelCatalog::FINGERPRINT_KEY], array_keys(self::json($stored)));
    }

    private function givenAnOpenInterval(string $providerId, float $priceIn, string $unit): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."SELECT BID, :priceIn, :unit, 0, :unit, NULL, 'admin', '2026-12-01 00:00:00', NULL, '2026-12-01 00:00:00' FROM BMODELS WHERE BPROVID = :providerId",
            ['priceIn' => $priceIn, 'unit' => $unit, 'providerId' => $providerId],
        );
    }

    private function openIntervals(string $providerId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM BMODEL_PRICE_HISTORY WHERE BVALID_TO IS NULL AND BMODEL_ID IN (SELECT BID FROM BMODELS WHERE BPROVID = :providerId)',
            ['providerId' => $providerId],
        );
    }

    private function edit(string $providerId, string $set): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET '.$set.' WHERE BPROVID = :providerId', ['providerId' => $providerId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(string $providerId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BNAME, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BSELECTABLE, BACTIVE, BJSON FROM BMODELS WHERE BPROVID = :providerId',
            ['providerId' => $providerId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function json(array $row): array
    {
        $json = json_decode((string) $row['BJSON'], true);
        self::assertIsArray($json);

        return $json;
    }

    /**
     * The catalog row at the side of the price step in force on the clock.
     *
     * @return array<string, mixed>
     */
    private function catalogRow(string $providerId): array
    {
        $rows = ModelCatalog::find('google:'.$providerId.':text2sound');
        self::assertCount(1, $rows);

        return $rows[0];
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

    /**
     * migrations/ is outside the composer autoload map — Doctrine discovers
     * these files by path at runtime, so the test has to load it itself.
     */
    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261224120000.php';

        return new \DoctrineMigrations\Version20261224120000($this->connection, new NullLogger());
    }
}
