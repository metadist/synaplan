<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20260712130000;
use DoctrineMigrations\Version20260714120000;
use DoctrineMigrations\Version20270102130000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the repair of the Higgsfield rows two migrations of July 2026 froze
 * against the test database (#4147, item 11). Each case seeds a row as the
 * seed before July wrote it, runs the real July migration over it, then runs
 * this migration and ModelSeeder, inside a rolled-back transaction.
 */
final class Version20270102130000Test extends KernelTestCase
{
    private const FIRST_SEED_DESCRIPTION = 'Description of the first seed';

    private const SOUL = 300;
    private const REVE = 305;
    private const DOP_STANDARD = 302;
    private const KLING_PRO = 303;
    private const KLING_MASTER = 306;
    private const DOP_LITE = 307;
    private const DOP_TURBO = 308;

    /** What the seed before 2026-07-14 held per second of video. */
    private const SEEDED_PER_SECOND = [
        self::DOP_STANDARD => 0.50,
        self::KLING_PRO => 0.60,
        self::KLING_MASTER => 0.90,
        self::DOP_LITE => 0.25,
        self::DOP_TURBO => 0.35,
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
    public static function frozenRows(): iterable
    {
        yield 'Soul Standard: pricing_mode and mode_prices created' => [self::SOUL];
        yield 'Reve: pricing_mode and mode_prices created' => [self::REVE];
        yield 'DoP Standard: price per clip' => [self::DOP_STANDARD];
        yield 'Kling 2.1 Pro: price per clip' => [self::KLING_PRO];
        yield 'Kling 2.1 Master: price per clip' => [self::KLING_MASTER];
        yield 'DoP Lite: price per clip' => [self::DOP_LITE];
        yield 'DoP Turbo: price per clip' => [self::DOP_TURBO];
    }

    #[DataProvider('frozenRows')]
    public function testTheSeederManagesAFrozenRowAgain(int $bid): void
    {
        $this->givenFrozenInJuly($bid);
        self::assertSame(self::FIRST_SEED_DESCRIPTION, $this->seedAndRead($bid)['json']['description'], 'The seeder preserves the frozen row.');
        $frozen = $this->readRow($bid);

        $this->runMigration();

        $row = $this->readRow($bid);
        self::assertSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint']);
        // Only the fingerprint changed: no price and no other value is written here.
        unset($row['json']['__catalog_fingerprint'], $frozen['json']['__catalog_fingerprint']);
        self::assertSame($frozen, $row);

        // The next catalog change reaches the row.
        $seeded = $this->seedAndRead($bid);
        $catalogRow = $this->catalogRow($bid);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $seeded['json']['__catalog_fingerprint']);
        unset($seeded['json']['__catalog_fingerprint'], $seeded['json'][ModelCatalog::ORIGIN_KEY]);
        self::assertSame($catalogRow['json'], $seeded['json']);
        self::assertSame([(float) $catalogRow['priceIn'], (float) $catalogRow['priceOut']], [$seeded['priceIn'], $seeded['priceOut']]);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function editsAfterJuly(): iterable
    {
        yield 'admin renamed an image row' => [self::SOUL, "BNAME = 'Our Soul'"];
        yield 'admin changed the description of an image row' => [self::REVE, "BJSON = JSON_SET(BJSON, '$.description', 'Ours')"];
        yield 'admin set the per-image rate' => [self::SOUL, "BJSON = JSON_SET(BJSON, '$.mode_prices', JSON_OBJECT('output_cost_per_image', 0.07))"];
        yield 'admin set the per-image rate a fraction above the July price' => [self::SOUL, "BJSON = JSON_SET(BJSON, '$.mode_prices', JSON_OBJECT('output_cost_per_image', 0.0500007))"];
        yield 'admin added a second rate to mode_prices' => [self::REVE, "BJSON = JSON_SET(BJSON, '$.mode_prices.input_cost_per_image', 0.01)"];
        yield 'admin set the image price' => [self::REVE, 'BPRICEOUT = 0.08'];
        yield 'admin set the price of a clip' => [self::DOP_STANDARD, 'BPRICEOUT = 3'];
        yield 'admin set the price of a clip a fraction above the July price' => [self::DOP_STANDARD, 'BPRICEOUT = 2.5000007'];
        yield 'admin went back to a price per second of their own' => [self::KLING_PRO, "BOUTUNIT = 'per_second', BPRICEOUT = 0.70, BJSON = JSON_SET(BJSON, '$.pricing_mode', 'per_second')"];
        yield 'admin changed the pricing mode alone' => [self::KLING_MASTER, "BJSON = JSON_SET(BJSON, '$.pricing_mode', 'per_second')"];
        yield 'admin changed the default length of a clip' => [self::DOP_LITE, "BJSON = JSON_SET(BJSON, '$.default_duration', 10)"];
        yield 'admin changed the quality of a video row' => [self::DOP_TURBO, 'BQUALITY = 3'];
    }

    #[DataProvider('editsAfterJuly')]
    public function testAnAdministratorEditKeepsTheRowFrozen(int $bid, string $edit): void
    {
        $this->givenFrozenInJuly($bid);
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = :id', ['id' => $bid]);
        $before = $this->readRow($bid);

        $this->runMigration();

        self::assertSame($before, $this->readRow($bid));
        self::assertSame($before['json']['description'], $this->seedAndRead($bid)['json']['description']);
    }

    /** The edit was made before July: the stored fingerprint was never that of the row. */
    #[DataProvider('frozenRowOfEachKind')]
    public function testAnEditFromBeforeJulyKeepsTheRowFrozen(int $bid): void
    {
        $this->givenFrozenInJuly($bid, editBeforeJuly: "BNAME = 'Ours'");
        $before = $this->readRow($bid);

        $this->runMigration();

        self::assertSame($before, $this->readRow($bid));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function frozenRowOfEachKind(): iterable
    {
        yield 'an image row' => [self::SOUL];
        yield 'a video row' => [self::KLING_MASTER];
    }

    #[DataProvider('frozenRowOfEachKind')]
    public function testAChangeAfterTheReadIsNotStamped(int $bid): void
    {
        $this->givenFrozenInJuly($bid);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.description', 'edited after the read') WHERE BID = :id", ['id' => $bid]);

        $this->executeQueued($migration);

        $row = $this->readRow($bid);
        self::assertNotSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint']);
        self::assertSame('edited after the read', $this->seedAndRead($bid)['json']['description']);
    }

    /** The name's collation ignores case, the fingerprint does not: the rename stays the administrator's. */
    public function testACaseOnlyRenameAfterTheReadIsNotStamped(): void
    {
        $this->givenFrozenInJuly(self::REVE);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET BNAME = UPPER(BNAME) WHERE BID = :id', ['id' => self::REVE]);
        $renamed = $this->readRow(self::REVE);

        $this->executeQueued($migration);

        self::assertSame($renamed, $this->readRow(self::REVE));
        self::assertNotSame(ModelCatalog::fingerprint($renamed), $renamed['json']['__catalog_fingerprint']);
    }

    /**
     * The July migration wrote Higgsfield rows only. The same values on a row
     * of another service with that provider id are an administrator's.
     */
    public function testARowOfAnotherServiceIsNotStamped(): void
    {
        $seeded = $this->catalogRow(self::DOP_LITE);
        $seeded['service'] = 'OpenRouter';
        $seeded['priceOut'] = self::SEEDED_PER_SECOND[self::DOP_LITE];
        $seeded['outUnit'] = 'per_second';
        $seeded['json']['pricing_mode'] = 'per_second';
        ModelCatalog::upsert($this->connection, $seeded);
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BPRICEOUT = :perClip, BOUTUNIT = 'per_generation', BJSON = JSON_SET(BJSON, '$.pricing_mode', 'per_generation') WHERE BID = :id",
            ['perClip' => $this->catalogRow(self::DOP_LITE)['priceOut'], 'id' => self::DOP_LITE],
        );
        $before = $this->readRow(self::DOP_LITE);

        $this->runMigration();

        self::assertSame($before, $this->readRow(self::DOP_LITE));
    }

    public function testRowsTheCatalogAlreadyManagesAreNotWritten(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    public function testItIsIdempotent(): void
    {
        $this->givenFrozenInJuly(self::SOUL);
        $this->givenFrozenInJuly(self::DOP_STANDARD);
        $this->runMigration();
        $first = [$this->readRow(self::SOUL), $this->readRow(self::DOP_STANDARD)];

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
        self::assertSame($first, [$this->readRow(self::SOUL), $this->readRow(self::DOP_STANDARD)]);
    }

    /**
     * The row as the seed before July wrote it, with a description the catalog
     * changed since, then the July migration itself.
     */
    private function givenFrozenInJuly(int $bid, ?string $editBeforeJuly = null): void
    {
        $seeded = $this->catalogRow($bid);
        $seeded['json']['description'] = self::FIRST_SEED_DESCRIPTION;
        if (isset(self::SEEDED_PER_SECOND[$bid])) {
            $seeded['priceOut'] = self::SEEDED_PER_SECOND[$bid];
            $seeded['outUnit'] = 'per_second';
            $seeded['json']['pricing_mode'] = 'per_second';
        } else {
            unset($seeded['json']['pricing_mode'], $seeded['json']['mode_prices']);
        }
        ModelCatalog::upsert($this->connection, $seeded);
        if (null !== $editBeforeJuly) {
            $this->connection->executeStatement('UPDATE BMODELS SET '.$editBeforeJuly.' WHERE BID = :id', ['id' => $bid]);
        }

        if (isset(self::SEEDED_PER_SECOND[$bid])) {
            require_once dirname(__DIR__, 2).'/migrations/Version20260714120000.php';
            $this->execute(new Version20260714120000($this->connection, new NullLogger()));
        } else {
            require_once dirname(__DIR__, 2).'/migrations/Version20260712130000.php';
            $this->execute(new Version20260712130000($this->connection, new NullLogger()));
        }

        $row = $this->readRow($bid);
        $catalogRow = $this->catalogRow($bid);
        self::assertSame($catalogRow['json']['pricing_mode'], $row['json']['pricing_mode'] ?? null, 'The July migration wrote the pricing mode the catalog holds today.');
        self::assertSame([(float) $catalogRow['priceOut'], $catalogRow['outUnit']], [$row['priceOut'], $row['outUnit']], 'The July migration wrote the price the catalog holds today.');
        self::assertNotSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint'], 'The July migration froze the row.');
    }

    /**
     * @return array<string, mixed>
     */
    private function seedAndRead(int $bid): array
    {
        self::getContainer()->get(ModelSeeder::class)->seed();

        return $this->readRow($bid);
    }

    /**
     * The row in catalog shape, as ModelSeeder reads it.
     *
     * @return array<string, mixed>
     */
    private function readRow(int $bid): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => $bid],
        );
        self::assertIsArray($row);
        $json = json_decode((string) $row['BJSON'], true);
        self::assertIsArray($json);

        return [
            'service' => (string) $row['BSERVICE'],
            'name' => (string) $row['BNAME'],
            'tag' => (string) $row['BTAG'],
            'providerId' => (string) $row['BPROVID'],
            'priceIn' => (float) $row['BPRICEIN'],
            'inUnit' => (string) $row['BINUNIT'],
            'priceOut' => (float) $row['BPRICEOUT'],
            'outUnit' => (string) $row['BOUTUNIT'],
            'quality' => (float) $row['BQUALITY'],
            'rating' => (float) $row['BRATING'],
            'json' => $json,
        ];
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
        $this->execute($this->loadMigration());
    }

    private function execute(AbstractMigration $migration): void
    {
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
        require_once dirname(__DIR__, 2).'/migrations/Version20270102130000.php';

        return new Version20270102130000($this->connection, new NullLogger());
    }
}
