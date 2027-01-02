<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hand the Higgsfield rows two migrations of July 2026 froze back to
 * ModelSeeder (#4147, item 11).
 *
 * Both migrations changed catalog-owned columns with raw SQL and kept
 * `BJSON.__catalog_fingerprint` as it was. ModelSeeder compares the stored
 * fingerprint with the row, took every such row for an administrator's edit
 * and has preserved it ever since: on an installation that had the row before
 * the migration, no later catalog change reaches it. The catalog has not moved
 * these rows since, so nothing was missed yet. The next change would be.
 *
 *   - {@see Version20260712130000} set `pricing_mode: per_image` and
 *     `mode_prices` on the two image rows (`higgsfield-ai/soul/standard`,
 *     `reve/text-to-image`). The seed before it wrote neither key, so JSON_SET
 *     created both. {@see Version20261224090000} repaired the TheHive rows of
 *     the same migration and left these two.
 *   - {@see Version20260714120000} moved the five video rows from a price per
 *     second to a price per clip: BPRICEOUT, BOUTUNIT and `pricing_mode`.
 *     The seed before it held `pricing_mode: per_second`, so JSON_SET replaced
 *     the value where it stood.
 *
 * The change is undone in memory, exactly as the SQL made it. When the result
 * hashes to the stored fingerprint, nothing else changed since the seed, and
 * the fingerprint is refreshed for the row as it stands. The next seed then
 * rolls the current catalog into the row, as for every other managed row.
 *
 * Any other difference is an operator's edit and keeps the row frozen as
 * before: no edit is overwritten. No price changes here: the fingerprint is
 * the only value written, at its own path, and the rest of BJSON is not read
 * and written back.
 *
 * Only rows of the service Higgsfield are repaired. The catalog holds these
 * provider ids there and nowhere else, so a row of another service with one
 * of them is not the catalog's, although the image migration of July did not
 * ask for the service.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Seed\ModelSeeder
 */
final class Version20270102130000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    /** Not part of a fingerprint: the fingerprint itself and the mark older releases wrote next to the key. */
    private const UNHASHED_KEYS = ['__catalog_fingerprint', '__catalog_id'];

    private const FINGERPRINT_KEY = '__catalog_fingerprint';

    private const SERVICE = 'Higgsfield';

    private const PER_IMAGE = 'per_image';
    private const PER_SECOND = 'per_second';
    private const PER_GENERATION = 'per_generation';

    /**
     * Image rows: provider id => the per-image price the July migration wrote
     * into `mode_prices`.
     *
     * @var array<string, float>
     */
    private const IMAGE_PRICES = [
        'higgsfield-ai/soul/standard' => 0.05,
        'reve/text-to-image' => 0.05,
    ];

    /**
     * Video rows: provider id => the price per clip the July migration wrote
     * and the price per second the seed before it held.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    private const VIDEO_PRICES = [
        'higgsfield-ai/dop/standard' => [2.50, 0.50],
        'kling-video/v2.1/pro/image-to-video' => [3.00, 0.60],
        'kling-video/v2.1/master/image-to-video' => [4.50, 0.90],
        'higgsfield-ai/dop/lite' => [1.25, 0.25],
        'higgsfield-ai/dop/turbo' => [1.75, 0.35],
    ];

    public function getDescription(): string
    {
        return 'Refresh the catalog fingerprint of the Higgsfield image and video rows two migrations of '
            .'July 2026 froze, so ModelSeeder manages them again (#4147)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::IMAGE_PRICES as $providerId => $price) {
            $this->restamp($providerId, fn (array $row, array $json): ?array => $this->beforeThePerImageFlag($row, $json, $price));
        }
        foreach (self::VIDEO_PRICES as $providerId => $prices) {
            $this->restamp($providerId, fn (array $row, array $json): ?array => $this->beforeThePricePerClip($row, $json, $prices));
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Restoring the stale fingerprint would freeze the
        // rows out of every catalog update again.
    }

    /**
     * @param \Closure(array<string, mixed>, array<string, mixed>): ?array{0: array<string, mixed>, 1: array<string, mixed>} $beforeJuly the row and its BJSON as the seed before the July migration wrote them, or null when the row does not hold what that migration wrote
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
            if (self::SERVICE !== $row['BSERVICE'] || !is_array($json) || !is_string($stored)) {
                continue;
            }
            $current = $this->fingerprint($row, $json);
            if ($stored === $current) {
                continue;
            }
            $seeded = $beforeJuly($row, $json);
            if (null === $seeded || $stored !== $this->fingerprint($seeded[0], $seeded[1])) {
                continue;
            }
            $this->queueRestamp($row, $current);
        }
    }

    /**
     * `JSON_SET(BJSON, '$.pricing_mode', 'per_image', '$.mode_prices',
     * JSON_OBJECT('output_cost_per_image', :price)) WHERE BPROVID = :provid`,
     * undone. The seed before it wrote neither key, so both go.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $json
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    private function beforeThePerImageFlag(array $row, array $json, float $price): ?array
    {
        $modePrices = $json['mode_prices'] ?? null;
        if (self::PER_IMAGE !== ($json['pricing_mode'] ?? null)
            || !is_array($modePrices)
            || ['output_cost_per_image'] !== array_keys($modePrices)
            || !$this->isJsonPrice($modePrices['output_cost_per_image'], $price)) {
            return null;
        }
        unset($json['pricing_mode'], $json['mode_prices']);

        return [$row, $json];
    }

    /**
     * `SET BPRICEOUT = :price, BOUTUNIT = 'per_generation', BJSON =
     * JSON_SET(BJSON, '$.pricing_mode', 'per_generation') WHERE BPROVID =
     * :provid AND BSERVICE = 'Higgsfield' AND BOUTUNIT = 'per_second'`, undone.
     * The seed before it held `pricing_mode: per_second` at that place. The
     * service is checked for every row before this is asked.
     *
     * @param array<string, mixed>      $row
     * @param array<string, mixed>      $json
     * @param array{0: float, 1: float} $prices
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    private function beforeThePricePerClip(array $row, array $json, array $prices): ?array
    {
        [$perClip, $perSecond] = $prices;
        if (self::PER_GENERATION !== $row['BOUTUNIT']
            || self::PER_GENERATION !== ($json['pricing_mode'] ?? null)
            || !$this->isPrice($row['BPRICEOUT'], $perClip)) {
            return null;
        }
        $row['BPRICEOUT'] = $perSecond;
        $row['BOUTUNIT'] = self::PER_SECOND;
        $json['pricing_mode'] = self::PER_SECOND;

        return [$row, $json];
    }

    /**
     * Whether a price column holds the price, as the fingerprint sees it: both
     * rounded to its precision. A looser match would take an administrator's
     * 2.5000007 for the migration's 2.50 and rewind it out of sight.
     */
    private function isPrice(mixed $value, float $price): bool
    {
        return is_numeric($value)
            && round((float) $value, self::FINGERPRINT_FLOAT_PRECISION) === round($price, self::FINGERPRINT_FLOAT_PRECISION);
    }

    /**
     * Whether a BJSON value is the price the July migration wrote. BJSON is
     * hashed as it is stored, so only the same value is that price: the
     * number, or the text the driver bound it as. Text that merely reads as
     * the same number ("0.050000000000000001") has another fingerprint: it
     * is an operator's, and the rewind must not take it out of sight.
     */
    private function isJsonPrice(mixed $value, float $price): bool
    {
        if (is_string($value)) {
            return $value === (string) $price;
        }

        return (is_int($value) || is_float($value)) && (float) $value === $price;
    }

    /**
     * Only the fingerprint changes, set at its own path: no other value of
     * BJSON is read and written back, so an empty object stays an object and
     * a large number keeps its digits.
     *
     * The UPDATE matches every catalog-owned column of the row that was read,
     * because addSql runs after up() returns and an edit in between must not
     * be stamped as the catalog's. The text columns and BJSON are compared
     * byte for byte: a collation can ignore case, and the fingerprint does
     * not. The numbers are compared as the fingerprint reads them, rounded to
     * six decimals.
     *
     * @param array<string, mixed> $read raw BMODELS row
     */
    private function queueRestamp(array $read, string $fingerprint): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BJSON = JSON_SET(BJSON, '$.__catalog_fingerprint', :fingerprint)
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
            'fingerprint' => $fingerprint,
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
     * can drift). Same contract as Version20261224090000.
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
