<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the Kimi K2.6 cache-read correction against the test database. Each
 * case seeds the row the way ModelSeeder did, either before this correction or
 * before the DeepInfra pin of 2026-07-13, inside a rolled-back transaction, then
 * applies the edit an operator might have made.
 */
final class Version20261222180000Test extends KernelTestCase
{
    private const CHAT_BID = 202;
    private const VISION_BID = 203;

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
     * Version20260713190000 changed the row and kept its fingerprint, so the
     * seeder takes it for an operator's edit. Only the migration reaches it.
     */
    #[DataProvider('rows')]
    public function testARowThePinFrozeIsCorrectedAndManagedAgain(int $bid): void
    {
        $this->givenRowThePinFroze($bid);
        $frozen = $this->fetchRow($bid);
        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame($frozen, $this->fetchRow($bid), 'The seeder must not manage this row, else the case is void.');

        $this->runMigration();

        $this->assertCorrected($bid);
        $corrected = $this->fetchRow($bid);
        self::getContainer()->get(ModelSeeder::class)->seed();
        self::assertSame($corrected, $this->fetchRow($bid));
    }

    #[DataProvider('operatorEdits')]
    public function testAFrozenRowAnOperatorEditedIsKept(string $edit): void
    {
        $this->givenRowThePinFroze(self::CHAT_BID);
        $this->edit($edit);
        $edited = $this->fetchRow(self::CHAT_BID);

        $this->runMigration();

        self::assertSame($edited, $this->fetchRow(self::CHAT_BID));
    }

    /**
     * The seeder keeps a row without a stored fingerprint as an operator's as
     * soon as it differs from the catalog, so only the migration reaches it.
     */
    #[TestWith([false], 'previous snapshot')]
    #[TestWith([true], 'seeded before the pin')]
    public function testARowWithoutAFingerprintIsCorrected(bool $beforeThePin): void
    {
        $beforeThePin ? $this->givenRowThePinFroze(self::CHAT_BID) : $this->givenPreviousCatalogRow(self::CHAT_BID);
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
        yield 'input price' => ['BPRICEIN = 1'];
        yield 'cache rate' => ["BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.5)"];
        yield 'a fingerprint of neither state' => ["BJSON = JSON_SET(BJSON, '$.__catalog_fingerprint', 'other')"];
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

    /**
     * The row as the catalog seeded it from 2026-04-23 on, then changed by the
     * real pin migration and the tool_use append after it.
     */
    private function givenRowThePinFroze(int $bid): void
    {
        $json = match ($bid) {
            self::CHAT_BID => [
                'description' => 'Kimi K2.6 via HuggingFace - 1T parameter MoE (32B active) flagship for long-horizon coding, agentic workflows, and reasoning. 262K context. Routed through HF Inference Providers.',
                'max_tokens' => 16384,
                'params' => ['model' => 'moonshotai/Kimi-K2.6'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '262144', 'max_output' => '16384', 'routed_via' => 'huggingface'],
            ],
            self::VISION_BID => [
                'description' => 'Kimi K2.6 via HuggingFace for image analysis and vision tasks. Flagship multimodal Kimi model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'moonshotai/Kimi-K2.6'],
                'meta' => ['supports_images' => true, 'routed_via' => 'huggingface'],
            ],
            default => self::fail('No version of BID '.$bid.' from before the pin'),
        };
        ModelCatalog::upsert($this->connection, [
            'providerId' => 'moonshotai/Kimi-K2.6',
            'priceIn' => 0.60,
            'priceOut' => 3.00,
            'json' => $json,
        ] + $this->catalogRow($bid));

        $this->runMigration('Version20260713190000');
        $this->runMigration('Version20260902120000');
        $this->runMigration('Version20261209160000');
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

        self::assertEqualsWithDelta(0.15, (float) $json['cache_read_price_per_1M'], 1e-9);
        self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
        unset($json['__catalog_fingerprint']);
        self::assertSame($catalogRow['json'], $json, 'The snapshot must equal the catalog row.');
        self::assertSame('moonshotai/Kimi-K2.6:deepinfra', $row['BPROVID']);
        self::assertEqualsWithDelta(0.75, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta(3.50, (float) $row['BPRICEOUT'], 1e-9);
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

    private function runMigration(string $version = 'Version20261222180000'): void
    {
        $migration = $this->loadMigration($version);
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
    private function loadMigration(string $version = 'Version20261222180000'): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
        $class = 'DoctrineMigrations\\'.$version;
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        return $migration;
    }
}
