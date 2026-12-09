<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261209150000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the #3332 Groq gpt-oss price correction against the test database.
 * Each case seeds the row the way it existed before the correction, inside a
 * rolled-back transaction, then applies the edit an operator might have made.
 */
final class Version20261209150000Test extends KernelTestCase
{
    /** BID => [old in, old out, new in, new cached, new out] */
    private const RATES = [
        75 => [0.075, 0.30, 0.17, 0.09, 0.36],
        76 => [0.15, 0.60, 0.33, 0.17, 0.71],
        220 => [0.15, 0.60, 0.33, 0.17, 0.71],
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID IN (75, 76, 220)');
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function rows(): iterable
    {
        yield 'gpt-oss-20b chat' => [75];
        yield 'gpt-oss-120b chat' => [76];
        yield 'gpt-oss-120b memory' => [220];
    }

    #[DataProvider('rows')]
    public function testItAuthorsTheRateWithTheFingerprintTheSeederExpects(int $bid): void
    {
        $this->givenPreviousRow($bid);

        $this->runMigration();

        $this->assertCorrected($bid);
        self::assertSame([], $this->openIntervals($bid));
    }

    public function testANonPriceAdminEditKeepsTheWholeRow(): void
    {
        $this->givenPreviousRow(76);
        $this->connection->executeStatement("UPDATE BMODELS SET BNAME = 'Our gpt-oss' WHERE BID = 76");

        $this->runMigration();

        $row = $this->fetchRow(76);
        self::assertSame('Our gpt-oss', $row['BNAME']);
        self::assertEqualsWithDelta(0.15, (float) $row['BPRICEIN'], 1e-9);
        self::assertArrayNotHasKey('cache_read_price_per_1M', $this->decodeJson($row));
    }

    public function testAnOperatorInputPriceIsKept(): void
    {
        $this->givenPreviousRow(75);
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEIN = 0.25 WHERE BID = 75');

        $this->runMigration();

        self::assertEqualsWithDelta(0.25, (float) $this->fetchRow(75)['BPRICEIN'], 1e-9);
    }

    public function testALegacyRowThatMatchesThePreviousSnapshotIsCorrected(): void
    {
        $this->givenPreviousRow(220);
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_REMOVE(BJSON, '$.__catalog_fingerprint') WHERE BID = 220");

        $this->runMigration();

        self::assertEqualsWithDelta(0.33, (float) $this->fetchRow(220)['BPRICEIN'], 1e-9);
    }

    public function testVisibilityFlagsSurviveTheCorrection(): void
    {
        $this->givenPreviousRow(76);
        $this->connection->executeStatement('UPDATE BMODELS SET BSELECTABLE = 0, BACTIVE = 0 WHERE BID = 76');

        $this->runMigration();

        $row = $this->fetchRow(76);
        self::assertSame(0, (int) $row['BSELECTABLE']);
        self::assertSame(0, (int) $row['BACTIVE']);
        self::assertEqualsWithDelta(0.33, (float) $row['BPRICEIN'], 1e-9);
    }

    /**
     * The sync stamped BID 220 against the previous catalog and wrote LiteLLM's
     * rate into the row and into price history. Billing reads that history
     * first, so the row alone would keep billing cached input at $0.165.
     */
    public function testASyncedRowBillsTheCatalogRateFromHistory(): void
    {
        $previous = $this->previousRow(220);
        $live = $previous;
        $live['priceIn'] = 0.33;
        $live['priceOut'] = 0.71;
        $live['json']['pricing_mode'] = 'per_token';
        $live['json']['cache_read_price_per_1M'] = 0.165;
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($live, $previous));
        $this->givenInterval(220, 'litellm', 0.15, 0.60, null, '2026-11-01 00:00:00', '2026-12-05 00:00:00');
        $this->givenInterval(220, 'litellm', 0.33, 0.71, 0.165, '2026-12-05 00:00:00');

        $this->runMigration();

        $this->assertCorrected(220);
        $this->assertBillsTheCatalogRateFromHistory(220);
        $earlier = $this->connection->fetchAssociative(
            "SELECT BPRICEIN, BVALID_TO FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 220 AND BVALID_FROM = '2026-11-01 00:00:00'",
        );
        self::assertIsArray($earlier);
        self::assertEqualsWithDelta(0.15, (float) $earlier['BPRICEIN'], 1e-9);
        self::assertSame('2026-12-05 00:00:00', $earlier['BVALID_TO']);
    }

