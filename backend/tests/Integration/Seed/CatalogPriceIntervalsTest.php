<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use App\Entity\Model;
use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use App\Seed\SeedResult;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Billing reads the open price interval of a model before its BMODELS row.
 * These tests leave an interval behind the way the price sync, an
 * administrator or an earlier release does, run the seeder and ask what a
 * request costs.
 */
final class CatalogPriceIntervalsTest extends KernelTestCase
{
    private const KEY = 'groq:openai/gpt-oss-120b:chat';

    private Connection $connection;

    /** @var array<string, mixed> */
    private array $entry;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entry = ModelCatalog::find(self::KEY)[0];
        $this->connection->beginTransaction();
        $this->seed();
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = ?', [$this->entry['id']]);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testANewCatalogPriceIsBilledWhereThePriceSyncWroteTheOldOne(): void
    {
        $synced = $this->priced(['priceIn' => 0.15, 'priceOut' => 0.60], 0.075);
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($synced, $synced));
        $this->givenOpenInterval('litellm', 0.15, 0.60, 0.075);

        $result = $this->seed();

        self::assertSame(1, $result->updated);
        $this->assertBillsTheCatalogPrice();
        self::assertStringContainsString('(0.15 in, 0.6 out, 0.075 cached)', $result->notes[0]);
    }

    public function testAnIntervalAnEarlierReleaseLeftBehindIsClosedOnTheNextSeed(): void
    {
        $this->givenOpenInterval('litellm', 0.10, 0.40, null, '2026-10-01 00:00:00');
        $this->givenOpenInterval('litellm', 0.15, 0.60, 0.075);

        $result = $this->seed();

        self::assertSame(0, $result->updated, 'the row already holds the catalog price');
        $this->assertBillsTheCatalogPrice();
        self::assertSame(['0.10000000', '0.15000000'], $this->connection->fetchFirstColumn(
            'SELECT BPRICEIN FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = ? AND BVALID_TO IS NOT NULL ORDER BY BPRICEIN',
            [$this->entry['id']],
        ), 'what earlier requests cost stays on record');
    }

    /**
     * A sync that finds LiteLLM and the row at the same price writes no
     * price. It only marks the row as LiteLLM's, next to the old interval.
     */
    public function testAnIntervalIsClosedAlsoWhenALaterSyncTookTheRowOver(): void
    {
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($this->entry, $this->entry));
        $this->givenOpenInterval('litellm', 0.15, 0.60, 0.075);

        $this->seed();

        $this->assertBillsTheCatalogPrice();
    }

    public function testAnIntervalThatLeavesOutTheCachedRateIsClosed(): void
    {
        $this->givenOpenInterval('litellm', (float) $this->entry['priceIn'], (float) $this->entry['priceOut'], null);

        $this->seed();

        $this->assertBillsTheCatalogPrice();
    }

    public function testAnIntervalAtTheCatalogPriceStaysOpen(): void
    {
        $this->givenOpenInterval('litellm', (float) $this->entry['priceIn'], (float) $this->entry['priceOut'], (float) $this->entry['json']['cache_read_price_per_1M']);

        $result = $this->seed();

        self::assertSame([], $result->notes);
        self::assertSame(1, $this->openIntervals());
    }

    public function testAPriceTheSyncOwnsStaysInForce(): void
    {
        $synced = $this->priced(['priceIn' => 0.2, 'priceOut' => 0.8], 0.1);
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($synced, $this->entry));
        $this->givenOpenInterval('litellm', 0.2, 0.8, 0.1);

        $result = $this->seed();

        self::assertSame([], $result->notes);
        self::assertSame(1, $this->openIntervals());
        self::assertSame('1.000000', $this->costOfAMillionEach());
    }

    public function testAPriceAnAdministratorSetStaysInForce(): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEIN = 3, BPRICEOUT = 5 WHERE BID = ?', [$this->entry['id']]);
        $this->givenOpenInterval('admin', 3.0, 5.0, null);

        $result = $this->seed();

        self::assertSame(1, $result->preserved);
        self::assertSame([], $result->notes);
        self::assertSame('8.000000', $this->costOfAMillionEach());
    }

    public function testAnIntervalAnAdministratorOpenedIsNeverClosed(): void
    {
        $this->givenOpenInterval('admin', 0.15, 0.60, null);

        $result = $this->seed();

        self::assertSame([], $result->notes);
        self::assertSame(1, $this->openIntervals());
        self::assertSame('0.750000', $this->costOfAMillionEach());
    }

    private function seed(): SeedResult
    {
        return self::getContainer()->get(ModelSeeder::class)->seed();
    }

    /**
     * @param array{priceIn: float, priceOut: float} $prices
     *
     * @return array<string, mixed>
     */
    private function priced(array $prices, float $cacheRead): array
    {
        $row = array_merge($this->entry, $prices);
        $row['json']['cache_read_price_per_1M'] = $cacheRead;

        return $row;
    }

    private function givenOpenInterval(string $source, float $in, float $out, ?float $cacheRead, string $from = '2026-11-15 00:00:00'): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."VALUES (:id, :in, 'per1M', :out, 'per1M', :cache, :source, :from, NULL, :from)",
            ['id' => $this->entry['id'], 'in' => $in, 'out' => $out, 'cache' => $cacheRead, 'source' => $source, 'from' => $from],
        );
    }

    private function openIntervals(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = ? AND BVALID_TO IS NULL', [$this->entry['id']]);
    }

    private function assertBillsTheCatalogPrice(): void
    {
        self::assertSame(0, $this->openIntervals());
        $expected = (float) $this->entry['priceIn'] + (float) $this->entry['priceOut'];
        self::assertSame(number_format($expected, 6, '.', ''), $this->costOfAMillionEach());
        $cached = $this->costs()->calculateCost(1_000_000, 0, 1_000_000, 0, (int) $this->entry['id']);
        self::assertSame(number_format((float) $this->entry['json']['cache_read_price_per_1M'], 6, '.', ''), $cached->totalCost);
    }

    private function costOfAMillionEach(): string
    {
        return $this->costs()->calculateCost(1_000_000, 1_000_000, 0, 0, (int) $this->entry['id'])->totalCost;
    }

    private function costs(): CostCalculationService
    {
        self::getContainer()->get('doctrine')->getManagerForClass(Model::class)?->clear();

        return self::getContainer()->get(CostCalculationService::class);
    }
}
