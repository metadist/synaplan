<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261222140000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the Kimi K3 cache-read correction against the test database. Each
 * case seeds the row the way ModelSeeder did before the correction (catalog row
 * without the cache rate, plus its fingerprint) inside a rolled-back
 * transaction, then applies the edit an operator might have made.
 */
final class Version20261222140000Test extends KernelTestCase
{
    private const CHAT_BID = 328;
    private const VISION_BID = 329;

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
        yield 'chat' => [self::CHAT_BID];
        yield 'vision' => [self::VISION_BID];
    }

    #[DataProvider('rows')]
    public function testItAuthorsTheRateAndTheSeederKeepsTheRow(int $bid): void
    {
        $this->givenPreviousCatalogRow($bid);

        $this->runMigration();

        $this->assertCorrected($bid);
        $corrected = $this->fetchRow($bid);
        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame($corrected, $this->fetchRow($bid));
    }

    /**
     * The seeder keeps a row without a stored fingerprint as an operator's as
     * soon as it differs from the catalog, so only the migration reaches it.
     */
    public function testARowWithoutAFingerprintThatMatchesThePreviousSnapshotIsCorrected(): void
    {
        $this->givenPreviousCatalogRow(self::CHAT_BID);
        $this->edit("BJSON = JSON_REMOVE(BJSON, '$.__catalog_fingerprint')");

        $this->runMigration();

        $this->assertCorrected(self::CHAT_BID);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function operatorEdits(): iterable
    {
        yield 'name' => ["BNAME = 'Our Kimi'"];
        yield 'input price' => ['BPRICEIN = 3'];
        yield 'cache rate' => ["BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.5)"];
        yield 'description without a fingerprint' => ["BJSON = JSON_SET(JSON_REMOVE(BJSON, '$.__catalog_fingerprint'), '$.description', 'Our Kimi')"];
    }

    #[DataProvider('operatorEdits')]
    public function testARowAnOperatorEditedIsKept(string $edit): void
    {
        $this->givenPreviousCatalogRow(self::CHAT_BID);
        $this->edit($edit);
        $edited = $this->fetchRow(self::CHAT_BID);

        $this->runMigration();

        self::assertSame($edited, $this->fetchRow(self::CHAT_BID));
    }

    public function testAJsonEditAfterTheReadIsNotOverwritten(): void
    {
        $this->givenPreviousCatalogRow(self::CHAT_BID);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->edit("BJSON = JSON_SET(BJSON, '$.description', 'Our Kimi')");
        $edited = $this->fetchRow(self::CHAT_BID);

        $this->executeQueued($migration);

        self::assertSame($edited, $this->fetchRow(self::CHAT_BID));
    }

    public function testVisibilityFlagsSurviveTheCorrection(): void
    {
        $this->givenPreviousCatalogRow(self::CHAT_BID);
        $this->edit('BSELECTABLE = 0, BACTIVE = 0');

        $this->runMigration();

        $this->assertCorrected(self::CHAT_BID);
        $row = $this->fetchRow(self::CHAT_BID);
        self::assertSame(0, (int) $row['BSELECTABLE']);
        self::assertSame(0, (int) $row['BACTIVE']);
    }

    public function testItIsIdempotent(): void
    {
        $this->givenPreviousCatalogRow(self::CHAT_BID);

        $this->runMigration();
        $first = $this->fetchRow(self::CHAT_BID);
        $this->runMigration();

        self::assertSame($first, $this->fetchRow(self::CHAT_BID));
    }

    private function givenPreviousCatalogRow(int $bid): void
    {
        $previous = $this->catalogRow($bid);
        unset($previous['json']['cache_read_price_per_1M']);
        ModelCatalog::upsert($this->connection, $previous);
    }

    private function edit(string $set): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET '.$set.' WHERE BID = :id', ['id' => self::CHAT_BID]);
    }

    private function assertCorrected(int $bid): void
    {
        $catalogRow = $this->catalogRow($bid);
        $row = $this->fetchRow($bid);
        $json = json_decode((string) $row['BJSON'], true);
        self::assertIsArray($json);

        self::assertEqualsWithDelta(0.285, (float) $json['cache_read_price_per_1M'], 1e-9);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
        unset($json['__catalog_fingerprint']);
        self::assertSame($catalogRow['json'], $json, 'The snapshot must equal the catalog row.');
        self::assertEqualsWithDelta(2.85, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(14.25, (float) $row['BPRICEOUT'], 1e-9);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(int $bid): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BNAME, BPROVID, BPRICEIN, BPRICEOUT, BSELECTABLE, BACTIVE, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => $bid],
        );
        self::assertIsArray($row);

        return $row;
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

    /**
     * migrations/ is outside the composer autoload map — Doctrine discovers
     * these files by path at runtime, so the test has to load it itself.
     */
    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261222140000.php';

        return new Version20261222140000($this->connection, new NullLogger());
    }
}
