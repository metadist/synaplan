<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\CatalogPriceOwnership;
use App\Model\ModelCatalog;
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

    public function testARowAPriceSyncAlreadyWroteIsLeftToTheSeeder(): void
    {
        $previous = $this->previousRow(76);
        $live = $previous;
        $live['priceIn'] = 0.33;
        $live['priceOut'] = 0.71;
        ModelCatalog::upsert($this->connection, CatalogPriceOwnership::stamp($live, $previous));
        $before = $this->fetchRow(76);

        $this->runMigration();

        self::assertSame($before, $this->fetchRow(76));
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
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.description', 'edited after the read') WHERE BID = 76");

        $this->executeQueued($migration);

        $row = $this->fetchRow(76);
        self::assertSame('edited after the read', $this->decodeJson($row)['description']);
        self::assertEqualsWithDelta(0.15, (float) $row['BPRICEIN'], 1e-9);
    }

    public function testItIsIdempotent(): void
    {
        $this->givenPreviousRow(75);

        $this->runMigration();
        $first = $this->fetchRow(75);
        $this->runMigration();

        self::assertSame($first, $this->fetchRow(75));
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