    /**
     * The sync could not stamp frozen BID 76: its first-seed meta lacks family
     * and jurisdiction. It wrote LiteLLM's rate, the sync keys and a history
     * interval, and left the first-seed fingerprint in place.
     */
    public function testARowSyncedAfterTheToolUseFreezeIsCorrected(): void
    {
        $this->givenRowFrozenByTheToolUseFlag(76);
        $this->givenSyncedAfterTheFreeze(76);

        $this->runMigration();

        $this->assertCorrected(76);
        $this->assertBillsTheCatalogRateFromHistory(76);
    }

    /**
     * An admin edit of the JSON alone writes no history interval, so the sync's
     * interval is still the newest one. The edit must still keep the row.
     *
     * @return iterable<string, array{string}>
     */
    public static function jsonEditsAfterTheSync(): iterable
    {
        yield 'cache rate' => ["JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.2)"];
        yield 'cache rate removed' => ["JSON_REMOVE(BJSON, '$.cache_read_price_per_1M')"];
        yield 'billing mode' => ["JSON_SET(BJSON, '$.pricing_mode', 'per_request')"];
        yield 'mode prices' => ["JSON_SET(BJSON, '$.mode_prices', JSON_OBJECT('input_cost_per_query', 0.01))"];
    }

    #[DataProvider('jsonEditsAfterTheSync')]
    public function testAnAdminJsonEditAfterTheSyncKeepsTheFrozenRow(string $edit): void
    {
        $this->givenRowFrozenByTheToolUseFlag(76);
        $this->givenSyncedAfterTheFreeze(76);
        $this->connection->executeStatement('UPDATE BMODELS SET BJSON = '.$edit.' WHERE BID = 76');
        $before = $this->fetchRow(76);

        $this->runMigration();

        self::assertSame($before, $this->fetchRow(76));
        $open = $this->openIntervals(76);
        self::assertCount(1, $open);
        self::assertSame('litellm', $open[0]['BSOURCE']);
    }

    public function testAPriceSetOnAFrozenRowOutsideTheSyncIsKept(): void
    {
        $this->givenRowFrozenByTheToolUseFlag(76);
        $this->givenSyncedAfterTheFreeze(76);
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 76');

        $this->runMigration();

        $row = $this->fetchRow(76);
        self::assertEqualsWithDelta(0.33, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(0.165, (float) $this->decodeJson($row)['cache_read_price_per_1M'], 1e-9);
    }

    public function testAnOpenAdminIntervalKeepsTheRowAndItsHistory(): void
    {
        $this->givenPreviousRow(75);
        $this->givenInterval(75, 'admin', 0.075, 0.30, null, '2026-12-01 00:00:00');

        $this->runMigration();

        self::assertEqualsWithDelta(0.075, (float) $this->fetchRow(75)['BPRICEIN'], 1e-9);
        $open = $this->openIntervals(75);
        self::assertCount(1, $open);
        self::assertSame('admin', $open[0]['BSOURCE']);
    }

    public function testAnOpenSyncIntervalAtThePreviousRateMovesWithTheRow(): void
    {
        $this->givenPreviousRow(75);
        $this->givenInterval(75, 'litellm', 0.075, 0.30, null, '2026-12-01 00:00:00');

        $this->runMigration();

        $this->assertCorrected(75);
        $this->assertBillsTheCatalogRateFromHistory(75);
    }

    public function testARowTheSeederAlreadyCorrectedGetsItsHistoryMoved(): void
    {
        ModelCatalog::upsert($this->connection, $this->catalogRow(76));
        $this->givenInterval(76, 'litellm', 0.33, 0.71, 0.165, '2026-12-05 00:00:00');

        $this->runMigration();

        $this->assertBillsTheCatalogRateFromHistory(76);
    }

    /**
     * The admin form can change the provider id and leave BJSON as it was.
     * The history repair queued for the corrected row must not run then.
     *
     * @return iterable<string, array{string}>
     */
    public static function columnEditsAfterTheRead(): iterable
    {
        yield 'provider id' => ["BPROVID = 'openai/gpt-oss-120b-custom'"];
        yield 'name' => ["BNAME = 'Our gpt-oss'"];
        yield 'input price' => ['BPRICEIN = 0.5'];
    }

    #[DataProvider('columnEditsAfterTheRead')]
    public function testACorrectedRowEditedAfterTheReadKeepsItsHistory(string $edit): void
    {
        ModelCatalog::upsert($this->connection, $this->catalogRow(76));
        $this->givenInterval(76, 'litellm', 0.33, 0.71, 0.165, '2026-12-05 00:00:00');
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = 76');

        $this->executeQueued($migration);

        $open = $this->openIntervals(76);
        self::assertCount(1, $open);
        self::assertSame('litellm', $open[0]['BSOURCE']);
        self::assertEqualsWithDelta(0.165, (float) $open[0]['BCACHEPRICEIN'], 1e-9);
    }

    public function testTheToolUseExceptionCoversOnlyTheChatRows(): void
    {
        $this->givenPreviousRow(220);
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.features', JSON_ARRAY('tool_use')) WHERE BID = 220",
        );

        $this->runMigration();

        self::assertEqualsWithDelta(0.15, (float) $this->fetchRow(220)['BPRICEIN'], 1e-9);
    }

