<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20260712130000;
use DoctrineMigrations\Version20260713190000;
use DoctrineMigrations\Version20260902120000;
use DoctrineMigrations\Version20261224090000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the repair of the rows the July 2026 price migration froze against
 * the test database (#4077). Each case seeds a row as a seed before
 * 2026-07-13 wrote it, runs the real Version20260713190000 over it (and the
 * real `tool_use` append over a chat row), then runs this migration and
 * ModelSeeder, inside a rolled-back transaction. A TheHive row seeded before
 * 2026-07-12 gets the real Version20260712130000 first, which wrote the same
 * rows a day earlier.
 */
final class Version20261224090000Test extends KernelTestCase
{
    private const FIRST_SEED_DESCRIPTION = 'Description of the first seed';

    private const WHISPER = 21;
    private const WHISPER_TURBO = 50;
    private const VOXTRAL = 246;
    private const FLUX_SCHNELL = 130;
    private const SDXL_ENHANCED = 133;
    private const SONNET_CHAT = 249;
    private const SONNET_VISION = 250;

    /** What the seed before July held and the July migration replaced. */
    private const SEEDED_IMAGE_PRICES = [self::FLUX_SCHNELL => 0.01, self::SDXL_ENHANCED => 0.05];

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
     * One row or more per kind of change the July migration made.
     *
     * @return iterable<string, array{0: int, 1?: bool}>
     */
    public static function frozenRows(): iterable
    {
        yield 'Groq Whisper: pricing_mode created' => [self::WHISPER];
        yield 'Groq Whisper Turbo: pricing_mode created' => [self::WHISPER_TURBO];
        yield 'Voxtral: pricing_mode created' => [self::VOXTRAL];
        yield 'TheHive Flux Schnell: price and mode_prices replaced' => [self::FLUX_SCHNELL];
        yield 'TheHive SDXL Enhanced: price and mode_prices replaced' => [self::SDXL_ENHANCED];
        yield 'TheHive Flux Schnell seeded before July 12: pricing_mode and mode_prices created' => [self::FLUX_SCHNELL, true];
        yield 'TheHive SDXL Enhanced seeded before July 12: pricing_mode and mode_prices created' => [self::SDXL_ENHANCED, true];
        yield 'Claude Sonnet 5 vision: repriced' => [self::SONNET_VISION];
        yield 'Claude Sonnet 5 chat: repriced, then tool_use appended' => [self::SONNET_CHAT];
    }

    #[DataProvider('frozenRows')]
    public function testTheSeederManagesAFrozenRowAgain(int $bid, bool $seededBeforeJuly12 = false): void
    {
        $this->givenFrozenInJuly($bid, seededBeforeJuly12: $seededBeforeJuly12);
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

    /** An older seed wrote no `mode_prices` on a TheHive row, so the July migration created the key. */
    public function testATheHiveRowWithoutModePricesBeforeJulyIsRestamped(): void
    {
        $this->givenFrozenInJuly(self::FLUX_SCHNELL, withModePrices: false);

        $this->runMigration();

        $row = $this->readRow(self::FLUX_SCHNELL);
        self::assertSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint']);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function editsAfterJuly(): iterable
    {
        yield 'admin renamed a transcription row' => [self::WHISPER, "BNAME = 'Our Whisper'"];
        yield 'admin changed the description of a transcription row' => [self::VOXTRAL, "BJSON = JSON_SET(BJSON, '$.description', 'Ours')"];
        yield 'admin set an image price' => [self::FLUX_SCHNELL, "BPRICEOUT = 0.005, BJSON = JSON_SET(BJSON, '$.mode_prices', JSON_OBJECT('output_cost_per_image', 0.005))"];
        // Closer to the July price than a rounding step of the fingerprint, and still another price.
        yield 'admin set an image price a fraction above the July price' => [self::FLUX_SCHNELL, 'BPRICEOUT = 0.0030007'];
        yield 'admin set the per-image rate a fraction above the July price' => [self::FLUX_SCHNELL, "BJSON = JSON_SET(BJSON, '$.mode_prices', JSON_OBJECT('output_cost_per_image', 0.0030007))"];
        yield 'admin set the price of the vision row a fraction above the July price' => [self::SONNET_VISION, 'BPRICEIN = 2.0000007'];
        yield 'admin changed the size of an image row' => [self::SDXL_ENHANCED, "BJSON = JSON_SET(BJSON, '$.params.width', 512)"];
        yield 'admin changed max_tokens of the chat row' => [self::SONNET_CHAT, "BJSON = JSON_SET(BJSON, '$.max_tokens', 1024)"];
        yield 'admin set the price of the vision row' => [self::SONNET_VISION, 'BPRICEIN = 2.5'];
        yield 'price sync wrote the vision row' => [self::SONNET_VISION, "BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.2)"];
        yield 'admin changed the quality of the vision row' => [self::SONNET_VISION, 'BQUALITY = 3'];
    }

    /** A row frozen since 2026-07-12 is rewound past both migrations, and an edit still keeps it. */
    public function testAnEditOfARowSeededBeforeJuly12KeepsItFrozen(): void
    {
        $this->givenFrozenInJuly(self::FLUX_SCHNELL, seededBeforeJuly12: true);
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.params.width', 512) WHERE BID = :id", ['id' => self::FLUX_SCHNELL]);
        $before = $this->readRow(self::FLUX_SCHNELL);

        $this->runMigration();

        self::assertSame($before, $this->readRow(self::FLUX_SCHNELL));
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
    public function testAnEditFromBeforeJulyKeepsTheRowFrozen(): void
    {
        $this->givenFrozenInJuly(self::SONNET_VISION, editBeforeJuly: "BNAME = 'Our Sonnet'");
        $before = $this->readRow(self::SONNET_VISION);

        $this->runMigration();

        self::assertSame($before, $this->readRow(self::SONNET_VISION));
    }

    public function testAChangeAfterTheReadIsNotStamped(): void
    {
        $this->givenFrozenInJuly(self::WHISPER);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.description', 'edited after the read') WHERE BID = :id", ['id' => self::WHISPER]);

        $this->executeQueued($migration);

        $row = $this->readRow(self::WHISPER);
        self::assertNotSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint']);
        self::assertSame('edited after the read', $this->seedAndRead(self::WHISPER)['json']['description']);
    }

    /** A price that moved by less than 0.000001 is another price for the fingerprint once its sixth decimal changes. */
    public function testAPriceChangeBelowOneMillionthAfterTheReadIsNotStamped(): void
    {
        $this->givenFrozenInJuly(self::WHISPER);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET BPRICEIN = BPRICEIN + 0.0000007 WHERE BID = :id', ['id' => self::WHISPER]);
        $edited = $this->readRow(self::WHISPER);

        $this->executeQueued($migration);

        self::assertSame($edited, $this->readRow(self::WHISPER));
    }

    /** The name's collation ignores case, the fingerprint does not: the rename stays the administrator's. */
    public function testACaseOnlyRenameAfterTheReadIsNotStamped(): void
    {
        $this->givenFrozenInJuly(self::WHISPER);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET BNAME = UPPER(BNAME) WHERE BID = :id', ['id' => self::WHISPER]);
        $renamed = $this->readRow(self::WHISPER);

        $this->executeQueued($migration);

        self::assertSame($renamed, $this->readRow(self::WHISPER));
        self::assertNotSame(ModelCatalog::fingerprint($renamed), $renamed['json']['__catalog_fingerprint']);
    }

    /** An edit that only changes the case of a letter inside BJSON is still an edit. */
    public function testACaseOnlyEditOfTheJsonAfterTheReadIsNotStamped(): void
    {
        $this->givenFrozenInJuly(self::WHISPER);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.description', UPPER(JSON_VALUE(BJSON, '$.description'))) WHERE BID = :id", ['id' => self::WHISPER]);
        $edited = $this->readRow(self::WHISPER);

        $this->executeQueued($migration);

        self::assertSame($edited, $this->readRow(self::WHISPER));
        self::assertNotSame(ModelCatalog::fingerprint($edited), $edited['json']['__catalog_fingerprint']);
    }

    /**
     * MariaDB creates a JSON column as `utf8mb4_bin`, an older install may hold
     * BJSON as text in the table's own collation, which ignores case. The guard
     * compares bytes whatever the column says.
     */
    public function testTheGuardComparesTheJsonByteForByteWhateverTheColumnCollationIs(): void
    {
        $this->givenFrozenInJuly(self::WHISPER);
        $migration = $this->loadMigration();
        $migration->up(new Schema());

        $queued = $migration->getSql();
        self::assertNotSame([], $queued);
        foreach ($queued as $query) {
            self::assertStringContainsString('BINARY BJSON = :prevJson', $query->getStatement());
        }
        $textColumn = "(SELECT CONVERT('{\"a\":\"B\"}' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS BJSON) AS legacy";
        $caseOnlyEdit = ['prevJson' => '{"a":"b"}'];
        self::assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT BJSON = :prevJson FROM '.$textColumn, $caseOnlyEdit),
            'a text column that ignores case reads a case-only edit as no edit'
        );
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT BINARY BJSON = :prevJson FROM '.$textColumn, $caseOnlyEdit));
    }

    public function testRowsTheCatalogAlreadyManagesAreNotWritten(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    public function testItIsIdempotent(): void
    {
        $this->givenFrozenInJuly(self::SONNET_CHAT);
        $this->runMigration();
        $first = $this->readRow(self::SONNET_CHAT);

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
        self::assertSame($first, $this->readRow(self::SONNET_CHAT));
    }

    /**
     * The row as a seed before 2026-07-13 wrote it, with a description the
     * catalog changed since, then the July migration itself, and for the chat
     * row the `tool_use` append of 2026-09-02.
     *
     * @param bool $seededBeforeJuly12 a TheHive row as a seed before 2026-07-12 wrote it, without `pricing_mode` and `mode_prices`: the July 12 migration created both
     */
    private function givenFrozenInJuly(int $bid, bool $withModePrices = true, ?string $editBeforeJuly = null, bool $seededBeforeJuly12 = false): void
    {
        $seeded = $this->catalogRow($bid);
        $seeded['json']['description'] = self::FIRST_SEED_DESCRIPTION;
        if (in_array($bid, [self::WHISPER, self::WHISPER_TURBO, self::VOXTRAL], true)) {
            unset($seeded['json']['pricing_mode']);
        }
        if (isset(self::SEEDED_IMAGE_PRICES[$bid])) {
            $seeded['priceOut'] = self::SEEDED_IMAGE_PRICES[$bid];
            $seeded['json']['mode_prices'] = ['output_cost_per_image' => self::SEEDED_IMAGE_PRICES[$bid]];
            if (!$withModePrices || $seededBeforeJuly12) {
                unset($seeded['json']['mode_prices']);
            }
            if ($seededBeforeJuly12) {
                unset($seeded['json']['pricing_mode']);
            }
        }
        if (in_array($bid, [self::SONNET_CHAT, self::SONNET_VISION], true)) {
            $seeded['priceIn'] = 3;
            $seeded['priceOut'] = 15;
        }
        if (self::SONNET_CHAT === $bid) {
            $seeded['json']['features'] = ['vision', 'reasoning'];
        }
        ModelCatalog::upsert($this->connection, $seeded);
        if (null !== $editBeforeJuly) {
            $this->connection->executeStatement('UPDATE BMODELS SET '.$editBeforeJuly.' WHERE BID = :id', ['id' => $bid]);
        }

        if ($seededBeforeJuly12) {
            require_once dirname(__DIR__, 2).'/migrations/Version20260712130000.php';
            $this->execute(new Version20260712130000($this->connection, new NullLogger()));
            $flagged = $this->readRow($bid);
            self::assertSame('per_image', $flagged['json']['pricing_mode'] ?? null);
            self::assertEquals(self::SEEDED_IMAGE_PRICES[$bid], $flagged['json']['mode_prices']['output_cost_per_image'] ?? null);
            self::assertNotSame(ModelCatalog::fingerprint($flagged), $flagged['json']['__catalog_fingerprint'], 'The July 12 migration froze the row.');
        }
        require_once dirname(__DIR__, 2).'/migrations/Version20260713190000.php';
        $this->execute(new Version20260713190000($this->connection, new NullLogger()));
        if (self::SONNET_CHAT === $bid) {
            require_once dirname(__DIR__, 2).'/migrations/Version20260902120000.php';
            $this->execute(new Version20260902120000($this->connection, new NullLogger()));
            self::assertSame(['vision', 'reasoning', 'tool_use'], $this->readRow($bid)['json']['features']);
        }

        $row = $this->readRow($bid);
        $catalogRow = $this->catalogRow($bid);
        self::assertSame([(float) $catalogRow['priceIn'], (float) $catalogRow['priceOut']], [$row['priceIn'], $row['priceOut']], 'The July migration wrote the price the catalog holds today.');
        self::assertNotSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint']);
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

    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261224090000.php';

        return new Version20261224090000($this->connection, new NullLogger());
    }
}
