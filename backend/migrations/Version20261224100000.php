<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lower Grok Imagine Image Pro (catalog row 318) to what xAI charges (#4029).
 *
 * xAI retired the id `grok-imagine-image-quality` on 2026-11-02. Requests to
 * it still resolve and are served by `grok-imagine-image-2.0` at quality
 * "low", billed at $0.04 per 1K image and $0.06 per 2K image
 * (https://docs.grok.com/developers/migration/imagine-image-quality-nov-2,
 * read 2026-12-24; two images of 2026-12-09 reported 400000000 and 600000000
 * `cost_in_usd_ticks`). The catalog still held $0.05 and $0.07, so every image
 * was billed 25 percent (1K) or 17 percent (2K) above the provider's price
 * before the margin.
 *
 * The row is found by its identity (service, tag, provider id), not by a fixed
 * BID. The full catalog snapshot is written with a matching
 * `BJSON.__catalog_fingerprint`, so ModelSeeder keeps managing the row; a bare
 * price UPDATE would freeze it out of every later catalog update
 * ({@see Version20260907120000}).
 *
 * Written only where ModelSeeder itself would claim the row:
 *
 *   - the stored fingerprint is that of the row as it stands, so nothing
 *     changed since the catalog last wrote it;
 *   - the row has no fingerprint yet and equals the previous catalog row.
 *     The seeder leaves such a row alone as soon as the catalog moves, so only
 *     this migration reaches it.
 *
 * Any other difference is an operator's edit and keeps the whole row.
 * Operator-owned switches (BSELECTABLE, BACTIVE, BISDEFAULT, BSHOWWHENFREE)
 * are not written.
 *
 * An open price-history interval an administrator wrote keeps a row without a
 * fingerprint: nothing but this migration would write that row. A row whose
 * fingerprint matches is the catalog's by ModelSeeder's rule, and the seed
 * that follows the migrations writes the catalog row whatever the history
 * says, so the migration does not pretend to keep it.
 *
 * Price history needs no repair. The price sync compares a per-image row and
 * never writes it, so no interval of the sync exists for this row, and billing
 * takes the price of an image from `resolution_prices` of the row.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20261224100000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const FINGERPRINT_KEY = '__catalog_fingerprint';

    /** The mark of the catalog id a row was seeded under; kept on the row, not part of a fingerprint. */
    private const ORIGIN_KEY = '__catalog_id';

    /** Per image at 1K and at 2K, as the catalog held them until 2026-12-24. */
    private const PREVIOUS_PRICE_1K = 0.05;
    private const PREVIOUS_PRICE_2K = 0.07;
    private const PREVIOUS_DESCRIPTION = 'xAI Grok Imagine Image Pro - higher-fidelity text-to-image. 1K: $0.05, 2K: $0.07 per image.';

    public function getDescription(): string
    {
        return 'Lower Grok Imagine Image Pro to xAI\'s $0.04 (1K) and $0.06 (2K) per image '
            .'and write a matching BJSON fingerprint so ModelSeeder keeps managing the row (#4029).';
    }

    public function up(Schema $schema): void
    {
        $model = $this->correctedRow();
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BID, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BSERVICE = :service AND BTAG = :tag AND BPROVID = :providerId',
            ['service' => $model['service'], 'tag' => $model['tag'], 'providerId' => $model['providerId']],
        );
        foreach ($rows as $row) {
            $json = json_decode((string) $row['BJSON'], true);
            if (!is_array($json) || !$this->mayWrite($model, $row, $json)) {
                continue;
            }
            if (!is_string($json[self::FINGERPRINT_KEY] ?? null) && $this->anAdministratorSetThePrice((int) $row['BID'])) {
                continue;
            }
            $written = $model['json'];
            $written[self::FINGERPRINT_KEY] = $this->fingerprint($model);
            if (array_key_exists(self::ORIGIN_KEY, $json)) {
                $written[self::ORIGIN_KEY] = $json[self::ORIGIN_KEY];
            }
            $this->queueCatalogUpdate($model, $row, json_encode($written, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Reinstating $0.05 / $0.07 would bill more than
        // xAI charges, and re-break the fingerprint.
    }

    /**
     * Whether ModelSeeder would claim the row (see the class comment). A row
     * that already holds the corrected snapshot is left as it is.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $row   raw BMODELS row
     * @param array<string, mixed> $json  its BJSON
     */
    private function mayWrite(array $model, array $row, array $json): bool
    {
        $stored = $json[self::FINGERPRINT_KEY] ?? null;
        unset($json[self::FINGERPRINT_KEY], $json[self::ORIGIN_KEY]);
        $current = $this->fingerprint([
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
            'json' => $json,
        ]);
        if ($current === $this->fingerprint($model)) {
            return false;
        }

        return is_string($stored)
            ? $stored === $current
            : $current === $this->fingerprint($this->previousRow($model));
    }

    /**
     * An administrator who set a price for the row has an open interval of
     * their own in the price history. Asked for a row without a fingerprint
     * only (see the class comment): that row and the interval stay theirs.
     */
    private function anAdministratorSetThePrice(int $id): bool
    {
        return false !== $this->connection->fetchOne(
            "SELECT 1 FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL AND BSOURCE = 'admin' LIMIT 1",
            ['id' => $id],
        );
    }

    /**
     * The UPDATE matches every catalog-owned column of the row that was read.
     * addSql runs after up() returns, so a price-only WHERE would still
     * overwrite a rename or a JSON edit that landed in between. The text
     * columns and BJSON are compared byte for byte: a collation can ignore
     * case, and a rename that changes only the case is still a rename. The
     * guard does not depend on how an install created BJSON. The numbers are
     * compared as the fingerprint reads them, rounded to six decimals: a
     * price that became another one for the fingerprint is an edit, also when
     * it moved by less than 0.000001.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $read  raw BMODELS row
     */
    private function queueCatalogUpdate(array $model, array $read, string $json): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BNAME = :name,
                   BPRICEIN = :priceIn,
                   BINUNIT = :inUnit,
                   BPRICEOUT = :priceOut,
                   BOUTUNIT = :outUnit,
                   BQUALITY = :quality,
                   BRATING = :rating,
                   BJSON = :json
             WHERE BID = :id
               AND BINARY BSERVICE = :service
               AND BINARY BTAG = :tag
               AND BINARY BPROVID = :providerId
               AND BINARY BNAME = :prevName
               AND BINARY BINUNIT = :prevInUnit
               AND BINARY BOUTUNIT = :prevOutUnit
               AND ROUND(BPRICEIN, 6) = ROUND(:prevPriceIn, 6)
               AND ROUND(BPRICEOUT, 6) = ROUND(:prevPriceOut, 6)
               AND ROUND(BQUALITY, 6) = ROUND(:prevQuality, 6)
               AND ROUND(BRATING, 6) = ROUND(:prevRating, 6)
               AND BINARY BJSON = :prevJson
            SQL, [
            'name' => $model['name'],
            'priceIn' => $model['priceIn'],
            'inUnit' => $model['inUnit'],
            'priceOut' => $model['priceOut'],
            'outUnit' => $model['outUnit'],
            'quality' => $model['quality'],
            'rating' => $model['rating'],
            'json' => $json,
            'id' => (int) $read['BID'],
            'service' => $model['service'],
            'tag' => $model['tag'],
            'providerId' => $model['providerId'],
            'prevName' => (string) $read['BNAME'],
            'prevInUnit' => (string) $read['BINUNIT'],
            'prevOutUnit' => (string) $read['BOUTUNIT'],
            'prevPriceIn' => (float) $read['BPRICEIN'],
            'prevPriceOut' => (float) $read['BPRICEOUT'],
            'prevQuality' => (float) $read['BQUALITY'],
            'prevRating' => (float) $read['BRATING'],
            'prevJson' => (string) $read['BJSON'],
        ]);
    }

    /**
     * The row as ModelCatalog authored it until 2026-12-24.
     *
     * @param array<string, mixed> $model corrected catalog row
     *
     * @return array<string, mixed>
     */
    private function previousRow(array $model): array
    {
        $previous = $model;
        $previous['priceOut'] = self::PREVIOUS_PRICE_1K;
        $previous['json']['description'] = self::PREVIOUS_DESCRIPTION;
        $previous['json']['mode_prices'] = ['output_cost_per_image' => self::PREVIOUS_PRICE_1K];
        $previous['json']['resolution_prices'] = ['1k' => self::PREVIOUS_PRICE_1K, '2k' => self::PREVIOUS_PRICE_2K];

        return $previous;
    }

    /**
     * Snapshot of catalog row 318 exactly as authored in ModelCatalog on
     * 2026-12-24: values AND json key order, because the fingerprint hashes
     * the encoded payload.
     *
     * @return array<string, mixed>
     */
    private function correctedRow(): array
    {
        return [
            'service' => 'xAI',
            'name' => 'Grok Imagine Image Pro',
            'tag' => 'text2pic',
            'providerId' => 'grok-imagine-image-quality',
            'priceIn' => 0,
            'inUnit' => '-',
            'priceOut' => 0.04,
            'outUnit' => 'perpic',
            'quality' => 10,
            'rating' => 1,
            'json' => [
                'description' => 'xAI Grok Imagine Image Pro - higher-fidelity text-to-image. 1K: $0.04, 2K: $0.06 per image.',
                'pricing_mode' => 'per_image',
                'mode_prices' => ['output_cost_per_image' => 0.04],
                'params' => ['model' => 'grok-imagine-image-quality'],
                'default_aspect_ratio' => '1:1',
                'allowed_resolutions' => ['1k', '2k'],
                'default_resolution' => '1k',
                'resolution_prices' => [
                    '1k' => 0.04,
                    '2k' => 0.06,
                ],
            ],
        ];
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that can
     * drift). Same contract as Version20261222180000.
     *
     * @param array<string, mixed> $row
     */
    private function fingerprint(array $row): string
    {
        $payload = [
            'service' => (string) $row['service'],
            'name' => (string) $row['name'],
            'tag' => (string) $row['tag'],
            'providerId' => (string) $row['providerId'],
            'priceIn' => round((float) $row['priceIn'], self::FINGERPRINT_FLOAT_PRECISION),
            'inUnit' => (string) $row['inUnit'],
            'priceOut' => round((float) $row['priceOut'], self::FINGERPRINT_FLOAT_PRECISION),
            'outUnit' => (string) $row['outUnit'],
            'quality' => round((float) $row['quality'], self::FINGERPRINT_FLOAT_PRECISION),
            'rating' => round((float) $row['rating'], self::FINGERPRINT_FLOAT_PRECISION),
            'json' => $row['json'],
        ];

        return hash(
            'sha256',
            (string) json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)
        );
    }
}
