<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the Grok Imagine Image Pro price correction against the test
 * database (#4029). Each case seeds the row the way ModelSeeder did before
 * the correction, inside a rolled-back transaction, then applies the edit an
 * operator might have made.
 */
final class Version20261224100000Test extends KernelTestCase
{
    private const BID = 318;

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

    public function testAnInstallAtTheOldPriceEndsOnTheNewPriceAndKeepsFollowingTheCatalog(): void
    {
        $this->givenPreviousCatalogRow();

        $this->runMigration();

        $this->assertCorrected();
        $corrected = $this->fetchRow();
        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame($corrected, $this->fetchRow(), 'The seeder has nothing left to change.');

        // The next catalog change still reaches the row.
        $next = $this->catalogRow();
        $next['json']['description'] = 'A later catalog description';
        ModelCatalog::upsert($this->connection, $next);
        self::assertSame('A later catalog description', json_decode((string) $this->fetchRow()['BJSON'], true)['description']);
    }

    /**
     * The seeder keeps a row without a stored fingerprint as an operator's as
     * soon as it differs from the catalog, so only the migration reaches it.
     */
    public function testARowWithoutAFingerprintIsCorrected(): void
    {
        $this->givenPreviousCatalogRow();
        $this->edit("BJSON = JSON_REMOVE(BJSON, '$.__catalog_fingerprint')");
        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertEqualsWithDelta(0.05, (float) $this->fetchRow()['BPRICEOUT'], 1e-9, 'The seeder must not manage this row, else the case is void.');

        $this->runMigration();

        $this->assertCorrected();
    }

    /** A managed row an older catalog version wrote is the catalog's, whatever it says. */
    public function testAManagedRowOfAnOlderCatalogVersionIsCorrected(): void
    {
        $older = $this->previousCatalogRow();
        $older['json']['description'] = 'An older catalog description';
        ModelCatalog::upsert($this->connection, $older);

        $this->runMigration();

        $this->assertCorrected();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function operatorEdits(): iterable
    {
        yield 'name' => ["BNAME = 'Our Grok'"];
        yield 'price' => ['BPRICEOUT = 0.08'];
        yield 'price of a resolution' => ["BJSON = JSON_SET(BJSON, '$.resolution_prices.\"2k\"', 0.09)"];
        yield 'default resolution' => ["BJSON = JSON_SET(BJSON, '$.default_resolution', '2k')"];
        yield 'a fingerprint of another row' => ["BJSON = JSON_SET(BJSON, '$.__catalog_fingerprint', 'other')"];
        yield 'description without a fingerprint' => ["BJSON = JSON_SET(JSON_REMOVE(BJSON, '$.__catalog_fingerprint'), '$.description', 'Our Grok')"];
    }

    #[DataProvider('operatorEdits')]
    public function testARowAnOperatorEditedIsKept(string $edit): void
    {
        $this->givenPreviousCatalogRow();
        $this->edit($edit);
        $edited = $this->fetchRow();

        $this->runMigration();

        self::assertSame($edited, $this->fetchRow());
    }

    /**
     * Nothing but the migration writes a row without a fingerprint, so an
     * administrator's open price keeps it, through the seed that follows too.
     */
    public function testARowWithoutAFingerprintAndAnAdministratorsOpenPriceIsKept(): void
    {
        $this->givenPreviousCatalogRow();
        $this->edit("BJSON = JSON_REMOVE(BJSON, '$.__catalog_fingerprint')");
        $this->givenAnAdministratorsOpenPrice();
        $before = $this->fetchRow();

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($before, $this->fetchRow());
    }

    /**
     * A row whose fingerprint matches is the catalog's by the seeder's rule:
     * the seed writes the catalog row whatever the price history says. The
     * migration writes the same row and does not pretend to keep it.
     */
    public function testAManagedRowFollowsTheCatalogAlsoWithAnAdministratorsOpenPrice(): void
    {
        $this->givenPreviousCatalogRow();
        $this->givenAnAdministratorsOpenPrice();

        $this->runMigration();

        $this->assertCorrected();
        $corrected = $this->fetchRow();
        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame($corrected, $this->fetchRow());
    }

    /** The name's collation ignores case; a rename that changes only the case stays the operator's. */
    public function testACaseOnlyRenameAfterTheReadIsNotOverwritten(): void
    {
        $this->givenPreviousCatalogRow();
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->edit('BNAME = UPPER(BNAME)');
        $renamed = $this->fetchRow();

        $this->executeQueued($migration);

        self::assertSame($renamed, $this->fetchRow());
    }

    public function testAnEditAfterTheReadIsNotOverwritten(): void
    {
        $this->givenPreviousCatalogRow();
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->edit("BJSON = JSON_SET(BJSON, '$.description', 'Our Grok')");
        $edited = $this->fetchRow();

        $this->executeQueued($migration);

        self::assertSame($edited, $this->fetchRow());
    }

    /**
     * MariaDB creates a JSON column as `utf8mb4_bin`; an older install may hold
     * BJSON as text in the table's own collation, which ignores case. The guard
     * compares bytes whatever the column says.
     */
    public function testACaseOnlyEditOfTheJsonAfterTheReadIsNotOverwritten(): void
    {
        $this->givenPreviousCatalogRow();
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $queued = $migration->getSql();
        self::assertNotSame([], $queued);
        foreach ($queued as $query) {
            self::assertStringContainsString('BINARY BJSON = :prevJson', $query->getStatement());
        }
        $this->edit("BJSON = JSON_SET(BJSON, '$.description', UPPER(JSON_VALUE(BJSON, '$.description')))");
        $edited = $this->fetchRow();

        $this->executeQueued($migration);

        self::assertSame($edited, $this->fetchRow());
    }

    /**
     * A price that moved by less than 0.000001 is still another price for
     * the fingerprint once its sixth decimal changes.
     *
     * @return iterable<string, array{string}>
     */
    public static function smallEditsAfterTheRead(): iterable
    {
        yield 'the output price' => ['BPRICEOUT = BPRICEOUT + 0.0000007'];
        yield 'the input price' => ['BPRICEIN = BPRICEIN + 0.0000007'];
        yield 'the quality' => ['BQUALITY = BQUALITY - 0.0000007'];
        yield 'the rating' => ['BRATING = BRATING + 0.0000007'];
    }

    #[DataProvider('smallEditsAfterTheRead')]
    public function testAPriceEditBelowOneMillionthAfterTheReadIsNotOverwritten(string $edit): void
    {
        $this->givenPreviousCatalogRow();
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->edit($edit);
        $edited = $this->fetchRow();

        $this->executeQueued($migration);

        self::assertSame($edited, $this->fetchRow());
    }

    public function testVisibilityFlagsSurviveTheCorrection(): void
    {
        $this->givenPreviousCatalogRow();
        $this->edit('BSELECTABLE = 0, BACTIVE = 0');

        $this->runMigration();

        $this->assertCorrected();
        $row = $this->fetchRow();
        self::assertSame(0, (int) $row['BSELECTABLE']);
        self::assertSame(0, (int) $row['BACTIVE']);
    }

    /** A row seeded under another id keeps the mark of the catalog id it came from. */
    public function testTheMarkOfTheCatalogIdStaysOnTheRow(): void
    {
        $this->givenPreviousCatalogRow();
        $this->edit("BJSON = JSON_SET(BJSON, '$.__catalog_id', 318)");

        $this->runMigration();

        $this->assertCorrected();
        self::assertSame(318, json_decode((string) $this->fetchRow()['BJSON'], true)['__catalog_id'] ?? null);
    }

    public function testACorrectedRowIsNotWrittenAgain(): void
    {
        $this->givenPreviousCatalogRow();
        $this->runMigration();
        $first = $this->fetchRow();

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
        self::assertSame($first, $this->fetchRow());
    }

    public function testAFreshInstallIsNotWritten(): void
    {
        ModelCatalog::upsert($this->connection, $this->catalogRow());

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    private function givenAnAdministratorsOpenPrice(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."VALUES (:id, 0, '-', 0.05, 'perpic', NULL, 'admin', '2026-12-01 00:00:00', NULL, '2026-12-01 00:00:00')",
            ['id' => self::BID],
        );
    }

    private function givenPreviousCatalogRow(): void
    {
        ModelCatalog::upsert($this->connection, $this->previousCatalogRow());
        self::assertEqualsWithDelta(0.05, (float) $this->fetchRow()['BPRICEOUT'], 1e-9);
    }

    /**
     * The row as ModelCatalog authored it until 2026-12-24.
     *
     * @return array<string, mixed>
     */
    private function previousCatalogRow(): array
    {
        $previous = $this->catalogRow();
        $previous['priceOut'] = 0.05;
        $previous['json']['description'] = 'xAI Grok Imagine Image Pro - higher-fidelity text-to-image. 1K: $0.05, 2K: $0.07 per image.';
        $previous['json']['mode_prices'] = ['output_cost_per_image' => 0.05];
        $previous['json']['resolution_prices'] = ['1k' => 0.05, '2k' => 0.07];

        return $previous;
    }

    private function edit(string $set): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET '.$set.' WHERE BID = :id', ['id' => self::BID]);
    }

    private function assertCorrected(): void
    {
        $catalogRow = $this->catalogRow();
        $row = $this->fetchRow();
        $json = json_decode((string) $row['BJSON'], true);
        self::assertIsArray($json);

        self::assertEqualsWithDelta(0.04, (float) $row['BPRICEOUT'], 1e-9);
        self::assertEqualsWithDelta(0.0, (float) $row['BPRICEIN'], 1e-9);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
        unset($json['__catalog_fingerprint'], $json[ModelCatalog::ORIGIN_KEY]);
        self::assertSame($catalogRow['json'], $json, 'The snapshot must equal the catalog row.');
        self::assertSame(['1k' => 0.04, '2k' => 0.06], $json['resolution_prices']);
        self::assertSame(['output_cost_per_image' => 0.04], $json['mode_prices']);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BNAME, BPROVID, BPRICEIN, BPRICEOUT, BSELECTABLE, BACTIVE, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => self::BID],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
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

    /**
     * migrations/ is outside the composer autoload map — Doctrine discovers
     * these files by path at runtime, so the test has to load it itself.
     */
    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261224100000.php';

        return new \DoctrineMigrations\Version20261224100000($this->connection, new NullLogger());
    }
}