    /**
     * Version20260902120000 appended `tool_use` to the chat rows without
     * refreshing the fingerprint, so ModelSeeder never updated them again: BID
     * 76 still has the meta of its first seed, without family and jurisdiction.
     */
    #[DataProvider('chatRows')]
    public function testAChatRowFrozenByTheToolUseFlagIsCorrected(int $bid): void
    {
        $this->givenRowFrozenByTheToolUseFlag($bid);

        $this->runMigration();

        $this->assertCorrected($bid);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function chatRows(): iterable
    {
        yield 'gpt-oss-20b chat' => [75];
        yield 'gpt-oss-120b chat' => [76];
    }

    public function testAFrozenRowAnAdminEditedIsKept(): void
    {
        $this->givenRowFrozenByTheToolUseFlag(76);
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.max_tokens', 8192) WHERE BID = 76");

        $this->runMigration();

        $row = $this->fetchRow(76);
        self::assertEqualsWithDelta(0.15, (float) $row['BPRICEIN'], 1e-9);
        self::assertSame(8192, $this->decodeJson($row)['max_tokens']);
    }

    public function testAFrozenRowWithAnAdminPriceIsKept(): void
    {
        $this->givenRowFrozenByTheToolUseFlag(75);
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEOUT = 0.50 WHERE BID = 75');

        $this->runMigration();

        self::assertEqualsWithDelta(0.50, (float) $this->fetchRow(75)['BPRICEOUT'], 1e-9);
        self::assertEqualsWithDelta(0.075, (float) $this->fetchRow(75)['BPRICEIN'], 1e-9);
    }

    public function testAChangeAfterTheReadIsNotOverwritten(): void
    {
        $this->givenPreviousRow(76);
        $this->givenInterval(76, 'litellm', 0.15, 0.60, null, '2026-12-01 00:00:00');
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.description', 'edited after the read') WHERE BID = 76");

        $this->executeQueued($migration);

        $row = $this->fetchRow(76);
        self::assertSame('edited after the read', $this->decodeJson($row)['description']);
        self::assertEqualsWithDelta(0.15, (float) $row['BPRICEIN'], 1e-9);
        $open = $this->openIntervals(76);
        self::assertCount(1, $open);
        self::assertEqualsWithDelta(0.15, (float) $open[0]['BPRICEIN'], 1e-9);
    }

    public function testItIsIdempotent(): void
    {
        $this->givenPreviousRow(75);
        $this->givenInterval(75, 'litellm', 0.075, 0.30, null, '2026-12-01 00:00:00');

        $this->runMigration();
        $first = $this->fetchRow(75);
        $history = $this->connection->fetchAllAssociative('SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 75 ORDER BY BID');
        $this->runMigration();

        self::assertSame($first, $this->fetchRow(75));
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 75 ORDER BY BID'));
    }

    private function givenPreviousRow(int $bid): void
    {
        ModelCatalog::upsert($this->connection, $this->previousRow($bid));
    }

    /**
     * The row as its first seed wrote it, then the raw JSON append of
     * Version20260902120000, which left the fingerprint as it was.
     */
    private function givenRowFrozenByTheToolUseFlag(int $bid): void
    {
        $seeded = $this->previousRow($bid);
        unset($seeded['json']['features'], $seeded['json']['meta']['family'], $seeded['json']['meta']['jurisdiction']);
        ModelCatalog::upsert($this->connection, $seeded);
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.features', JSON_ARRAY('tool_use')) WHERE BID = :id",
            ['id' => $bid],
        );
    }

