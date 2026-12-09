<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Raise the Groq gpt-oss rows (BIDs 75, 76, 220) to Groq's published rate (#3332).
 *
 * Verified 2026-12-09 against https://console.groq.com/docs/model/openai/gpt-oss-20b
 * and https://console.groq.com/docs/model/openai/gpt-oss-120b, per 1M tokens:
 * gpt-oss-20b $0.17 in / $0.09 cached / $0.36 out, gpt-oss-120b $0.33 in /
 * $0.17 cached / $0.71 out. The catalog still held 0.075 / 0.30 and 0.15 / 0.60
 * with no cached rate (billing fell back to half the input rate).
 *
 * A catalog edit alone does NOT reach existing installs while ModelSeeder still
 * recognises the row as unedited — and a bare price UPDATE without refreshing
 * `BJSON.__catalog_fingerprint` freezes the row out of every future catalog
 * update ({@see Version20260907120000}). Writing the full catalog snapshot with
 * a matching fingerprint keeps the row under catalog management.
 *
 * Guarded the way ModelSeeder decides it may manage a row, so an admin edit of
 * any catalog-owned field keeps the whole row as the operator left it, and an
 * open admin price-history interval keeps both the row and its history. Four
 * states are written (see mayWrite()):
 *
 *   - the seeded row at the previous price;
 *   - chat row 75 or 76 at the previous price, frozen by the `tool_use` flag
 *     {@see Version20260902120000} appended without refreshing the fingerprint;
 *   - a row a LiteLLM price sync stamped against an older catalog price, which
 *     the seeder would overwrite as well;
 *   - chat row 75 or 76 a price sync wrote after that freeze. The sync could
 *     not stamp it, so it keeps its first-seed meta and LiteLLM's $0.165 cache
 *     rate, and the seeder never updates it.
 *
 * Billing reads the open price-history interval before the model row. Once the
 * row holds the corrected rate, an open interval the sync or a migration wrote
 * at another rate is closed and the catalog rate opens. Earlier intervals stay
 * as they were.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20261209150000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    /** @var array<int, array{priceIn: float, priceOut: float}> */
    private const PREVIOUS_PRICES = [
        75 => ['priceIn' => 0.075, 'priceOut' => 0.30],
        76 => ['priceIn' => 0.15, 'priceOut' => 0.60],
        220 => ['priceIn' => 0.15, 'priceOut' => 0.60],
    ];

    /**
     * The chat rows {@see Version20260902120000} appended `tool_use` to. BID 220
     * is a memory row that migration never touched.
     */
    private const FROZEN_BY_TOOL_USE = [75, 76];

    /** JSON keys a price sync writes next to the price columns. */
    private const SYNC_PRICE_KEYS = ['pricing_mode', 'cache_read_price_per_1M', 'mode_prices'];

    public function getDescription(): string
    {
        return 'Raise Groq gpt-oss-20b (BID 75) to $0.17 / $0.09 cached / $0.36 and gpt-oss-120b (BIDs 76, 220) '
            .'to $0.33 / $0.17 cached / $0.71, refresh BJSON fingerprints and move open price history (#3332).';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->correctedRows() as $model) {
            $id = (int) $model['id'];
            $row = $this->connection->fetchAssociative(
                'SELECT BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BID = :id',
                ['id' => $id],
            );
            if (false === $row) {
                continue;
            }
            $open = $this->connection->fetchAllAssociative(
                'SELECT BSOURCE, BPRICEIN, BPRICEOUT, BCACHEPRICEIN FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL ORDER BY BVALID_FROM DESC',
                ['id' => $id],
            );
            if (in_array('admin', array_column($open, 'BSOURCE'), true)) {
                continue;
            }

            if ($this->mayWrite($model, $row, $open)) {
                $this->queueCatalogUpdate($model, $row);
                $this->queueHistoryRepair($model, $this->storedJson($model));
            } elseif ($this->holdsTheCorrectedRow($model, $row)) {
                $this->queueHistoryRepair($model, (string) $row['BJSON']);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Reinstating the old rate would under-bill what
        // Groq now charges, and re-break the fingerprint.
    }

    /**
     * The UPDATE matches every catalog-owned column of the row that was read.
     * addSql runs after up() returns, so a price-only WHERE would still
     * overwrite a rename or JSON edit that landed in between.
     *
     * BSELECTABLE / BACTIVE / BISDEFAULT / BSHOWWHENFREE stay out of both
     * clauses: they are operator-owned.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $read  raw BMODELS row
     */
    private function queueCatalogUpdate(array $model, array $read): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BSERVICE = :service,
                   BNAME = :name,
                   BTAG = :tag,
                   BPROVID = :providerId,
                   BPRICEIN = :priceIn,
                   BINUNIT = :inUnit,
                   BPRICEOUT = :priceOut,
                   BOUTUNIT = :outUnit,
                   BQUALITY = :quality,
                   BRATING = :rating,
                   BJSON = :json
             WHERE BID = :id
               AND BSERVICE = :prevService
               AND BNAME = :prevName
               AND BTAG = :prevTag
               AND BPROVID = :prevProviderId
               AND BINUNIT = :prevInUnit
               AND BOUTUNIT = :prevOutUnit
               AND ABS(BPRICEIN - :prevPriceIn) < 0.000001
               AND ABS(BPRICEOUT - :prevPriceOut) < 0.000001
               AND ABS(BQUALITY - :prevQuality) < 0.000001
               AND ABS(BRATING - :prevRating) < 0.000001
               AND BJSON = :prevJson
            SQL, [
            'service' => $model['service'],
            'name' => $model['name'],
            'tag' => $model['tag'],
            'providerId' => $model['providerId'],
            'priceIn' => $model['priceIn'],
            'inUnit' => $model['inUnit'],
            'priceOut' => $model['priceOut'],
            'outUnit' => $model['outUnit'],
            'quality' => $model['quality'],
            'rating' => $model['rating'],
            'json' => $this->storedJson($model),
            'id' => $model['id'],
            'prevService' => (string) $read['BSERVICE'],
            'prevName' => (string) $read['BNAME'],
            'prevTag' => (string) $read['BTAG'],
            'prevProviderId' => (string) $read['BPROVID'],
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
     * Billing reads the open price-history interval before the model row.
     * Close an interval the sync or a migration left open at another rate and
     * open the corrected rate. Both statements run only while BMODELS holds
     * the corrected row, every catalog-owned column and $bjson, so a row the
     * guarded UPDATE skipped or an operator edited after the read keeps its
     * history as well. Earlier intervals stay as they were.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param string               $bjson BMODELS.BJSON the corrected row holds
     */
    private function queueHistoryRepair(array $model, string $bjson): void
    {
        $stale = <<<'SQL'
            BMODEL_ID = :id
               AND BVALID_TO IS NULL
               AND BSOURCE <> 'admin'
               AND NOT (BINUNIT = :inUnit
                    AND BOUTUNIT = :outUnit
                    AND ABS(BPRICEIN - :priceIn) < 0.000001
                    AND ABS(BPRICEOUT - :priceOut) < 0.000001
                    AND ABS(COALESCE(BCACHEPRICEIN, -1) - :cache) < 0.000001)
               AND EXISTS (
                   SELECT 1 FROM BMODELS m
                    WHERE m.BID = :id
                      AND m.BSERVICE = :service
                      AND m.BNAME = :name
                      AND m.BTAG = :tag
                      AND m.BPROVID = :providerId
                      AND m.BINUNIT = :inUnit
                      AND m.BOUTUNIT = :outUnit
                      AND ABS(m.BPRICEIN - :priceIn) < 0.000001
                      AND ABS(m.BPRICEOUT - :priceOut) < 0.000001
                      AND ABS(m.BQUALITY - :quality) < 0.000001
                      AND ABS(m.BRATING - :rating) < 0.000001
                      AND m.BJSON = :json
               )
            SQL;
        $params = [
            'id' => $model['id'],
            'service' => $model['service'],
            'name' => $model['name'],
            'tag' => $model['tag'],
            'providerId' => $model['providerId'],
            'quality' => $model['quality'],
            'rating' => $model['rating'],
            'priceIn' => $model['priceIn'],
            'priceOut' => $model['priceOut'],
            'inUnit' => $model['inUnit'],
            'outUnit' => $model['outUnit'],
            'cache' => $model['json']['cache_read_price_per_1M'],
            'json' => $bjson,
            // The clock the app writes and bills price history with.
            'now' => date('Y-m-d H:i:s'),
        ];

        $this->addSql(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."SELECT :id, :priceIn, :inUnit, :priceOut, :outUnit, :cache, 'catalog', :now, NULL, :now FROM BMODEL_PRICE_HISTORY WHERE "
            .$stale.' LIMIT 1',
            $params,
        );
        $this->addSql('UPDATE BMODEL_PRICE_HISTORY SET BVALID_TO = :now WHERE '.$stale, $params);
    }

    /**
     * Whether the corrected snapshot may replace the row: one of the four
     * states in the class comment. Anything else is an operator's row.
     *
     * @param array<string, mixed>       $model corrected catalog row
     * @param array<string, mixed>       $row   raw BMODELS row
     * @param list<array<string, mixed>> $open  open price-history intervals, newest first
     */
    private function mayWrite(array $model, array $row, array $open): bool
    {
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return false;
        }
        $stored = $json['__catalog_fingerprint'] ?? null;
        unset($json['__catalog_fingerprint']);
        $live = $this->shape($row, $json);
        $current = $this->fingerprint($live);
        $previous = $this->previousSnapshot($model);
        $atPreviousPrice = $this->samePrice($live, $previous);

        if (!is_string($stored) || $stored === $current) {
            if ($atPreviousPrice && $current === $this->fingerprint($previous)) {
                return true;
            }

            return is_string($stored) && $this->syncedAgainstAnOlderCatalog($model, $live, $previous);
        }

        if (!in_array((int) $model['id'], self::FROZEN_BY_TOOL_USE, true) || ['tool_use'] !== ($json['features'] ?? null)) {
            return false;
        }
        $beforeToolUse = $live;
        unset($beforeToolUse['json']['features']);
        if ($atPreviousPrice) {
            return $stored === $this->fingerprint($beforeToolUse);
        }

        return $this->syncedAfterToolUse($beforeToolUse, $previous, $stored, $open);
    }

    /**
     * The sync stamped the row and nothing edited it since: the stamp still
     * hashes to the stored fingerprint. Its snapshot holds an older catalog
     * price, so the seeder would apply the corrected one as well.
     *
     * @param array<string, mixed> $model    corrected catalog row
     * @param array<string, mixed> $live     the row in catalog shape
     * @param array<string, mixed> $previous previous catalog snapshot
     */
    private function syncedAgainstAnOlderCatalog(array $model, array $live, array $previous): bool
    {
        $snapshot = $live['json']['__catalog_price_at_sync'] ?? null;
        if ('litellm' !== ($live['json']['__price_owner'] ?? null) || !is_array($snapshot)) {
            return false;
        }
        $sawTheCorrectedPrice = abs((float) ($snapshot['priceIn'] ?? -1) - $model['priceIn']) < 0.000001
            && abs((float) ($snapshot['priceOut'] ?? -1) - $model['priceOut']) < 0.000001
            && abs((float) ($snapshot['cache_read_price_per_1M'] ?? -1) - $model['json']['cache_read_price_per_1M']) < 0.000001;

        return !$sawTheCorrectedPrice
            && $this->fingerprint($this->withoutPrice($live)) === $this->fingerprint($this->withoutPrice($previous));
    }

    /**
     * Chat row 75 or 76 a price sync wrote after the `tool_use` freeze. The
     * newest open interval is the sync's, at the price and cache rate the row
     * holds, and the row bills per token with no mode prices, as the sync
     * writes it. An admin edit of the cache rate or the billing mode leaves no
     * history interval, so these checks are what keep it. Without the sync's
     * price and keys and without `features`, the row hashes to the fingerprint
     * of its first seed.
     *
     * @param array<string, mixed>       $beforeToolUse the row in catalog shape, without `features`
     * @param array<string, mixed>       $previous      previous catalog snapshot
     * @param list<array<string, mixed>> $open          open price-history intervals, newest first
     */
    private function syncedAfterToolUse(array $beforeToolUse, array $previous, string $stored, array $open): bool
    {
        $latest = $open[0] ?? null;
        if (null === $latest || 'litellm' !== $latest['BSOURCE']
            || !$this->samePrice($beforeToolUse, ['priceIn' => (float) $latest['BPRICEIN'], 'priceOut' => (float) $latest['BPRICEOUT']])) {
            return false;
        }
        $json = $beforeToolUse['json'];
        $cache = $json['cache_read_price_per_1M'] ?? null;
        $sameCache = null === $latest['BCACHEPRICEIN']
            ? null === $cache
            : is_numeric($cache) && abs((float) $cache - (float) $latest['BCACHEPRICEIN']) < 0.000001;
        if (!$sameCache || 'per_token' !== ($json['pricing_mode'] ?? null) || array_key_exists('mode_prices', $json)) {
            return false;
        }

        $beforeSync = $beforeToolUse;
        $beforeSync['priceIn'] = $previous['priceIn'];
        $beforeSync['priceOut'] = $previous['priceOut'];
        foreach (self::SYNC_PRICE_KEYS as $key) {
            unset($beforeSync['json'][$key]);
        }

        return $stored === $this->fingerprint($beforeSync);
    }

    /**
     * The row already holds the corrected snapshot, written by the seeder or
     * an earlier run, and nothing edited it since.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $row   raw BMODELS row
     */
    private function holdsTheCorrectedRow(array $model, array $row): bool
    {
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return false;
        }
        $stored = $json['__catalog_fingerprint'] ?? null;
        unset($json['__catalog_fingerprint']);

        return $stored === $this->fingerprint($model) && $this->fingerprint($this->shape($row, $json)) === $stored;
    }

    /**
     * @param array<string, mixed> $model corrected catalog row
     *
     * @return array<string, mixed>
     */
    private function previousSnapshot(array $model): array
    {
        $old = self::PREVIOUS_PRICES[(int) $model['id']];
        $previous = $model;
        $previous['priceIn'] = $old['priceIn'];
        $previous['priceOut'] = $old['priceOut'];
        unset($previous['json']['cache_read_price_per_1M']);

        return $previous;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function samePrice(array $a, array $b): bool
    {
        return abs((float) $a['priceIn'] - (float) $b['priceIn']) < 0.000001
            && abs((float) $a['priceOut'] - (float) $b['priceOut']) < 0.000001;
    }

    /**
     * @param array<string, mixed> $row  raw BMODELS row
     * @param array<string, mixed> $json its BJSON without the fingerprint
     *
     * @return array<string, mixed>
     */
    private function shape(array $row, array $json): array
    {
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
     * Price columns, the keys a price sync writes and its ownership stamp are
     * dropped, so a pure price write still matches the catalog.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withoutPrice(array $row): array
    {
        $row['priceIn'] = 0.0;
        $row['priceOut'] = 0.0;
        $row['inUnit'] = '';
        $row['outUnit'] = '';
        foreach ([...self::SYNC_PRICE_KEYS, '__price_owner', '__catalog_price_at_sync', 'pricePinned'] as $key) {
            unset($row['json'][$key]);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $model corrected catalog row
     */
    private function storedJson(array $model): string
    {
        $json = $model['json'];
        $json['__catalog_fingerprint'] = $this->fingerprint($model);

        return json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * Snapshots of BIDs 75, 76 and 220 exactly as authored in ModelCatalog on
     * 2026-12-09 — values AND json key order, because the fingerprint hashes
     * the encoded payload.
     *
     * @return list<array<string, mixed>>
     */
    private function correctedRows(): array
    {
        return [
            [
                'id' => 75,
                'service' => 'Groq',
                'name' => 'gpt-oss-20b',
                'tag' => 'chat',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'openai/gpt-oss-20b',
                'priceIn' => 0.17,
                'inUnit' => 'per1M',
                'priceOut' => 0.36,
                'outUnit' => 'per1M',
                'quality' => 9,
                'rating' => 3,
                'json' => [
                    'description' => 'Groq GPT-OSS 20B - 21B-Parameter MoE-Modell. Optimiert für niedrige Latenz und schnelle Inferenz. Sehr schnell durch Groq Hardware.',
                    'max_tokens' => 16384,
                    'params' => ['model' => 'openai/gpt-oss-20b'],
                    'cache_read_price_per_1M' => 0.09,
                    'meta' => ['context_window' => '131072', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'TruePoint Numerics'],
                    'features' => ['tool_use'],
                ],
            ],
            [
                'id' => 76,
                'service' => 'Groq',
                'name' => 'gpt-oss-120b',
                'tag' => 'chat',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'openai/gpt-oss-120b',
                'priceIn' => 0.33,
                'inUnit' => 'per1M',
                'priceOut' => 0.71,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 4,
                'json' => [
                    'description' => 'Groq GPT-OSS 120B - 120B-Parameter MoE-Modell. Für anspruchsvolle agentische Anwendungen. Schnelle Inferenz dank Groq Hardware.',
                    'max_tokens' => 16384,
                    'params' => ['model' => 'openai/gpt-oss-120b'],
                    'cache_read_price_per_1M' => 0.17,
                    'meta' => ['family' => 'openai', 'jurisdiction' => 'US', 'context_window' => '131072', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'TruePoint Numerics'],
                    'features' => ['tool_use'],
                ],
            ],
            [
                'id' => 220,
                'service' => 'Groq',
                'name' => 'gpt-oss-120b',
                'tag' => 'mem',
                'selectable' => 0,
                'active' => 1,
                'providerId' => 'openai/gpt-oss-120b',
                'priceIn' => 0.33,
                'inUnit' => 'per1M',
                'priceOut' => 0.71,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 4,
                'json' => [
                    'description' => 'Groq-hosted gpt-oss-120b for memory extraction. Sub-200 ms TTFT — recommended default for the post-stream memory pipeline.',
                    'max_tokens' => 4096,
                    'is_system' => true,
                    'params' => ['model' => 'openai/gpt-oss-120b'],
                    'cache_read_price_per_1M' => 0.17,
                    'meta' => ['context_window' => '131072', 'max_output' => '16384', 'license' => 'Apache-2.0', 'quantization' => 'TruePoint Numerics'],
                ],
            ],
        ];
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that can
     * drift). Same contract as Version20261115140000.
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
