<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Convert the TrustedTokens rows (BIDs 310, 311, 312, 331, 332, 333, 334) from
 * euro figures to US dollars, and raise GLM-5.3-Flash to the published rate.
 *
 * TrustedTokens publishes EUR per 1M tokens. Read 2026-12-09 from
 * https://trustedtokens.eu/api/public/models and https://trustedtokens.eu/models
 * (input / output / cached): Qwen3.6-35B-A3B-FP8 €0.25 / €1.50 / €0.05,
 * gpt-oss-120b €0.15 / €0.60 / €0.05, GLM-5.3 €1.50 / €4.50 / €0.30,
 * GLM-5.3-Flash €0.30 / €0.60 / €0.06, DeepSeek-TNG-R1T2-Chimera €1.00 / €3.00 /
 * €0.20. The catalog held those euro figures as dollars, and GLM-5.3-Flash still
 * at the earlier 0.15 / 0.30 / 0.03. It now holds the conversion at the ECB rate
 * of 2026-11-06, 1 EUR = 1.1165 USD, the rate the Scaleway rows use.
 *
 * A bare price UPDATE without refreshing `BJSON.__catalog_fingerprint` freezes
 * the row out of every future catalog update ({@see Version20260907120000}).
 * Writing the full catalog snapshot with a matching fingerprint keeps the row
 * under catalog management.
 *
 * Guarded the way ModelSeeder decides it may manage a row, so an admin edit of
 * any catalog-owned field keeps the whole row as the operator left it, and an
 * open admin price-history interval keeps both the row and its history. Two
 * states are written (see mayWrite()):
 *
 *   - a row at the previous price whose fingerprint still matches it, whichever
 *     catalog version seeded it. The seeder would apply the catalog to that row
 *     as well;
 *   - a row from before the fingerprint existed that equals the previous
 *     catalog snapshot.
 *
 * A row a price sync stamped is left to the seeder. LiteLLM does not list these
 * models, so no sync has written them.
 *
 * Billing reads the open price-history interval before the model row. Once the
 * row holds the corrected rate, an open interval a sync or a migration wrote at
 * another rate is closed and the catalog rate opens. Earlier intervals stay as
 * they were.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20261209170000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    /**
     * The rates the rows were seeded with: the euro figures, and for
     * GLM-5.3-Flash the euro figures of the earlier list.
     *
     * @var array<int, array{priceIn: float, priceOut: float, cacheRead: float}>
     */
    private const PREVIOUS_RATES = [
        310 => ['priceIn' => 0.25, 'priceOut' => 1.50, 'cacheRead' => 0.05],
        311 => ['priceIn' => 0.25, 'priceOut' => 1.50, 'cacheRead' => 0.05],
        312 => ['priceIn' => 0.15, 'priceOut' => 0.60, 'cacheRead' => 0.05],
        331 => ['priceIn' => 1.50, 'priceOut' => 4.50, 'cacheRead' => 0.30],
        332 => ['priceIn' => 0.15, 'priceOut' => 0.30, 'cacheRead' => 0.03],
        333 => ['priceIn' => 0.15, 'priceOut' => 0.30, 'cacheRead' => 0.03],
        334 => ['priceIn' => 1.00, 'priceOut' => 3.00, 'cacheRead' => 0.20],
    ];

    public function getDescription(): string
    {
        return 'Convert the TrustedTokens rows (BIDs 310, 311, 312, 331, 332, 333, 334) from euro figures to USD at '
            .'1 EUR = 1.1165 USD, raise GLM-5.3-Flash to the published rate, refresh BJSON fingerprints and move open price history.';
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
            $openAdminIntervals = (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL AND BSOURCE = 'admin'",
                ['id' => $id],
            );
            if ($openAdminIntervals > 0) {
                continue;
            }

            if ($this->mayWrite($model, $row)) {
                $this->queueCatalogUpdate($model, $row);
                $this->queueHistoryRepair($model, $this->storedJson($model));
            } elseif ($this->holdsTheCorrectedRow($model, $row)) {
                $this->queueHistoryRepair($model, (string) $row['BJSON']);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Reinstating the euro figures would under-bill
        // what TrustedTokens charges, and re-break the fingerprint.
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
     * Close an interval a sync or a migration left open at another rate and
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
     * Whether the corrected snapshot may replace the row: one of the two
     * states in the class comment. Anything else is an operator's row, or a
     * row a price sync owns.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $row   raw BMODELS row
     */
    private function mayWrite(array $model, array $row): bool
    {
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json) || array_key_exists('__price_owner', $json)) {
            return false;
        }
        $stored = $json['__catalog_fingerprint'] ?? null;
        unset($json['__catalog_fingerprint']);
        $live = $this->shape($row, $json);
        $previous = self::PREVIOUS_RATES[(int) $model['id']];
        if (abs($live['priceIn'] - $previous['priceIn']) >= 0.000001 || abs($live['priceOut'] - $previous['priceOut']) >= 0.000001) {
            return false;
        }
        $current = $this->fingerprint($live);

        return is_string($stored)
            ? $stored === $current
            : $current === $this->fingerprint($this->previousSnapshot($model));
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
     * The catalog row as it was before this correction.
     *
     * @param array<string, mixed> $model corrected catalog row
     *
     * @return array<string, mixed>
     */
    private function previousSnapshot(array $model): array
    {
        $old = self::PREVIOUS_RATES[(int) $model['id']];
        $previous = $model;
        $previous['priceIn'] = $old['priceIn'];
        $previous['priceOut'] = $old['priceOut'];
        $previous['json']['cache_read_price_per_1M'] = $old['cacheRead'];

        return $previous;
    }

    /**
     * @param array<string, mixed> $row  raw BMODELS row
     * @param array<string, mixed> $json its BJSON without the fingerprint
     *
     * @return array{service: string, name: string, tag: string, providerId: string, priceIn: float, inUnit: string, priceOut: float, outUnit: string, quality: float, rating: float, json: array<string, mixed>}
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
     * @param array<string, mixed> $model corrected catalog row
     */
    private function storedJson(array $model): string
    {
        $json = $model['json'];
        $json['__catalog_fingerprint'] = $this->fingerprint($model);

        return json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * Snapshots of the seven rows exactly as authored in ModelCatalog on
     * 2026-12-09 — values AND json key order, because the fingerprint hashes
     * the encoded payload.
     *
     * @return list<array<string, mixed>>
     */
    private function correctedRows(): array
    {
        return [
            [
                'id' => 310,
                'service' => 'TrustedTokens',
                'name' => 'Qwen3.6 35B',
                'tag' => 'chat',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'Qwen/Qwen3.6-35B-A3B-FP8',
                'priceIn' => 0.2791,
                'inUnit' => 'per1M',
                'priceOut' => 1.6748,
                'outUnit' => 'per1M',
                'quality' => 9,
                'rating' => 1,
                'json' => [
                    'description' => 'Qwen3.6 35B-A3B FP8 via TrustedTokens (Germany) — lightweight multimodal agent with reasoning and tools. ~262K context.',
                    'max_tokens' => 32768,
                    'params' => ['model' => 'Qwen/Qwen3.6-35B-A3B-FP8'],
                    'features' => ['reasoning', 'tool_use', 'vision', 'multilingual'],
                    'cache_read_price_per_1M' => 0.0558,
                    'meta' => [
                        'family' => 'alibaba',
                        'context_window' => '262144',
                        'max_output' => '32768',
                        'host' => 'trustedtokens.eu',
                        'jurisdiction' => 'DE',
                    ],
                ],
            ],
            [
                'id' => 311,
                'service' => 'TrustedTokens',
                'name' => 'Qwen3.6 35B (Vision)',
                'tag' => 'pic2text',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'Qwen/Qwen3.6-35B-A3B-FP8',
                'priceIn' => 0.2791,
                'inUnit' => 'per1M',
                'priceOut' => 1.6748,
                'outUnit' => 'per1M',
                'quality' => 9,
                'rating' => 1,
                'json' => [
                    'description' => 'Qwen3.6 35B vision via TrustedTokens (Germany) — image understanding and OCR-style extraction on sovereign EU infrastructure.',
                    'prompt' => 'Describe the image in detail. Extract any text you see.',
                    'params' => ['model' => 'Qwen/Qwen3.6-35B-A3B-FP8'],
                    'features' => ['vision', 'ocr', 'multilingual'],
                    'cache_read_price_per_1M' => 0.0558,
                    'meta' => [
                        'supports_images' => true,
                        'host' => 'trustedtokens.eu',
                        'jurisdiction' => 'DE',
                    ],
                ],
            ],
            [
                'id' => 312,
                'service' => 'TrustedTokens',
                'name' => 'GPT OSS 120B',
                'tag' => 'chat',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'openai/gpt-oss-120b',
                'priceIn' => 0.1675,
                'inUnit' => 'per1M',
                'priceOut' => 0.6699,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 1,
                'json' => [
                    'description' => 'OpenAI GPT OSS 120B via TrustedTokens (Germany) — open-weight model for reasoning, agentic tasks, and developer use. ~131K context.',
                    'max_tokens' => 16384,
                    'params' => ['model' => 'openai/gpt-oss-120b'],
                    'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                    'cache_read_price_per_1M' => 0.0558,
                    'meta' => [
                        'family' => 'openai',
                        'context_window' => '131072',
                        'max_output' => '16384',
                        'host' => 'trustedtokens.eu',
                        'jurisdiction' => 'DE',
                    ],
                ],
            ],
            [
                'id' => 331,
                'service' => 'TrustedTokens',
                'name' => 'GLM 5.3',
                'tag' => 'chat',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'zai-org/GLM-5.3',
                'priceIn' => 1.6748,
                'inUnit' => 'per1M',
                'priceOut' => 5.0243,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 1,
                'json' => [
                    'description' => 'Z.ai GLM-5.3 via TrustedTokens (Germany) — experimental flagship for coding. Reasoning + tools. ~1M context.',
                    'max_tokens' => 32768,
                    'params' => ['model' => 'zai-org/GLM-5.3'],
                    'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                    'cache_read_price_per_1M' => 0.3350,
                    'meta' => [
                        'family' => 'zhipu',
                        'context_window' => '1048576',
                        'max_output' => '32768',
                        'host' => 'trustedtokens.eu',
                        'jurisdiction' => 'DE',
                    ],
                ],
            ],
            [
                'id' => 332,
                'service' => 'TrustedTokens',
                'name' => 'GLM 5.3 Flash',
                'tag' => 'chat',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'zai-org/GLM-5.3-Flash',
                'priceIn' => 0.3350,
                'inUnit' => 'per1M',
                'priceOut' => 0.6699,
                'outUnit' => 'per1M',
                'quality' => 9,
                'rating' => 1,
                'json' => [
                    'description' => 'Z.ai GLM-5.3-Flash via TrustedTokens (Germany) — experimental fast multimodal model for agentic coding. Reasoning + tools + vision. ~1M context.',
                    'max_tokens' => 32768,
                    'params' => ['model' => 'zai-org/GLM-5.3-Flash'],
                    'features' => ['reasoning', 'tool_use', 'vision', 'code', 'multilingual'],
                    'cache_read_price_per_1M' => 0.0670,
                    'meta' => [
                        'family' => 'zhipu',
                        'context_window' => '1048576',
                        'max_output' => '32768',
                        'host' => 'trustedtokens.eu',
                        'jurisdiction' => 'DE',
                    ],
                ],
            ],
            [
                'id' => 333,
                'service' => 'TrustedTokens',
                'name' => 'GLM 5.3 Flash (Vision)',
                'tag' => 'pic2text',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'zai-org/GLM-5.3-Flash',
                'priceIn' => 0.3350,
                'inUnit' => 'per1M',
                'priceOut' => 0.6699,
                'outUnit' => 'per1M',
                'quality' => 9,
                'rating' => 1,
                'json' => [
                    'description' => 'Z.ai GLM-5.3-Flash vision via TrustedTokens (Germany) — image understanding and OCR-style extraction on sovereign EU infrastructure.',
                    'prompt' => 'Describe the image in detail. Extract any text you see.',
                    'params' => ['model' => 'zai-org/GLM-5.3-Flash'],
                    'features' => ['vision', 'ocr', 'multilingual'],
                    'cache_read_price_per_1M' => 0.0670,
                    'meta' => [
                        'supports_images' => true,
                        'host' => 'trustedtokens.eu',
                        'jurisdiction' => 'DE',
                    ],
                ],
            ],
            [
                'id' => 334,
                'service' => 'TrustedTokens',
                'name' => 'DeepSeek R1T2 Chimera',
                'tag' => 'chat',
                'selectable' => 1,
                'active' => 1,
                'providerId' => 'tngtech/DeepSeek-TNG-R1T2-Chimera',
                'priceIn' => 1.1165,
                'inUnit' => 'per1M',
                'priceOut' => 3.3495,
                'outUnit' => 'per1M',
                'quality' => 9,
                'rating' => 1,
                'json' => [
                    'description' => 'TNG DeepSeek R1T2 Chimera via TrustedTokens (Germany) — production-stable merge of DeepSeek-R1, R1-0528 and V3-0324 for complex coding. Reasoning + tools. ~164K context.',
                    'max_tokens' => 32768,
                    'params' => ['model' => 'tngtech/DeepSeek-TNG-R1T2-Chimera'],
                    'features' => ['reasoning', 'tool_use', 'code', 'multilingual'],
                    'cache_read_price_per_1M' => 0.2233,
                    'meta' => [
                        'context_window' => '163840',
                        'max_output' => '32768',
                        'host' => 'trustedtokens.eu',
                        'jurisdiction' => 'DE',
                    ],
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
