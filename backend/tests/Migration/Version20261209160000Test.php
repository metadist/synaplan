<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20260902120000;
use DoctrineMigrations\Version20261209160000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the repair of rows the `tool_use` append froze against the test
 * database. Each case seeds a row as its first seed wrote it, runs the real
 * Version20260902120000 append over it, then runs this migration and
 * ModelSeeder, inside a rolled-back transaction.
 */
final class Version20261209160000Test extends KernelTestCase
{
    private const FIRST_SEED_DESCRIPTION = 'Description of the first seed';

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
     * Groq qwen had no `features` key, so the append created it, or an empty
     * list it appended to. The Anthropic row listed vision and reasoning, so
     * `tool_use` went to the end.
     *
     * @return iterable<string, array{int, bool}>
     */
    public static function frozenRows(): iterable
    {
        yield 'features key created' => [324, false];
        yield 'tool_use appended to an empty list' => [324, true];
        yield 'tool_use appended to a list' => [238, false];
    }

    #[DataProvider('frozenRows')]
    public function testTheSeederManagesAFrozenRowAgain(int $bid, bool $emptyList): void
    {
        $this->givenFrozenByTheAppend($bid, $emptyList);
        self::assertSame(self::FIRST_SEED_DESCRIPTION, $this->seedAndRead($bid)['json']['description']);

        $this->runMigration();

        $row = $this->readRow($bid);
        self::assertSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint']);
        $seeded = $this->seedAndRead($bid);
        $catalogRow = $this->catalogRow($bid);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $seeded['json']['__catalog_fingerprint']);
        unset($seeded['json']['__catalog_fingerprint']);
        self::assertSame($catalogRow['json'], $seeded['json']);
        self::assertContains('tool_use', $seeded['json']['features']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function editsAfterTheAppend(): iterable
    {
        yield 'admin renamed it' => ["BNAME = 'Our model'"];
        yield 'admin changed max_tokens' => ["BJSON = JSON_SET(BJSON, '$.max_tokens', 1024)"];
        yield 'price sync wrote it' => ["BPRICEIN = BPRICEIN + 1, BJSON = JSON_SET(BJSON, '$.pricing_mode', 'per_token')"];
    }

    #[DataProvider('editsAfterTheAppend')]
    public function testAnyOtherChangeKeepsTheRowFrozen(string $edit): void
    {
        $this->givenFrozenByTheAppend(238);
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = 238');
        $before = $this->readRow(238);

        $this->runMigration();

        self::assertSame($before, $this->readRow(238));
        self::assertSame(self::FIRST_SEED_DESCRIPTION, $this->seedAndRead(238)['json']['description']);
    }

    public function testAChangeAfterTheReadIsNotStamped(): void
    {
        $this->givenFrozenByTheAppend(324);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement("UPDATE BMODELS SET BJSON = JSON_SET(BJSON, '$.description', 'edited after the read') WHERE BID = 324");

        $this->executeQueued($migration);

        $row = $this->readRow(324);
        self::assertNotSame(ModelCatalog::fingerprint($row), $row['json']['__catalog_fingerprint']);
        self::assertSame('edited after the read', $this->seedAndRead(324)['json']['description']);
    }

    public function testRowsTheCatalogAlreadyManagesAreNotWritten(): void
    {
        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
    }

    public function testItIsIdempotent(): void
    {
        $this->givenFrozenByTheAppend(238);
        $this->runMigration();
        $first = $this->readRow(238);

        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
        self::assertSame($first, $this->readRow(238));
    }

    /**
     * The row as a seed before 2026-09-02 wrote it: without `tool_use` and
     * with a description the catalog changed since. Then the append itself.
     */
    private function givenFrozenByTheAppend(int $bid, bool $emptyList = false): void
    {
        $seeded = $this->catalogRow($bid);
        $seeded['json']['description'] = self::FIRST_SEED_DESCRIPTION;
        $features = array_values(array_diff($seeded['json']['features'], ['tool_use']));
        if ([] === $features && !$emptyList) {
            unset($seeded['json']['features']);
        } else {
            $seeded['json']['features'] = $features;
        }
        ModelCatalog::upsert($this->connection, $seeded);

        require_once dirname(__DIR__, 2).'/migrations/Version20260902120000.php';
        $append = new Version20260902120000($this->connection, new NullLogger());
        $append->up(new Schema());
        $this->executeQueued($append);

        $row = $this->readRow($bid);
        self::assertContains('tool_use', $row['json']['features']);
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
        require_once dirname(__DIR__, 2).'/migrations/Version20261209160000.php';

        return new Version20261209160000($this->connection, new NullLogger());
    }
}
