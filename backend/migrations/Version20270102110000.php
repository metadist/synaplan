<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lower the stored Kimi K3.1 Pro price of the Together pin to what a call
 * through the HuggingFace router is charged (#4439).
 *
 * The router lists `moonshotai/Kimi-K3.1-Pro` at its partner `together` with
 * $1.00 input, $5.00 output and $0.10 cached input per 1M tokens
 * (https://router.huggingface.co/v1/models, read 2027-01-02). Four requests of
 * that day were charged exactly these rates (`usage.cost_details`). The catalog
 * held $2.00 / $10.00 / $0.20, the list price of 2026-11-05, so every call was
 * billed at twice the provider's price before the margin.
 *
 * Only the two rows the catalog wrote are moved: the chat and the vision row.
 * A row is the catalog's when BMODELS.BCATALOGKEY says so, on any BID and
 * under any name. While no row holds that key yet (the seeder gives it on the
 * seed after the release that added the column), a row is the catalog's when
 * it carries the seeder's fingerprint and the task of that key. A model an
 * administrator added for the same provider id is theirs and stays.
 *
 * A row moves only when the previous price is the one it is billed at:
 *
 *   - It holds exactly the previous input and output price per 1M tokens. Any
 *     other price is an operator's and stays. The cached-input rate moves
 *     only while it is the previous one.
 *   - No price-history interval says otherwise. Billing reads an interval
 *     before the row. An administrator's interval is the price they set, and
 *     an interval at another price is not the catalog's: the row then stays
 *     as it is, so it goes on showing what is billed. ModelSeeder still
 *     writes the catalog price into a row it manages, as for every catalog
 *     change.
 *
 * An open interval that only repeats the previous price and is not an
 * administrator's ends with the move. The row is the price from then on. For
 * a renamed row nothing else would end it: ModelSeeder leaves such a row and
 * its intervals alone.
 *
 * A row whose stored fingerprint matches it gets the fingerprint of the moved
 * row, so ModelSeeder keeps managing it. A row an administrator edited in
 * another field keeps that field and its stale fingerprint; ModelSeeder leaves
 * such a row alone, so without this migration it would keep the old price for
 * good. Only the two prices, the cached-input rate and the fingerprint are
 * written: every other value of BJSON stays as it is stored, an empty object
 * included.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20270102110000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const FINGERPRINT_KEY = '__catalog_fingerprint';

    /** Not part of a fingerprint: the fingerprint itself and the mark older releases wrote next to the key. */
    private const UNHASHED_KEYS = [self::FINGERPRINT_KEY, '__catalog_id'];

    private const CACHE_RATE_KEY = 'cache_read_price_per_1M';

    private const SERVICE = 'huggingface';
    private const PROVIDER_ID = 'moonshotai/Kimi-K3.1-Pro:together';

    /**
     * The task (BTAG, lower case) of each of the two rows => its
     * BMODELS.BCATALOGKEY: `service:providerId:tag` in lower case, the colon
     * of the provider id written as `-` (ModelCatalog::key() at authoring
     * time).
     */
    private const CATALOG_KEYS = [
        'chat' => 'huggingface:moonshotai/kimi-k3.1-pro-together:chat',
        'pic2text' => 'huggingface:moonshotai/kimi-k3.1-pro-together:pic2text',
    ];

    private const PREVIOUS = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.20];
    private const CHARGED = ['priceIn' => 1.0, 'priceOut' => 5.0, 'cacheRead' => 0.10];

    /** The spellings of "per 1M tokens" billing accepts. */
    private const PER_MILLION = ['per1m', 'per1mtokens'];

    /** BMODEL_PRICE_HISTORY.BSOURCE of a price an administrator set. */
    private const ADMIN = 'admin';

    private const PRICE_EPSILON = 1e-9;

    public function getDescription(): string
    {
        return 'Lower the stored Kimi K3.1 Pro price of the Together pin from $2 / $10 to the $1 / $5 per 1M '
            .'the HuggingFace router charges, with a matching BJSON fingerprint (#4439).';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BID, BCATALOGKEY, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS '
            .'WHERE LOWER(BSERVICE) = :service AND BINARY BPROVID = :providerId ORDER BY BID',
            ['service' => self::SERVICE, 'providerId' => self::PROVIDER_ID],
        );
        $keysInUse = $this->connection->fetchFirstColumn(
            'SELECT BCATALOGKEY FROM BMODELS WHERE BCATALOGKEY IN (:chat, :vision)',
            ['chat' => self::CATALOG_KEYS['chat'], 'vision' => self::CATALOG_KEYS['pic2text']],
        );
        // The clock the app writes and bills price history with.
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $stored = json_decode((string) $row['BJSON'], false);
            if (!$stored instanceof \stdClass) {
                continue;
            }
            $json = (array) json_decode((string) $row['BJSON'], true);
            if (!$this->isCatalogRow($row, $json, $keysInUse)
                || !$this->holdsPreviousPrice($row)
                || !$this->previousPriceIsBilled((int) $row['BID'], $now)) {
                continue;
            }
            $this->queueMove($row, $stored, $json);
            $this->queueEndOfTheRepeatedPrice((int) $row['BID'], $now);
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. The previous price is twice what a call costs.
    }

    /**
     * Whether the catalog wrote the row. Its key says so. A row without a key
     * is the catalog's only while no row holds the key of its task: it was
     * seeded before the key column existed when it carries the seeder's
     * fingerprint, and ModelSeeder gives it the key on the seed that follows
     * the migrations. A model an administrator added has no key, and no
     * fingerprint unless it is a copy of the catalog row; the copy stays
     * theirs once the catalog row holds the key.
     *
     * @param array<string, mixed> $row       raw BMODELS row
     * @param array<string, mixed> $json      its BJSON, decoded
     * @param array<mixed>         $keysInUse the two catalog keys a row holds, on whatever row
     */
    private function isCatalogRow(array $row, array $json, array $keysInUse): bool
    {
        if (null !== $row['BCATALOGKEY']) {
            return in_array((string) $row['BCATALOGKEY'], self::CATALOG_KEYS, true);
        }
        $key = self::CATALOG_KEYS[strtolower((string) $row['BTAG'])] ?? null;

        return null !== $key
            && !in_array($key, $keysInUse, true)
            && is_string($json[self::FINGERPRINT_KEY] ?? null);
    }

    /**
     * @param array<string, mixed> $row a BMODELS row or a price-history interval: the price columns have the same names
     */
    private function holdsPreviousPrice(array $row): bool
    {
        return $this->isPerMillion($row['BINUNIT'])
            && $this->isPerMillion($row['BOUTUNIT'])
            && $this->same($row['BPRICEIN'], self::PREVIOUS['priceIn'])
            && $this->same($row['BPRICEOUT'], self::PREVIOUS['priceOut']);
    }

    /**
     * Billing reads a price-history interval before the row. The previous
     * price is what the row is billed at when no interval is in force or yet
     * to come, or when each one only repeats it and is not an administrator's.
     */
    private function previousPriceIsBilled(int $id, string $now): bool
    {
        $intervals = $this->connection->fetchAllAssociative(
            'SELECT BSOURCE, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT FROM BMODEL_PRICE_HISTORY '
            .'WHERE BMODEL_ID = :id AND (BVALID_TO IS NULL OR BVALID_TO > :now)',
            ['id' => $id, 'now' => $now],
        );
        foreach ($intervals as $interval) {
            if (self::ADMIN === strtolower((string) $interval['BSOURCE']) || !$this->holdsPreviousPrice($interval)) {
                return false;
            }
        }

        return true;
    }

    /**
     * BSELECTABLE / BACTIVE / BISDEFAULT / BSHOWWHENFREE are operator-owned and
     * stay out of the statement, as does every column that is not a price.
     *
     * The UPDATE matches every column of the row that was read and that the
     * migration decides by or derives the fingerprint from. addSql runs after
     * up() returns, so a narrower WHERE would write this price over an edit
     * that landed in between: another unit, another provider, another name.
     * The text columns and BJSON are compared byte for byte: a collation can
     * ignore case, and the fingerprint does not.
     *
     * @param array<string, mixed> $row    raw BMODELS row
     * @param \stdClass            $stored its BJSON as it is written back: an empty object stays an object
     * @param array<string, mixed> $json   its BJSON as the fingerprint reads it
     */
    private function queueMove(array $row, \stdClass $stored, array $json): void
    {
        $managed = ($json[self::FINGERPRINT_KEY] ?? null) === $this->fingerprint($row, $json);

        $cacheRead = $json[self::CACHE_RATE_KEY] ?? null;
        if ((is_int($cacheRead) || is_float($cacheRead)) && $this->same($cacheRead, self::PREVIOUS['cacheRead'])) {
            $stored->{self::CACHE_RATE_KEY} = self::CHARGED['cacheRead'];
        }
        if ($managed) {
            $moved = ['BPRICEIN' => self::CHARGED['priceIn'], 'BPRICEOUT' => self::CHARGED['priceOut']] + $row;
            $stored->{self::FINGERPRINT_KEY} = $this->fingerprint($moved, (array) json_decode($this->encode($stored), true, 512, \JSON_THROW_ON_ERROR));
        }

        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BPRICEIN = :priceIn,
                   BPRICEOUT = :priceOut,
                   BJSON = :json
             WHERE BID = :id
               AND BINARY BSERVICE = :service
               AND BINARY BNAME = :name
               AND BINARY BTAG = :tag
               AND BINARY BPROVID = :providerId
               AND BINARY BINUNIT = :inUnit
               AND BINARY BOUTUNIT = :outUnit
               AND ABS(BPRICEIN - :previousIn) < 0.000000001
               AND ABS(BPRICEOUT - :previousOut) < 0.000000001
               AND ROUND(BQUALITY, 6) = ROUND(:quality, 6)
               AND ROUND(BRATING, 6) = ROUND(:rating, 6)
               AND BINARY BJSON = :prevJson
            SQL, [
            'priceIn' => self::CHARGED['priceIn'],
            'priceOut' => self::CHARGED['priceOut'],
            'json' => $this->encode($stored),
            'id' => (int) $row['BID'],
            'service' => (string) $row['BSERVICE'],
            'name' => (string) $row['BNAME'],
            'tag' => (string) $row['BTAG'],
            'providerId' => (string) $row['BPROVID'],
            'inUnit' => (string) $row['BINUNIT'],
            'outUnit' => (string) $row['BOUTUNIT'],
            'previousIn' => self::PREVIOUS['priceIn'],
            'previousOut' => self::PREVIOUS['priceOut'],
            'quality' => (float) $row['BQUALITY'],
            'rating' => (float) $row['BRATING'],
            'prevJson' => (string) $row['BJSON'],
        ]);
    }

    /**
     * Ends an interval in force that repeats the previous price and is not an
     * administrator's, and only where the row moved: the statement runs after
     * the row's own, and a row an edit kept from moving keeps its interval.
     * Intervals that ended stay: they are what earlier requests cost.
     */
    private function queueEndOfTheRepeatedPrice(int $id, string $now): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BMODEL_PRICE_HISTORY
               SET BVALID_TO = :now
             WHERE BMODEL_ID = :id
               AND (BVALID_TO IS NULL OR BVALID_TO > :now)
               AND LOWER(BSOURCE) <> :admin
               AND LOWER(BINUNIT) IN (:unit, :unitLong)
               AND LOWER(BOUTUNIT) IN (:unit, :unitLong)
               AND ABS(BPRICEIN - :previousIn) < 0.000000001
               AND ABS(BPRICEOUT - :previousOut) < 0.000000001
               AND EXISTS (
                   SELECT 1 FROM BMODELS
                    WHERE BMODELS.BID = :id
                      AND ABS(BMODELS.BPRICEIN - :chargedIn) < 0.000000001
                      AND ABS(BMODELS.BPRICEOUT - :chargedOut) < 0.000000001
               )
            SQL, [
            'now' => $now,
            'id' => $id,
            'admin' => self::ADMIN,
            'unit' => self::PER_MILLION[0],
            'unitLong' => self::PER_MILLION[1],
            'previousIn' => self::PREVIOUS['priceIn'],
            'previousOut' => self::PREVIOUS['priceOut'],
            'chargedIn' => self::CHARGED['priceIn'],
            'chargedOut' => self::CHARGED['priceOut'],
        ]);
    }

    private function isPerMillion(mixed $unit): bool
    {
        return in_array(strtolower((string) $unit), self::PER_MILLION, true);
    }

    private function same(mixed $value, float $price): bool
    {
        return is_numeric($value) && abs((float) $value - $price) < self::PRICE_EPSILON;
    }

    /**
     * BJSON as it is stored next: the keys keep their order and an empty
     * object stays an object.
     */
    private function encode(\stdClass $json): string
    {
        return json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that can
     * drift).
     *
     * @param array<string, mixed> $row  raw BMODELS row
     * @param array<string, mixed> $json its decoded BJSON
     */
    private function fingerprint(array $row, array $json): string
    {
        foreach (self::UNHASHED_KEYS as $key) {
            unset($json[$key]);
        }
        $payload = [
            'service' => (string) $row['BSERVICE'],
            'name' => (string) $row['BNAME'],
            'tag' => (string) $row['BTAG'],
            'providerId' => (string) $row['BPROVID'],
            'priceIn' => round((float) $row['BPRICEIN'], self::FINGERPRINT_FLOAT_PRECISION),
            'inUnit' => (string) $row['BINUNIT'],
            'priceOut' => round((float) $row['BPRICEOUT'], self::FINGERPRINT_FLOAT_PRECISION),
            'outUnit' => (string) $row['BOUTUNIT'],
            'quality' => round((float) $row['BQUALITY'], self::FINGERPRINT_FLOAT_PRECISION),
            'rating' => round((float) $row['BRATING'], self::FINGERPRINT_FLOAT_PRECISION),
            'json' => $json,
        ];

        return hash(
            'sha256',
            json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)
        );
    }
}
