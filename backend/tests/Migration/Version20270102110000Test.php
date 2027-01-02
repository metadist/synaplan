<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Seed\ModelSeeder;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20270102110000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Executes the Kimi K3.1 Pro price move against the test database. Each case
 * stores the previous price the way an install may still hold it, inside a
 * rolled-back transaction.
 */
final class Version20270102110000Test extends KernelTestCase
{
    private const CHAT_BID = 402;
    private const VISION_BID = 403;

    /** An id no catalog row names, for the installation that holds the row elsewhere. */
    private const OTHER_BID = 990402;

    /** One million input and one million output tokens at $2 / $10, and at $1 / $5. */
    private const PREVIOUS_TOTAL = '12.000000';
    private const CHARGED_TOTAL = '6.000000';

    private const RENAME = "BNAME = 'Our Kimi'";

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID IN (402, 403)');
        $this->givenPreviousRow(self::CHAT_BID);
        $this->givenPreviousRow(self::VISION_BID);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAManagedRowMovesAndTheSeederStillManagesIt(): void
    {
        $this->runMigration();

        foreach ([self::CHAT_BID, self::VISION_BID] as $bid) {
            $this->assertRowPrice($bid, 1.0, 5.0, 0.10);
            self::assertSame('Text of an earlier release', $this->json($bid)['description']);
        }

        self::getContainer()->get(ModelSeeder::class)->seed();

        foreach ([self::CHAT_BID, self::VISION_BID] as $bid) {
            $catalogRow = $this->catalogRow($bid);
            $json = $this->json($bid);
            self::assertSame(ModelCatalog::fingerprint($catalogRow), $json['__catalog_fingerprint'] ?? null);
            self::assertSame($catalogRow['json']['description'], $json['description']);
            $this->assertRowPrice($bid, 1.0, 5.0, 0.10);
        }
        $this->assertBills('model', self::CHARGED_TOTAL);
    }

    /**
     * The seeder leaves a row an administrator renamed as it is, price
     * included, so without the migration it would keep twice the provider's
     * price.
     */
    public function testARowAnAdministratorRenamedMovesAndKeepsItsName(): void
    {
        $this->edit(self::RENAME);
        $fingerprint = $this->json(self::CHAT_BID)['__catalog_fingerprint'];

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        self::assertSame('Our Kimi', $this->connection->fetchOne('SELECT BNAME FROM BMODELS WHERE BID = 402'));
        self::assertSame($fingerprint, $this->json(self::CHAT_BID)['__catalog_fingerprint']);
        $this->assertBills('model', self::CHARGED_TOTAL);
    }

    /**
     * The two earlier Kimi price migrations named BIDs. An installation that
     * holds the row under another id was not reached by them.
     */
    public function testARowUnderAnotherIdMoves(): void
    {
        $this->connection->executeStatement('DELETE FROM BUSELOG WHERE BMODEL_ID = 402');
        $this->connection->executeStatement('UPDATE BMODELS SET BID = :other WHERE BID = 402', ['other' => self::OTHER_BID]);

        $this->runMigration();

        $this->assertRowPrice(self::OTHER_BID, 1.0, 5.0, 0.10);
    }

    /**
     * An installation that comes from a release older than
     * BMODELS.BCATALOGKEY runs this migration before the seeder has given the
     * rows their key.
     */
    public function testARowSeededBeforeCatalogKeysMoves(): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = NULL WHERE BID IN (402, 403)');

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        $this->assertRowPrice(self::VISION_BID, 1.0, 5.0, 0.10);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function modelsAnAdministratorAdded(): iterable
    {
        yield 'the same task, written by hand' => ['chat', "JSON_REMOVE(BJSON, '$.__catalog_fingerprint')", false];
        yield 'the same task, written by hand, before catalog keys' => ['chat', "JSON_REMOVE(BJSON, '$.__catalog_fingerprint')", true];
        yield 'the same task, copied from the catalog row' => ['chat', 'BJSON', false];
        yield 'another task, copied from the catalog row' => ['analyze', 'BJSON', false];
        yield 'another task, copied from the catalog row, before catalog keys' => ['analyze', 'BJSON', true];
    }

    /**
     * A model an administrator added for the same provider id has no catalog
     * key. Its price is theirs, also when it is the previous catalog price.
     */
    #[DataProvider('modelsAnAdministratorAdded')]
    public function testAModelAnAdministratorAddedIsNotRepriced(string $tag, string $json, bool $beforeCatalogKeys): void
    {
        if ($beforeCatalogKeys) {
            $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = NULL WHERE BID IN (402, 403)');
        }
        $this->givenAModelAnAdministratorAdded($tag, $json);
        $before = $this->row(self::OTHER_BID);

        $this->runMigration();

        self::assertSame($before, $this->row(self::OTHER_BID));
        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
    }

