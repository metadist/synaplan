<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hand the rows {@see Version20260713190000} froze back to ModelSeeder (#4077).
 *
 * That migration changed BPRICEIN, BPRICEOUT and BJSON with raw SQL and kept
 * `BJSON.__catalog_fingerprint` as it was. ModelSeeder compares the stored
 * fingerprint with the row, took every such row for an admin edit and has
 * preserved it ever since: on an install that had the row before 2026-07-13,
 * no later catalog change reached it, no description, meta or price.
 * {@see Version20261209160000} repaired the rows a different migration froze
 * and leaves these, because undoing only the `tool_use` append does not give
 * their stored fingerprint.
 *
 * Three kinds of rows are still in the catalog and unrepaired, selected by
 * provider id as the July migration selected them:
 *
 *   - Claude Sonnet 5 (`claude-sonnet-5`): price set to 2.00 / 10.00.
 *   - TheHive image models: BPRICEOUT and `mode_prices` set to the per-image
 *     rate. A day earlier {@see Version20260712130000} had set `pricing_mode`
 *     and `mode_prices` on the same rows, also without a fingerprint, so a
 *     row seeded before that day is rewound past both.
 *   - Groq Whisper and Voxtral Mini Transcribe: `pricing_mode` set to
 *     `per_second`.
 *
 * The July change is undone in memory, exactly as the SQL made it. A chat row
 * also got `tool_use` appended on 2026-09-02, so that append is undone on top.
 * When the result hashes to the stored fingerprint, nothing else changed since
 * the seed, and the fingerprint is refreshed for the row as it stands. The
 * next seed then rolls the current catalog into the row, as for every other
 * managed row.
 *
 * Any other difference is an operator's edit or a price sync's write and keeps
 * the row frozen as before: no admin edit is overwritten. Prices do not change
 * here; the seeder writes them only where the catalog moved.
 *
 * The other rows of the July migration need nothing: the Groq gpt-oss rows
 * ({@see Version20261209150000}), Veo 3.1 Fast ({@see Version20260907120000})
 * and Kimi K2.6 ({@see Version20261222180000}) were repaired by their own
 * migrations, and the rest is retired or gone from the catalog.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Seed\ModelSeeder
 */
final class Version20261224090000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    /** Not part of a fingerprint: the fingerprint itself and the mark of the catalog id a row was seeded under. */
    private const UNHASHED_KEYS = ['__catalog_fingerprint', '__catalog_id'];

    private const FINGERPRINT_KEY = '__catalog_fingerprint';

    private const TOOL_USE = 'tool_use';

    private const PER_SECOND = 'per_second';

    private const PER_IMAGE = 'per_image';

    /**
     * Per-token rows: provider id => [in, out] the July migration wrote and
     * [in, out] the seed before it held (per 1M).
     *
     * @var array<string, array{0: float, 1: float, 2: float, 3: float}>
     */
    private const TOKEN_PRICES = [
        'claude-sonnet-5' => [2.0, 10.0, 3.0, 15.0],
    ];

    /**
     * TheHive per-image rows: provider id => price the July migration wrote
     * and price the seed before it held.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    private const IMAGE_PRICES = [
        'flux-schnell' => [0.003, 0.01],
        'flux-schnell-enhanced' => [0.004, 0.02],
        'sdxl' => [0.003, 0.02],
        'sdxl-enhanced' => [0.004, 0.05],
        'emoji' => [0.004, 0.01],
    ];

    /**
     * Transcription rows the July migration set to per-second billing.
     *
     * @var list<string>
     */
    private const PER_SECOND_STT = [
        'whisper-large-v3',
        'whisper-large-v3-turbo',
        'voxtral-mini-latest',
    ];

    public function getDescription(): string
    {
        return 'Refresh the catalog fingerprint of the Claude Sonnet 5, TheHive, Groq Whisper and Voxtral rows '
            .'the July 2026 price migration froze, so ModelSeeder manages them again (#4077)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TOKEN_PRICES as $providerId => $prices) {
            $this->restamp($providerId, fn (array $row, array $json): array => $this->beforeTheReprice($row, $json, $prices));
        }
        foreach (self::IMAGE_PRICES as $providerId => $prices) {
            $this->restamp($providerId, fn (array $row, array $json): array => $this->beforeTheImagePrice($row, $json, $prices));
        }
        foreach (self::PER_SECOND_STT as $providerId) {
            $this->restamp($providerId, fn (array $row, array $json): array => $this->beforeThePricingMode($row, $json));
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Restoring the stale fingerprint would freeze the
        // rows out of every catalog update again.
    }

    /**
     * @param \Closure(array<string, mixed>, array<string, mixed>): list<array{0: array<string, mixed>, 1: array<string, mixed>}> $beforeJuly the row and its BJSON as they may have been before the July migration wrote them
     */
    private function restamp(string $providerId, \Closure $beforeJuly): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BID, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BPROVID = :providerId',
            ['providerId' => $providerId],
        );
        foreach ($rows as $row) {
            $json = json_decode((string) $row['BJSON'], true);
            $stored = is_array($json) ? ($json[self::FINGERPRINT_KEY] ?? null) : null;
            if (!is_array($json) || !is_string($stored)) {
                continue;
            }
            $current = $this->fingerprint($row, $json);
            if ($stored === $current || !$this->wasSeededAs($stored, $beforeJuly($row, $json))) {
                continue;
            }
            $json[self::FINGERPRINT_KEY] = $current;
            $this->queueRestamp($row, json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Whether the stored fingerprint is that of one of the states.
     *
     * @param list<array{0: array<string, mixed>, 1: array<string, mixed>}> $states
     */
    private function wasSeededAs(string $stored, array $states): bool
    {
        foreach ($states as [$row, $json]) {
            foreach ($this->withAndWithoutTheAppend($row, $json) as $seeded) {
                if ($stored === $this->fingerprint($row, $seeded)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `UPDATE BMODELS SET BPRICEIN = :in, BPRICEOUT = :out WHERE BPROVID = :provid`,
     * undone. A row at another price was written by someone else since.
     *
     * @param array<string, mixed>                          $row
     * @param array<string, mixed>                          $json
     * @param array{0: float, 1: float, 2: float, 3: float} $prices
     *
     * @return list<array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    private function beforeTheReprice(array $row, array $json, array $prices): array
    {
        [$in, $out, $seededIn, $seededOut] = $prices;
        if (!$this->isPrice($row['BPRICEIN'], $in) || !$this->isPrice($row['BPRICEOUT'], $out)) {
            return [];
        }
        $row['BPRICEIN'] = $seededIn;
        $row['BPRICEOUT'] = $seededOut;

        return [[$row, $json]];
    }

    /**
     * BPRICEOUT and `mode_prices` set to the per-image rate, undone. JSON_SET
     * replaced a `mode_prices` the seed had written, or created the key at the
     * end of the object where an older seed had none.
     *
     * {@see Version20260712130000} had written the same rows the day before:
     * `pricing_mode: per_image` and a `mode_prices` at the seeded price. A row
     * seeded before that migration held neither key and has been frozen since
     * then, so each state is also tried without `pricing_mode`.
     *
     * @param array<string, mixed>      $row
     * @param array<string, mixed>      $json
     * @param array{0: float, 1: float} $prices
     *
     * @return list<array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    private function beforeTheImagePrice(array $row, array $json, array $prices): array
    {
        [$price, $seededPrice] = $prices;
        $modePrices = $json['mode_prices'] ?? null;
        if (!$this->isPrice($row['BPRICEOUT'], $price)
            || !is_array($modePrices)
            || ['output_cost_per_image'] !== array_keys($modePrices)
            || !$this->isJsonPrice($modePrices['output_cost_per_image'], $price)) {
            return [];
        }
        $row['BPRICEOUT'] = $seededPrice;
        $replaced = $json;
        $replaced['mode_prices'] = ['output_cost_per_image' => $seededPrice];
        $created = $json;
        unset($created['mode_prices']);
        $states = [[$row, $replaced], [$row, $created]];
        if (self::PER_IMAGE !== ($json['pricing_mode'] ?? null)) {
            return $states;
        }
        foreach ([$replaced, $created] as $beforeJuly12) {
            unset($beforeJuly12['pricing_mode']);
            $states[] = [$row, $beforeJuly12];
        }

        return $states;
    }

    /**
     * `pricing_mode` set to `per_second`, undone: the seed before July wrote
     * no `pricing_mode` on these rows, so JSON_SET created the key.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $json
     *
     * @return list<array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    private function beforeThePricingMode(array $row, array $json): array
    {
        if (self::PER_SECOND !== ($json['pricing_mode'] ?? null)) {
            return [];
        }
        unset($json['pricing_mode']);

        return [[$row, $json]];
    }

    /**
     * {@see Version20260902120000} appended `tool_use` to the `features` of
     * the chat rows it named, Claude Sonnet 5 among them, after the July
     * migration. BJSON as it is, and as it may have been before that append:
     * `features: ["tool_use"]` was set where the key was missing, and
     * `tool_use` was appended to a list that lacked it, the empty list
     * included. A list that already held `tool_use` was not written.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $json
     *
     * @return list<array<string, mixed>>
     */
    private function withAndWithoutTheAppend(array $row, array $json): array
    {
        $features = $json['features'] ?? null;
        if ('chat' !== $row['BTAG'] || !is_array($features) || !array_is_list($features) || self::TOOL_USE !== end($features)) {
            return [$json];
        }
        array_pop($features);
        if (in_array(self::TOOL_USE, $features, true)) {
            return [$json];
        }
        $appended = $json;
        $appended['features'] = $features;
        if ([] !== $features) {
            return [$json, $appended];
        }
        $created = $json;
        unset($created['features']);

        return [$json, $appended, $created];
    }

    /**
     * Whether a price column holds the price, as the fingerprint sees it: both
     * rounded to its precision. A looser match would take an administrator's
     * 0.0030007 for the migration's 0.003 and rewind it out of sight.
     */
    private function isPrice(mixed $value, float $price): bool
    {
        return is_numeric($value)
            && round((float) $value, self::FINGERPRINT_FLOAT_PRECISION) === round($price, self::FINGERPRINT_FLOAT_PRECISION);
    }

    /**
     * Whether a BJSON value is the price. BJSON is hashed as it is written,
     * without rounding, so only the same number is the price the July
     * migration wrote.
     */
    private function isJsonPrice(mixed $value, float $price): bool
    {
        return (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
            && (float) $value === $price;
    }

    /**
     * Only the fingerprint changes. The UPDATE matches every catalog-owned
     * column of the row that was read, because addSql runs after up() returns
     * and an edit in between must not be stamped as the catalog's. The text
     * columns and BJSON are compared byte for byte: a collation can ignore
     * case, and the fingerprint does not. MariaDB creates a JSON column as
     * `utf8mb4_bin`, but the guard must not depend on how an older install
     * created it. The numbers are compared as the fingerprint reads them,
     * rounded to six decimals.
     *
     * @param array<string, mixed> $read raw BMODELS row
     */
    private function queueRestamp(array $read, string $json): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BJSON = :json
             WHERE BID = :id
               AND BINARY BSERVICE = :service
               AND BINARY BNAME = :name
               AND BINARY BTAG = :tag
               AND BINARY BPROVID = :providerId
               AND BINARY BINUNIT = :inUnit
               AND BINARY BOUTUNIT = :outUnit
               AND ROUND(BPRICEIN, 6) = ROUND(:priceIn, 6)
               AND ROUND(BPRICEOUT, 6) = ROUND(:priceOut, 6)
               AND ROUND(BQUALITY, 6) = ROUND(:quality, 6)
               AND ROUND(BRATING, 6) = ROUND(:rating, 6)
               AND BINARY BJSON = :prevJson
            SQL, [
            'json' => $json,
            'id' => (int) $read['BID'],
            'service' => (string) $read['BSERVICE'],
            'name' => (string) $read['BNAME'],
            'tag' => (string) $read['BTAG'],
            'providerId' => (string) $read['BPROVID'],
            'inUnit' => (string) $read['BINUNIT'],
            'outUnit' => (string) $read['BOUTUNIT'],
            'priceIn' => (float) $read['BPRICEIN'],
            'priceOut' => (float) $read['BPRICEOUT'],
            'quality' => (float) $read['BQUALITY'],
            'rating' => (float) $read['BRATING'],
            'prevJson' => (string) $read['BJSON'],
        ]);
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that
     * can drift). Same contract as Version20261209160000, plus the id mark
     * `__catalog_id`, which the fingerprint has left out since 2026-12-15.
     *
     * @param array<string, mixed> $row  raw BMODELS row
     * @param array<string, mixed> $json its BJSON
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
