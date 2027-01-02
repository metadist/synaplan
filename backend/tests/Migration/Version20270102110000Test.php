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

    private const CHAT_KEY = 'huggingface:moonshotai/kimi-k3.1-pro-together:chat';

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
     * @return iterable<string, array{?string}>
     */
    public static function rowsUnderAnotherId(): iterable
    {
        yield 'with its catalog key' => [null];
        yield 'before catalog keys, marked as the entry' => ["BCATALOGKEY = NULL, BJSON = JSON_SET(BJSON, '$.__catalog_id', 402)"];
        yield 'before catalog keys and before marks' => ['BCATALOGKEY = NULL'];
    }

    /**
     * The two earlier Kimi price migrations named BIDs. An installation that
     * holds the row under another id was not reached by them.
     */
    #[DataProvider('rowsUnderAnotherId')]
    public function testARowUnderAnotherIdMoves(?string $asAnEarlierReleaseLeftIt): void
    {
        $this->connection->executeStatement('DELETE FROM BUSELOG WHERE BMODEL_ID = 402');
        $this->connection->executeStatement('UPDATE BMODELS SET BID = :other WHERE BID = 402', ['other' => self::OTHER_BID]);
        if (null !== $asAnEarlierReleaseLeftIt) {
            $this->connection->executeStatement('UPDATE BMODELS SET '.$asAnEarlierReleaseLeftIt.' WHERE BID = :other', ['other' => self::OTHER_BID]);
        }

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
     * Before catalog keys the seeder gives the key to the row marked as the
     * entry, also when an administrator holds an unmarked copy under a lower
     * id. The migration moves the same row and leaves the copy.
     */
    public function testBeforeCatalogKeysTheMarkedRowIsTheCatalogsAndACopyIsNot(): void
    {
        $this->connection->executeStatement('DELETE FROM BUSELOG WHERE BMODEL_ID = 402');
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BID = :marked, BCATALOGKEY = NULL, BJSON = JSON_SET(BJSON, '$.__catalog_id', 402) WHERE BID = 402",
            ['marked' => self::OTHER_BID + 1],
        );
        $this->givenAModelAnAdministratorAdded('chat', "JSON_REMOVE(BJSON, '$.__catalog_id')", from: self::OTHER_BID + 1);
        $copy = $this->row(self::OTHER_BID);

        $this->runMigration();

        self::assertSame($copy, $this->row(self::OTHER_BID));
        $this->assertRowPrice(self::OTHER_BID + 1, 1.0, 5.0, 0.10);
    }

    /**
     * The seeder reads "Hugging Face" as the same provider. Before catalog
     * keys it gives the key to the seeded row under that spelling, not to a
     * later copy of it, and the migration moves the same row.
     */
    public function testBeforeCatalogKeysARowUnderTheOtherSpellingOfTheProviderIsTheCatalogs(): void
    {
        $original = self::OTHER_BID - 1;
        $this->connection->executeStatement('DELETE FROM BUSELOG WHERE BMODEL_ID = 402');
        $this->connection->executeStatement(
            "UPDATE BMODELS SET BID = :original, BCATALOGKEY = NULL, BSERVICE = 'Hugging Face' WHERE BID = 402",
            ['original' => $original],
        );
        $this->givenAModelAnAdministratorAdded('chat', 'BJSON', from: $original);
        $this->connection->executeStatement("UPDATE BMODELS SET BSERVICE = 'HuggingFace' WHERE BID = :copy", ['copy' => self::OTHER_BID]);
        $copy = $this->row(self::OTHER_BID);

        $this->runMigration();

        $this->assertRowPrice($original, 1.0, 5.0, 0.10);
        self::assertSame($copy, $this->row(self::OTHER_BID));

        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame(self::CHAT_KEY, $this->row($original)['BCATALOGKEY'], 'The seeder gives the key to the row the migration moved.');
        self::assertNull($this->row(self::OTHER_BID)['BCATALOGKEY']);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function modelsAnAdministratorAdded(): iterable
    {
        yield 'the same task, written by hand' => ['chat', "JSON_REMOVE(BJSON, '$.__catalog_fingerprint')", false];
        yield 'the same task, written by hand, before catalog keys' => ['chat', "JSON_REMOVE(BJSON, '$.__catalog_fingerprint')", true];
        yield 'the same task, copied from the catalog row' => ['chat', 'BJSON', false];
        yield 'the same task, copied from the catalog row, before catalog keys' => ['chat', 'BJSON', true];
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

    /** Billing casts the rate to a number, so the previous rate stored as text is billed at $0.20 too. */
    public function testThePreviousCacheRateStoredAsTextMoves(): void
    {
        $this->edit(self::RENAME.", BJSON = JSON_SET(BJSON, '$.cache_read_price_per_1M', '0.20')");

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        self::assertSame(0.1, $this->json(self::CHAT_BID)['cache_read_price_per_1M'], 'The rate is stored as a number.');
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
        $this->givenInterval('manual', 2.0, 10.0, unit: 'per1Mtokens', cache: 0.20);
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
     * @return iterable<string, array{string, float, float, string, ?float, ?string}>
     */
    public static function otherPricesInForce(): iterable
    {
        yield 'another price' => ['litellm', 3.0, 12.0, 'per1M', null, null];
        yield 'another output price' => ['litellm', 2.0, 12.0, 'per1M', null, null];
        yield 'another unit' => ['litellm', 2.0, 10.0, 'per1K', null, null];
        yield 'another cached-input rate' => ['litellm', 2.0, 10.0, 'per1M', 0.5, null];
        yield 'an end date of its own' => ['litellm', 2.0, 10.0, 'per1M', null, '2099-01-01 00:00:00'];
        yield 'an administrator' => ['admin', 2.0, 10.0, 'per1M', null, null];
        yield 'an administrator, in another spelling' => ['Admin', 2.0, 10.0, 'per1M', null, null];
    }

    /**
     * A renamed row that is billed at another price than the previous one is
     * not the catalog's to correct: the row and every interval stay.
     */
    #[DataProvider('otherPricesInForce')]
    public function testARenamedRowBilledAtAnotherPriceStays(string $source, float $in, float $out, string $unit, ?float $cache, ?string $validTo): void
    {
        $this->edit(self::RENAME);
        $this->givenInterval('litellm', 2.0, 10.0);
        $this->givenInterval($source, $in, $out, unit: $unit, cache: $cache, validFrom: '2026-11-20 00:00:00', validTo: $validTo);
        $row = $this->row(self::CHAT_BID);
        $intervals = $this->intervals();

        $this->runMigration();
        self::getContainer()->get(ModelSeeder::class)->seed();

        self::assertSame($row, $this->row(self::CHAT_BID));
        self::assertSame($intervals, $this->intervals());
    }

    /**
     * The statement runs some time after up() read the rows. Until then the
     * interval is what a request is billed by, so it ends when the row moves
     * and not when it was read.
     */
    public function testTheIntervalEndsWhenTheRowMovesNotWhenItWasRead(): void
    {
        $this->edit(self::RENAME);
        $this->givenInterval('litellm', 2.0, 10.0);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        sleep(2);
        $moved = time();

        $this->executeQueued($migration);

        $this->assertEndedAt($moved, $this->intervals()[0]['BVALID_TO']);
        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
    }

    /**
     * The app writes and bills price history with its own clock. A database
     * that runs in another time zone ends the interval at the app's time.
     */
    public function testTheIntervalEndsAtTheAppsTimeWhateverZoneTheDatabaseRunsIn(): void
    {
        $this->edit(self::RENAME);
        $this->givenInterval('litellm', 2.0, 10.0);
        $zone = $this->connection->fetchOne('SELECT @@session.time_zone');
        $this->connection->executeStatement("SET time_zone = '+05:00'");
        try {
            $moved = time();
            $this->runMigration();
        } finally {
            $this->connection->executeStatement('SET time_zone = :zone', ['zone' => $zone]);
        }

        $this->assertEndedAt($moved, $this->intervals()[0]['BVALID_TO']);
        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
    }

    /**
     * @return iterable<string, array{string, float, float, ?string}>
     */
    public static function pricesYetToStart(): iterable
    {
        yield 'the previous price again' => ['litellm', 2.0, 10.0, null];
        yield 'another price' => ['litellm', 3.0, 12.0, null];
        yield 'an administrator\'s price' => ['admin', 3.0, 12.0, null];
        yield 'an administrator\'s price with an end date' => ['admin', 2.0, 10.0, '2099-06-01 00:00:00'];
    }

    /**
     * An interval that is yet to start was scheduled by someone and bills
     * nothing today. It does not keep the row, and it is not ended before it
     * begins: the row moves, and the interval comes into force on its day.
     */
    #[DataProvider('pricesYetToStart')]
    public function testAnIntervalThatIsYetToStartStaysAsScheduled(string $source, float $in, float $out, ?string $validTo): void
    {
        $this->edit(self::RENAME);
        $this->givenInterval('litellm', 2.0, 10.0);
        $this->givenInterval($source, $in, $out, validFrom: '2099-01-01 00:00:00', validTo: $validTo);
        $scheduled = $this->intervals()[1];

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        $intervals = $this->intervals();
        self::assertNotNull($intervals[0]['BVALID_TO']);
        self::assertSame($scheduled, $intervals[1]);
        $this->assertBills('model', self::CHARGED_TOTAL);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function historyChangesAfterTheRead(): iterable
    {
        yield 'an administrator set the same price' => [
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BSOURCE, BVALID_FROM, BCREATED_AT) '
            ."VALUES (402, 2, 'per1M', 10, 'per1M', 'admin', '2026-12-30 00:00:00', '2026-12-30 00:00:00')",
        ];
        yield 'the open interval got another price' => ['UPDATE BMODEL_PRICE_HISTORY SET BPRICEOUT = 12 WHERE BMODEL_ID = 402'];
        yield 'the open interval got another cached-input rate' => ['UPDATE BMODEL_PRICE_HISTORY SET BCACHEPRICEIN = 0.5 WHERE BMODEL_ID = 402'];
        yield 'the open interval became an administrator\'s' => ["UPDATE BMODEL_PRICE_HISTORY SET BSOURCE = 'admin' WHERE BMODEL_ID = 402"];
    }

    /**
     * The price history is asked again when the statement runs. A price that
     * came into force after up() read the row keeps the row as it is, and
     * the history as that change left it.
     */
    #[DataProvider('historyChangesAfterTheRead')]
    public function testAChangeOfThePriceHistoryAfterTheReadKeepsTheRow(string $change): void
    {
        $this->edit(self::RENAME);
        $this->givenInterval('litellm', 2.0, 10.0);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement($change);
        $row = $this->row(self::CHAT_BID);
        $intervals = $this->intervals();

        $this->executeQueued($migration);

        self::assertSame($row, $this->row(self::CHAT_BID));
        self::assertSame($intervals, $this->intervals());
        $this->assertRowPrice(self::VISION_BID, 1.0, 5.0, 0.10);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function editsAfterTheRead(): iterable
    {
        yield 'input price' => ['BPRICEIN = 3'];
        yield 'output price' => ['BPRICEOUT = 12'];
        yield 'the charged price, in another unit' => ["BPRICEIN = 1, BPRICEOUT = 5, BINUNIT = 'per1K', BOUTUNIT = 'per1K'"];
        yield 'the charged price, for another partner' => ["BPRICEIN = 1, BPRICEOUT = 5, BPROVID = 'moonshotai/Kimi-K3.1-Pro:baseten'"];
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
        yield 'no catalog key any more' => ['BCATALOGKEY = NULL'];
        yield 'the catalog key of another model' => ["BCATALOGKEY = 'huggingface:moonshotai/kimi-k3.1-pro-baseten:chat'"];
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
     * Before catalog keys the seeder gives the key of an entry to one row. A
     * row that was going to get it is not the catalog's any more once another
     * row holds that key.
     */
    public function testARowWithoutAKeyStaysWhenAnotherRowGotItsKeyAfterTheRead(): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = NULL WHERE BID IN (402, 403)');
        $this->givenAModelAnAdministratorAdded('chat', 'BJSON');
        $this->givenInterval('litellm', 2.0, 10.0);
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = :key WHERE BID = :other', ['key' => self::CHAT_KEY, 'other' => self::OTHER_BID]);
        $rows = [$this->row(self::CHAT_BID), $this->row(self::OTHER_BID)];
        $intervals = $this->intervals();

        $this->executeQueued($migration);

        self::assertSame($rows, [$this->row(self::CHAT_BID), $this->row(self::OTHER_BID)]);
        self::assertSame($intervals, $this->intervals());
        $this->assertRowPrice(self::VISION_BID, 1.0, 5.0, 0.10);
    }

    /** The seeder of another node gave the row its own key in between: it is the catalog's as before. */
    public function testARowWithoutAKeyMovesWhenItGotItsOwnKeyAfterTheRead(): void
    {
        $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = NULL WHERE BID IN (402, 403)');
        $migration = $this->loadMigration();
        $migration->up(new Schema());
        $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = :key WHERE BID = 402', ['key' => self::CHAT_KEY]);

        $this->executeQueued($migration);

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        self::assertSame(self::CHAT_KEY, $this->row(self::CHAT_BID)['BCATALOGKEY']);
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function jsonWithoutAModelInIt(): iterable
    {
        yield 'an empty list' => ['[]', false, true];
        yield 'an empty list, before catalog keys' => ['[]', true, true];
        yield 'an empty object' => ['{}', false, true];
        yield 'a number' => ['5', false, false];
    }

    /**
     * An administrator who clears the JSON of the catalog row leaves an empty
     * list behind. The seeder no longer manages that row, so only this
     * migration corrects its price. The JSON stays as it is stored.
     */
    #[DataProvider('jsonWithoutAModelInIt')]
    public function testARowWhoseJsonWasClearedMovesAndKeepsItsJson(string $json, bool $beforeCatalogKeys, bool $moves): void
    {
        $this->edit('BJSON = :json', ['json' => $json]);
        if ($beforeCatalogKeys) {
            $this->connection->executeStatement('UPDATE BMODELS SET BCATALOGKEY = NULL WHERE BID IN (402, 403)');
        }

        $this->runMigration();

        $row = $this->row(self::CHAT_BID);
        self::assertEqualsWithDelta($moves ? 1.0 : 2.0, (float) $row['BPRICEIN'], 1e-9);
        self::assertEqualsWithDelta($moves ? 5.0 : 10.0, (float) $row['BPRICEOUT'], 1e-9);
        self::assertSame($json, $row['BJSON']);
    }

    /**
     * In BJSON only the cached-input rate and the fingerprint are set. Every
     * other value is stored as it was: an empty object as an object, and a
     * number PHP cannot hold digit for digit.
     */
    #[DataProvider('managedAndRenamed')]
    public function testEveryOtherValueOfTheJsonStaysAsItIsStored(?string $edit): void
    {
        $this->edit("BJSON = JSON_SET(BJSON, '$.meta', JSON_OBJECT('external_id', 9223372036854775809, 'empty', JSON_OBJECT()), '$.voices', JSON_ARRAY(), '$.limits', JSON_OBJECT('rpm', 1.0, 'note', 'a/b ü'))");
        if (null === $edit) {
            // Managed: the fingerprint of the row as it stands now.
            $this->edit("BJSON = JSON_SET(BJSON, '$.__catalog_fingerprint', :fingerprint)", ['fingerprint' => $this->fingerprintOf($this->row(self::CHAT_BID))]);
        } else {
            $this->edit($edit);
        }
        $before = self::exact($this->row(self::CHAT_BID));
        self::assertSame('9223372036854775809', $before->meta->external_id);

        $this->runMigration();

        $this->assertRowPrice(self::CHAT_BID, 1.0, 5.0, 0.10);
        $after = self::exact($this->row(self::CHAT_BID));
        self::assertInstanceOf(\stdClass::class, $after->meta->empty);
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
    private function givenAModelAnAdministratorAdded(string $tag, string $json, int $from = self::CHAT_BID): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODELS (BID, BSERVICE, BNAME, BTAG, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BISDEFAULT, BSHOWWHENFREE, BJSON) '
            ."SELECT :other, BSERVICE, 'Our own Kimi', :tag, BSELECTABLE, BACTIVE, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, 0, BSHOWWHENFREE, ".$json
            .' FROM BMODELS WHERE BID = :from',
            ['other' => self::OTHER_BID, 'tag' => $tag, 'from' => $from],
        );
        self::assertNull($this->row(self::OTHER_BID)['BCATALOGKEY']);
    }

    private function givenInterval(string $source, float $in, float $out, string $unit = 'per1M', ?float $cache = null, string $validFrom = '2026-11-15 00:00:00', ?string $validTo = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            .'VALUES (402, :in, :unit, :out, :unit, :cache, :source, :validFrom, :validTo, :validFrom)',
            ['in' => $in, 'out' => $out, 'unit' => $unit, 'cache' => $cache, 'source' => $source, 'validFrom' => $validFrom, 'validTo' => $validTo],
        );
    }

    /**
     * BJSON decoded with a large integer as its digits, so a lost digit shows.
     *
     * @param array<string, mixed> $row raw BMODELS row
     */
    private static function exact(array $row): \stdClass
    {
        $decoded = json_decode((string) $row['BJSON'], false, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $decoded);

        return $decoded;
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

    /**
     * Within two seconds after the moment given, on the clock the app writes price history with.
     */
    private function assertEndedAt(int $moment, mixed $validTo): void
    {
        self::assertIsString($validTo);
        self::assertGreaterThanOrEqual(date('Y-m-d H:i:s', $moment), $validTo);
        self::assertLessThanOrEqual(date('Y-m-d H:i:s', $moment + 2), $validTo);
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