    /**
     * The catalog row keeps its key when an administrator points it at
     * another partner. A copy of it for this partner is still theirs.
     */
    public function testACopyStaysTheirsWhileTheCatalogRowCallsAnotherPartner(): void
    {
        $this->givenAModelAnAdministratorAdded('chat', 'BJSON');
        $this->edit("BPROVID = 'moonshotai/Kimi-K3.1-Pro:baseten'");
        $before = [$this->row(self::OTHER_BID), $this->row(self::CHAT_BID)];

        $this->runMigration();

        self::assertSame($before, [$this->row(self::OTHER_BID), $this->row(self::CHAT_BID)]);
    }

    /** A row with the key of another catalog model is that model's, whatever it calls now. */
    public function testARowWithAnotherCatalogKeyIsNotRepriced(): void
    {
        $this->connection->executeStatement("UPDATE BMODELS SET BCATALOGKEY = 'huggingface:moonshotai/kimi-k3.1-pro-baseten:chat' WHERE BID = 402");
        $before = $this->row(self::CHAT_BID);

        $this->runMigration();

        self::assertSame($before, $this->row(self::CHAT_BID));
    }

    /**
     * @return iterable<string, array{string, float, float}>
     */
    public static function operatorPrices(): iterable
    {
        yield 'input price' => ['BPRICEIN = 3', 3.0, 10.0];
        yield 'output price' => ['BPRICEOUT = 12', 2.0, 12.0];
        yield 'unit' => ["BINUNIT = 'per1K'", 2.0, 10.0];
        yield 'another provider' => ["BSERVICE = 'OpenRouter'", 2.0, 10.0];
        yield 'another partner' => ["BPROVID = 'moonshotai/Kimi-K3.1-Pro:baseten'", 2.0, 10.0];
    }

