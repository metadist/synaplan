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
 * under any name. While no row holds a key yet (the seeder gives it on the
 * seed after the release that added the column), the row the seeder will give
 * the key to is the catalog's, by the seeder's own order: the row at the
 * catalog's BID, then a row marked as that entry, then a seeded row of the
 * same model. Every other row of this provider id is a model an
 * administrator added, also a copy of the catalog row, and stays.
 *
 * A row moves only when the previous price is the one it is billed at:
 *
 *   - It holds exactly the previous input and output price per 1M tokens. Any
 *     other price is an operator's and stays. The cached-input rate moves
 *     only while it is the previous one.
 *   - No price-history interval in force says otherwise. Billing reads an
 *     interval before the row. An administrator's interval is the price they set, and
 *     an interval at another price, with another cached-input rate or with
 *     an end date of its own is not the catalog's: the row then stays as it
 *     is, so it goes on showing what is billed. ModelSeeder still writes the
 *     catalog price into a row it manages, as for every catalog change.
 *
 * An open interval that only repeats the previous price and is not an
 * administrator's ends with the move. The row is the price from then on. For
 * a renamed row nothing else would end it: ModelSeeder leaves such a row and
 * its intervals alone.
 *
 * The row and its intervals change in one statement, and the statement asks
 * for all of this again when it runs, also whether the row is still the
 * catalog's: addSql runs after up() has read the rows, and neither an edit
 * of the row nor a new interval in between is written over. An interval that
 * is yet to start bills nothing today: it does not keep the row, and it
 * stays as it was scheduled. The moment an interval ends is
 * the moment the statement runs, on the clock the app writes and bills price
 * history with.
 *
 * A row whose stored fingerprint matches it gets the fingerprint of the moved
 * row, so ModelSeeder keeps managing it. A row an administrator edited in
 * another field keeps that field and its stale fingerprint; ModelSeeder leaves
 * such a row alone, so without this migration it would keep the old price for
 * good. In BJSON only the cached-input rate and the fingerprint are set, each
 * at its own path: every other value stays as it is stored.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 * @see \App\Seed\ModelSeeder::adopt()
 */