    /**
     * What `app:sync-model-prices` writes to a row it cannot stamp: LiteLLM's
     * rate in the price columns and the JSON, and a history interval.
     */
    private function givenSyncedAfterTheFreeze(int $bid): void
    {
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BPRICEIN = 0.33, BPRICEOUT = 0.71, BJSON = JSON_SET(BJSON, '$.pricing_mode', 'per_token', '$.cache_read_price_per_1M', 0.165) WHERE BID = :id",
            ['id' => $bid],
        );
        $this->givenInterval($bid, 'litellm', 0.33, 0.71, 0.165, '2026-12-05 00:00:00');
    }

    private function givenInterval(int $bid, string $source, float $in, float $out, ?float $cache, string $from, ?string $to = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."VALUES (:id, :in, 'per1M', :out, 'per1M', :cache, :source, :from, :to, :from)",
            ['id' => $bid, 'in' => $in, 'out' => $out, 'cache' => $cache, 'source' => $source, 'from' => $from, 'to' => $to],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openIntervals(int $bid): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT BSOURCE, BPRICEIN, BPRICEOUT, BCACHEPRICEIN FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL',
            ['id' => $bid],
        );
    }

    private function assertCorrected(int $bid): void
    {
        [, , $in, $cached, $out] = self::RATES[$bid];
        $row = $this->fetchRow($bid);
        self::assertEqualsWithDelta($in, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta($out, (float) $row['BPRICEOUT'], 1e-9);
        $json = $this->decodeJson($row);
        self::assertEqualsWithDelta($cached, (float) $json['cache_read_price_per_1M'], 1e-9);

        $catalogRow = $this->catalogRow($bid);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
        unset($json['__catalog_fingerprint']);
        self::assertSame($catalogRow['json'], $json);
    }

    /**
     * One open interval at the catalog rate, and billing takes it from there.
     */
    private function assertBillsTheCatalogRateFromHistory(int $bid): void
    {
        [, , $in, $cached, $out] = self::RATES[$bid];
        $open = $this->openIntervals($bid);
        self::assertCount(1, $open);
        self::assertSame('catalog', $open[0]['BSOURCE']);

        $snapshot = self::getContainer()->get(CostCalculationService::class)
            ->calculateCost(1_000_000, 1_000_000, 500_000, 0, $bid)->priceSnapshot;
        self::assertSame('history', $snapshot['source']);
        self::assertEqualsWithDelta($in, (float) $snapshot['price_in'], 1e-9);
        self::assertEqualsWithDelta($out, (float) $snapshot['price_out'], 1e-9);
        self::assertEqualsWithDelta($cached, (float) $snapshot['cache_price_in'], 1e-9);
    }

    /**
     * @return array<string, mixed>
     */
    private function previousRow(int $bid): array
    {
        $previous = $this->catalogRow($bid);
        $previous['priceIn'] = self::RATES[$bid][0];
        $previous['priceOut'] = self::RATES[$bid][1];
        unset($previous['json']['cache_read_price_per_1M']);

        return $previous;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(int $bid): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BNAME, BPRICEIN, BPRICEOUT, BSELECTABLE, BACTIVE, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => $bid],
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
     * @return array<string, mixed>
     */
    private function catalogRow(int $bid): array
    {
        foreach (ModelCatalog::all() as $row) {
            if ($bid === $row['id']) {
                return $row;
            }
        }
        self::fail('BID '.$bid.' is not in ModelCatalog');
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
        require_once dirname(__DIR__, 2).'/migrations/Version20261209150000.php';

        return new Version20261209150000($this->connection, new NullLogger());
    }
}