    #[DataProvider('operatorPrices')]
    public function testAPriceThatIsNotThePreviousPriceIsKept(string $edit, float $in, float $out): void
    {
        $this->edit($edit);

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, $in, $out, 0.20);
    }

    public function testAnOperatorCacheRateIsKept(): void
    {
        $this->edit("BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.5)");

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.5);
    }

    /**
     * An administrator who set a price has an open interval of their own.
     * Billing reads it before the row, and it stays theirs. The seeder writes
     * the catalog price into the row it manages, as for every catalog change.
     */
    public function testAnAdministratorsPriceGoesOnBeingBilled(): void
    {
        $this->givenInterval('admin', 2.0, 10.0);
        $before = $this->intervals();

        $this->runMigration();

        self::assertSame($before, $this->intervals());
        $this->assertRowPrice(self::CHAT_BID, 2.0, 10.0, 0.20);
        $this->assertBills('history', self::PREVIOUS_TOTAL);

        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($before, $this->intervals());
        $this->assertBills('history', self::PREVIOUS_TOTAL);
    }

    /**
     * The seeder leaves a renamed row alone. With an administrator's price in
     * force it keeps showing the price that is billed.
     */
    public function testARenamedRowWithAnAdministratorsPriceKeepsShowingIt(): void
    {
        $this->edit(self::RENAME);
        $this->givenInterval('admin', 2.0, 10.0);
        $row = $this->row(self::CHAT_BID);
        $intervals = $this->intervals();

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($row, $this->row(self::CHAT_BID));
        self::assertSame($intervals, $this->intervals());
        $this->assertBills('history', self::PREVIOUS_TOTAL);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function managedAndRenamed(): iterable
    {
        yield 'a row the seeder manages' => [null];
        yield 'a row an administrator renamed' => [self::RENAME];
    }

    /**
     * No price sync writes these rows. Should an interval of one repeat the
     * previous price all the same, it ends with the move: billing would read
     * it before the row, and on a renamed row the seeder never ends it.
     */
    #[DataProvider('managedAndRenamed')]
    public function testAnIntervalThatRepeatsThePreviousPriceEndsWithTheMove(?string $edit): void
    {
        if (null !== $edit) {
            $this->edit($edit);
        }
        $this->givenInterval('litellm', 2.0, 10.0);
        $this->givenInterval('manual', 2.0, 10.0, unit: 'per1Mtokens', validTo: '2099-01-01 00:00:00');
        $this->givenInterval('litellm', 2.5, 11.0, validTo: '2026-12-01 00:00:00');
        $ended = $this->intervals()[2];
        $this->assertBills('history', self::PREVIOUS_TOTAL);

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        $intervals = $this->intervals();
        self::assertLessThanOrEqual(date('Y-m-d H:i:s'), $intervals[0]['BVALID_TO']);
        self::assertLessThanOrEqual(date('Y-m-d H:i:s'), $intervals[1]['BVALID_TO']);
        self::assertSame($ended, $intervals[2], 'An interval that ended is what earlier requests cost.');
        $this->assertBills('model', self::CHARGED_TOTAL);

        self::getContainer()->get(ModelSeeder::class)->seed();

        $this->assertBills('model', self::CHARGED_TOTAL);
    }

    /**
     * @return iterable<string, array{string, float, float, string}>
     */
    public static function otherPricesInForce(): iterable
    {
        yield 'another price' => ['litellm', 3.0, 12.0, 'per1M'];
        yield 'another output price' => ['litellm', 2.0, 12.0, 'per1M'];
        yield 'another unit' => ['litellm', 2.0, 10.0, 'per1K'];
        yield 'an administrator, in another spelling' => ['Admin', 2.0, 10.0, 'per1M'];
    }

    /**
     * A renamed row that is billed at another price than the previous one is
     * not the catalog's to correct: the row and the interval stay.
     */
    #[DataProvider('otherPricesInForce')]
    public function testARenamedRowBilledAtAnotherPriceStays(string $source, float $in, float $out, string $unit): void
    {
        $this->edit(self::RENAME);
        $this->givenInterval('litellm', 2.0, 10.0);
        $this->givenInterval($source, $in, $out, unit: $unit, validFrom: '2026-11-20 00:00:00');
        $row = $this->row(self::CHAT_BID);
        $intervals = $this->intervals();

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($row, $this->row(self::CHAT_BID));
        self::assertSame($intervals, $this->intervals());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function editsAfterTheRead(): iterable
    {
        yield 'input price' => ['BPRICEIN = 3'];
        yield 'output price' => ['BPRICEOUT = 12'];
        yield 'input unit' => ["BINUNIT = 'per1K'"];
        yield 'output unit' => ["BOUTUNIT = 'per1Mtokens'"];
        yield 'provider' => ["BSERVICE = 'OpenRouter'"];
        yield 'provider, in another case' => ["BSERVICE = 'huggingface'"];
        yield 'partner' => ["BPROVID = 'moonshotai/Kimi-K3.1-Pro:baseten'"];
        yield 'name' => [self::RENAME];
        yield 'name, in another case' => ['BNAME = UPPER(BNAME)'];
        yield 'task' => ["BTAG = 'analyze'"];
        yield 'quality' => ['BQUALITY = BQUALITY + 1'];
        yield 'rating' => ['BRATING = BRATING + 0.5'];
        yield 'description' => ["BJSON = JSON_SET(BJSON, '$.description', 'Ours')"];
        yield 'cached-input rate' => ["BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', 0.5)"];
    }

    /**
     * The statements run after up() has read the rows. An edit that lands in
     * between is not written over, and the interval of that row stays.
     */
    #[DataProvider('editsAfterTheRead')]
    public function testAnEditAfterTheReadIsNotOverwritten(string $edit): void
    {
        $this->givenInterval('litellm', 2.0, 10.0);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->edit($edit);
        $row = $this->row(self::CHAT_BID);
        $intervals = $this->intervals();

        $this->executeQueued($migration);

        self::assertSame($row, $this->row(self::CHAT_BID));
        self::assertSame($intervals, $this->intervals());
        $this->assertRowPrice(self::VISION_BID, 1.0, 5.0, 0.10);
    }

    /**
     * Only the prices and the fingerprint are written. Every other value of
     * BJSON is stored as it was, an empty object as an object.
     */
    #[DataProvider('managedAndRenamed')]
    public function testEveryOtherValueOfTheJsonStaysAsItIsStored(?string $edit): void
    {
        $this->edit("BJSON = JSON_SET(BJSON, '$.meta', JSON_OBJECT(), '$.voices', JSON_ARRAY(), '$.limits', JSON_OBJECT('rpm', 1.0, 'note', 'a/b ü'))");
        if (null === $edit) {
            $row = $this->row(self::CHAT_BID);
            $this->edit('BJSON = :json', ['json' => json_encode(['__catalog_fingerprint' => $this->fingerprintOf($row)] + $this->json(self::CHAT_BID))]);
            $this->edit("BJSON = JSON_SET(BJSON, '$.meta', JSON_OBJECT())");
        } else {
            $this->edit($edit);
        }
        $before = json_decode((string) $this->row(self::CHAT_BID)['BJSON'], false);
        self::assertInstanceOf(\stdClass::class, $before);

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        $after = json_decode((string) $this->row(self::CHAT_BID)['BJSON'], false);
        self::assertInstanceOf(\stdClass::class, $after);
        self::assertInstanceOf(\stdClass::class, $after->meta);
        self::assertSame([], $after->voices);
        self::assertSame(array_keys(get_object_vars($before)), array_keys(get_object_vars($after)));
        $before->cache_read_price_per_1M = 0.10;
        if (null === $edit) {
            self::assertSame($this->fingerprintOf($this->row(self::CHAT_BID)), $after->__catalog_fingerprint);
            unset($before->__catalog_fingerprint, $after->__catalog_fingerprint);
        }
        self::assertEquals($before, $after);
    }

    public function testItIsIdempotent(): void
    {
        $this->givenInterval('litellm', 2.0, 10.0);
        $this->runMigration();
        $first = [$this->row(self::CHAT_BID), $this->row(self::VISION_BID), $this->intervals()];
        $migration = $this->loadMigration();
        $migration->up(new Schema());

        self::assertSame([], $migration->getSql());
        $this->executeQueued($migration);
        self::assertSame($first, [$this->row(self::CHAT_BID), $this->row(self::VISION_BID), $this->intervals()]);
    }

    private function givenPreviousRow(int $bid): void
    {
        $row = $this->catalogRow($bid);
        $row['priceIn'] = 2.0;
        $row['priceOut'] = 10.0;
        $row['json']['description'] = 'Text of an earlier release';
        $row['json']['cache_read_price_per_1M'] = 0.20;

        ModelCatalog::upsert($this->connection, $row);
        $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = :key WHERE BID = :id', ['key' => ModelCatalog::key($row), 'id' => $bid]);
    }

    /**
     * A row of its own for the same provider id, at the previous price and
     * without a catalog key.
     *
     * @param string $json the SQL expression its BJSON is taken from the catalog row with
     */
    private function givenAModelAnAdministratorAdded(string $tag, string $json): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BISDEFAULT, BSHOWWHENFREE, BJSON) '
            ."SELECT :other, BSERVICE, 'Our own Kimi', :tag, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, 0, BSHOWWHENFREE, ".$json
            .' FROM BMODELS WHERE BID = 402',
            ['other' => self::OTHER_BID, 'tag' => $tag],
        );
        self::assertNull($this->row(self::OTHER_BID)['BCATALOGKEY']);
    }

    private function givenInterval(string $source, float $in, float $out, string $unit = 'per1M', string $validFrom = '2026-11-15 00:00:00', ?string $validTo = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            .'VALUES (402, :in, :unit, :out, :unit, NULL, :source, :validFrom, :validTo, :validFrom)',
            ['in' => $in, 'out' => $out, 'unit' => $unit, 'source' => $source, 'validFrom' => $validFrom, 'validTo' => $validTo],
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function edit(string $edit, array $parameters = []): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET '.$edit.' WHERE BID = 402', $parameters);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function intervals(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = 402 ORDER BY BID');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $bid): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM BMODELS WHERE BID = :id', ['id' => $bid]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $row raw BMODELS row
     */
    private function fingerprintOf(array $row): string
    {
        return ModelCatalog::fingerprint([
            'service' => $row['BSERVICE'],
            'name' => $row['BNAME'],
            'tag' => $row['BTAG'],
            'providerId' => $row['BPROVID'],
            'priceIn' => $row['BPRICEIN'],
            'inUnit' => $row['BINUNIT'],
            'priceOut' => $row['BPRICEOUT'],
            'outUnit' => $row['BOUTUNIT'],
            'quality' => $row['BQUALITY'],
            'rating' => $row['BRATING'],
            'json' => json_decode((string) $row['BJSON'], true),
        ]);
    }

    private function assertRowPrice(int $bid, float $in, float $out, float $cache): void
    {
        $row = $this->row($bid);
        self::assertEqualsWithDelta($in, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta($out, (float) $row['BPRICEOUT'], 1e-9);
        self::assertEqualsWithDelta($cache, (float) $this->json($bid)['cache_read_price_per_1M'], 1e-9);
    }

    /**
     * One million input and one million output tokens of the chat row, so the
     * total is the two prices added up.
     */
    private function assertBills(string $source, string $total): void
    {
        self::getContainer()->get('doctrine')->getManagerForClass(Model::class)?->clear();
        $result = self::getContainer()->get(CostCalculationService::class)->calculateCost(1_000_000, 1_000_000, 0, 0, self::CHAT_BID);

        self::assertSame($source, $result->priceSnapshot['source']);
        self::assertSame($total, $result->totalCost);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(int $bid): array
    {
        $decoded = json_decode((string) $this->row($bid)['BJSON'], true);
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

    /**
     * migrations/ is outside the composer autoload map — Doctrine discovers
     * these files by path at runtime, so the test has to load it itself.
     */
    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20270102110000.php';

        return new Version20270102110000($this->connection, new NullLogger());
    }
}