final class Version20270102110000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const FINGERPRINT_KEY = '__catalog_fingerprint';

    /** The mark of the catalog id a row was seeded under, when it is not at that id (ModelCatalog::ORIGIN_KEY). */
    private const ORIGIN_KEY = '__catalog_id';

    /** Not part of a fingerprint. */
    private const UNHASHED_KEYS = [self::FINGERPRINT_KEY, self::ORIGIN_KEY];

    private const CACHE_RATE_KEY = 'cache_read_price_per_1M';

    /** The spellings ModelCatalog::normalizeProvider() reads as this provider, at authoring time. */
    private const SERVICE = ['huggingface', 'hugging face'];
    private const PROVIDER_ID = 'moonshotai/Kimi-K3.1-Pro:together';

    /**
     * The two catalog rows, by task (BTAG, lower case): the BMODELS.BCATALOGKEY
     * of the row (`service:providerId:tag` in lower case, the colon of the
     * provider id written as `-`) and the BID the catalog gives it
     * (ModelCatalog at authoring time).
     */
    private const ENTRIES = [
        'chat' => ['key' => 'huggingface:moonshotai/kimi-k3.1-pro-together:chat', 'id' => 402],
        'pic2text' => ['key' => 'huggingface:moonshotai/kimi-k3.1-pro-together:pic2text', 'id' => 403],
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
            .'WHERE LOWER(TRIM(BSERVICE)) IN (:service, :alias) AND BINARY BPROVID = :providerId ORDER BY BID',
            ['service' => self::SERVICE[0], 'alias' => self::SERVICE[1], 'providerId' => self::PROVIDER_ID],
        );
        $adopted = $this->rowsTheSeederWillGiveAKey();
        $appClockAhead = $this->secondsTheAppClockIsAhead();
        foreach ($rows as $row) {
            // An object, or the empty list that is stored when an administrator clears the field.
            $json = json_decode((string) $row['BJSON'], true);
            $key = null !== $row['BCATALOGKEY'] ? (string) $row['BCATALOGKEY'] : ($adopted[(int) $row['BID']] ?? null);
            if (\is_array($json) && \in_array($key, array_column(self::ENTRIES, 'key'), true) && $this->holdsPreviousPrice($row)) {
                $this->queueMove($row, $json, $key, $appClockAhead);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. The previous price is twice what a call costs.
    }

    /**
     * The app writes and bills price history with PHP's clock, and the
     * database's NOW() may run in another time zone. With this difference
     * the statement tells the app's time at the moment it runs.
     */
    private function secondsTheAppClockIsAhead(): int
    {
        // Both read as wall-clock time: only their difference is used.
        $wallClock = new \DateTimeZone('UTC');
        $database = new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT NOW()'), $wallClock);
        $app = new \DateTimeImmutable(date('Y-m-d H:i:s'), $wallClock);

        return $app->getTimestamp() - $database->getTimestamp();
    }

    /**
     * The rows without a key that ModelSeeder gives one of the two keys on
     * the seed that follows the migrations: ModelSeeder::legacyRowOf() at
     * authoring time, for these two entries. A key a row already holds is
     * given to no other row.
     *
     * One difference: the seeder also passes over a row at the own BID of
     * any other catalog entry. Those ids are not known here, so only the
     * other entry of this model is passed over.
     *
     * @return array<int, string> the key, indexed by BID
     */
    private function rowsTheSeederWillGiveAKey(): array
    {
        $ownIds = array_column(self::ENTRIES, 'id');
        $keysInUse = $this->connection->fetchFirstColumn(
            'SELECT BCATALOGKEY FROM BMODELS WHERE BCATALOGKEY IN (:chat, :vision)',
            ['chat' => self::ENTRIES['chat']['key'], 'vision' => self::ENTRIES['pic2text']['key']],
        );
        $rows = [];
        $read = $this->connection->fetchAllAssociative(
            'SELECT BID, BSERVICE, BTAG, BPROVID, BJSON FROM BMODELS WHERE BCATALOGKEY IS NULL AND ('
            .'BID IN (:chatId, :visionId) '
            .'OR (LOWER(TRIM(BSERVICE)) IN (:service, :alias) AND LOWER(BPROVID) = LOWER(:providerId)) '
            ."OR JSON_VALUE(BJSON, '$.".self::ORIGIN_KEY."') IN (:chatId, :visionId)"
            .') ORDER BY BID',
            ['chatId' => $ownIds[0], 'visionId' => $ownIds[1], 'service' => self::SERVICE[0], 'alias' => self::SERVICE[1], 'providerId' => self::PROVIDER_ID],
        );
        foreach ($read as $row) {
            $json = json_decode((string) $row['BJSON'], true);
            $rows[(int) $row['BID']] = ['json' => \is_array($json) ? $json : []] + $row;
        }

        $adopted = [];
        foreach (self::ENTRIES as $task => $entry) {
            $id = \in_array($entry['key'], $keysInUse, true) ? null : $this->legacyRowOf($task, $entry['id'], $rows, $ownIds);
            if (null !== $id) {
                $adopted[$id] = $entry['key'];
                unset($rows[$id]);
            }
        }

        return $adopted;
    }

    /**
     * In the seeder's order: the row at the entry's own BID when it carries
     * no mark and is the model or was seeded; then the first row marked as
     * the entry; then the first seeded row of the model without a mark that
     * is at neither entry's own BID.
     *
     * @param array<int, array<string, mixed>> $rows   the rows without a key, indexed by BID, in BID order
     * @param list<int>                        $ownIds the own BID of both entries
     */
    private function legacyRowOf(string $task, int $own, array $rows, array $ownIds): ?int
    {
        $atOwn = $rows[$own] ?? null;
        if (null !== $atOwn && 0 === $this->mark($atOwn) && ($this->isTheModel($atOwn, $task) || $this->wasSeeded($atOwn))) {
            return $own;
        }

        $copy = null;
        foreach ($rows as $id => $row) {
            $mark = $this->mark($row);
            if ($own === $mark) {
                return $id;
            }
            if (null === $copy && 0 === $mark && !\in_array($id, $ownIds, true) && $this->wasSeeded($row) && $this->isTheModel($row, $task)) {
                $copy = $id;
            }
        }

        return $copy;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mark(array $row): int
    {
        return (int) ($row['json'][self::ORIGIN_KEY] ?? 0);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function wasSeeded(array $row): bool
    {
        return \is_string($row['json'][self::FINGERPRINT_KEY] ?? null);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isTheModel(array $row, string $task): bool
    {
        return \in_array(strtolower(trim((string) $row['BSERVICE'])), self::SERVICE, true)
            && strtolower(self::PROVIDER_ID) === strtolower((string) $row['BPROVID'])
            && $task === strtolower((string) $row['BTAG']);
    }

    /**
     * @param array<string, mixed> $row raw BMODELS row
     */
    private function holdsPreviousPrice(array $row): bool
    {
        return \in_array(strtolower((string) $row['BINUNIT']), self::PER_MILLION, true)
            && \in_array(strtolower((string) $row['BOUTUNIT']), self::PER_MILLION, true)
            && $this->same($row['BPRICEIN'], self::PREVIOUS['priceIn'])
            && $this->same($row['BPRICEOUT'], self::PREVIOUS['priceOut']);
    }

    /**
     * One statement for the row and its price history.
     *
     * BSELECTABLE / BACTIVE / BISDEFAULT / BSHOWWHENFREE are operator-owned and
     * stay out of it, as does every column that is not a price. In BJSON only
     * the cached-input rate and the fingerprint are set, each at its path, so
     * nothing else of the stored text is read and written back.
     *
     * The statement matches every column of the row that was read and that
     * the migration decides by or derives the fingerprint from: it runs after
     * up() returns, and a narrower WHERE would write this price over an edit
     * that landed in between. The text columns and BJSON are compared byte
     * for byte: a collation can ignore case, and the fingerprint does not.
     *
     * `other` is an interval in force that does not simply repeat the
     * previous price: an administrator's, one at another price or
     * cached-input rate, one in another unit, one with an end date. With one
     * of those the row stays. `repeated` is then every open interval that
     * has started, and it ends where the row moves, and only there. An
     * interval that is yet to start is neither.
     *
     * The row is still the catalog's when it holds the key of its entry, or
     * still holds none, as it was read, and no other row holds that key
     * (`claimant`): the seeder gives a key to one row only.
     *
     * @param array<string, mixed> $row           raw BMODELS row
     * @param array<string, mixed> $json          its BJSON as the fingerprint reads it
     * @param string               $key           the catalog key of its entry
     * @param int                  $appClockAhead seconds PHP's clock is ahead of the database's
     */
    private function queueMove(array $row, array $json, string $key, int $appClockAhead): void
    {
        // The app's time when the statement runs. NOW() is one value for the whole statement.
        $now = 'TIMESTAMPADD(SECOND, :appClockAhead, NOW())';
        $managed = ($json[self::FINGERPRINT_KEY] ?? null) === $this->fingerprint($row, $json);
        $set = [];
        $parameters = [];

        // Billing casts the rate to a number, so a rate stored as text is the previous one too.
        if ($this->same($json[self::CACHE_RATE_KEY] ?? null, self::PREVIOUS['cacheRead'])) {
            $json[self::CACHE_RATE_KEY] = self::CHARGED['cacheRead'];
            $set[] = "'$.".self::CACHE_RATE_KEY."', CAST(:cacheRead AS DECIMAL(10,2))";
            $parameters['cacheRead'] = self::CHARGED['cacheRead'];
        }
        if ($managed) {
            $moved = ['BPRICEIN' => self::CHARGED['priceIn'], 'BPRICEOUT' => self::CHARGED['priceOut']] + $row;
            $set[] = "'$.".self::FINGERPRINT_KEY."', :fingerprint";
            $parameters['fingerprint'] = $this->fingerprint($moved, $json);
        }
        $writtenJson = [] === $set ? 'model.BJSON' : 'JSON_SET(model.BJSON, '.implode(', ', $set).')';

        $this->addSql(<<<SQL
            UPDATE BMODELS model
              LEFT JOIN BMODEL_PRICE_HISTORY other
                     ON other.BMODEL_ID = model.BID
                    AND other.BVALID_FROM <= {$now}
                    AND (other.BVALID_TO IS NULL OR other.BVALID_TO > {$now})
                    AND NOT COALESCE(
                            other.BVALID_TO IS NULL
                        AND LOWER(other.BSOURCE) <> :admin
                        AND LOWER(other.BINUNIT) IN (:unit, :unitLong)
                        AND LOWER(other.BOUTUNIT) IN (:unit, :unitLong)
                        AND ABS(other.BPRICEIN - :previousIn) < 0.000000001
                        AND ABS(other.BPRICEOUT - :previousOut) < 0.000000001
                        AND (other.BCACHEPRICEIN IS NULL OR ABS(other.BCACHEPRICEIN - :previousCacheRead) < 0.000000001),
                        FALSE
                    )
              LEFT JOIN BMODEL_PRICE_HISTORY repeated
                     ON repeated.BMODEL_ID = model.BID
                    AND repeated.BVALID_TO IS NULL
                    AND repeated.BVALID_FROM <= {$now}
              LEFT JOIN BMODELS claimant
                     ON claimant.BCATALOGKEY = :key
                    AND claimant.BID <> model.BID
               SET model.BPRICEIN = :priceIn,
                   model.BPRICEOUT = :priceOut,
                   model.BJSON = {$writtenJson},
                   repeated.BVALID_TO = {$now}
             WHERE model.BID = :id
               AND other.BID IS NULL
               AND claimant.BID IS NULL
               AND COALESCE(BINARY model.BCATALOGKEY = :key, :readWithoutKey)
               AND BINARY model.BSERVICE = :service
               AND BINARY model.BNAME = :name
               AND BINARY model.BTAG = :tag
               AND BINARY model.BPROVID = :providerId
               AND BINARY model.BINUNIT = :inUnit
               AND BINARY model.BOUTUNIT = :outUnit
               AND ABS(model.BPRICEIN - :previousIn) < 0.000000001
               AND ABS(model.BPRICEOUT - :previousOut) < 0.000000001
               AND ROUND(model.BQUALITY, 6) = ROUND(:quality, 6)
               AND ROUND(model.BRATING, 6) = ROUND(:rating, 6)
               AND BINARY model.BJSON = :prevJson
            SQL, $parameters + [
            'appClockAhead' => $appClockAhead,
            'admin' => self::ADMIN,
            'unit' => self::PER_MILLION[0],
            'unitLong' => self::PER_MILLION[1],
            'previousIn' => self::PREVIOUS['priceIn'],
            'previousOut' => self::PREVIOUS['priceOut'],
            'previousCacheRead' => self::PREVIOUS['cacheRead'],
            'priceIn' => self::CHARGED['priceIn'],
            'priceOut' => self::CHARGED['priceOut'],
            'id' => (int) $row['BID'],
            'key' => $key,
            'readWithoutKey' => null === $row['BCATALOGKEY'] ? 1 : 0,
            'service' => (string) $row['BSERVICE'],
            'name' => (string) $row['BNAME'],
            'tag' => (string) $row['BTAG'],
            'providerId' => (string) $row['BPROVID'],
            'inUnit' => (string) $row['BINUNIT'],
            'outUnit' => (string) $row['BOUTUNIT'],
            'quality' => (float) $row['BQUALITY'],
            'rating' => (float) $row['BRATING'],
            'prevJson' => (string) $row['BJSON'],
        ]);
    }

    private function same(mixed $value, float $price): bool
    {
        return is_numeric($value) && abs((float) $value - $price) < self::PRICE_EPSILON;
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
