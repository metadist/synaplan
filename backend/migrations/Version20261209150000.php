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
 * Guarded the way ModelSeeder decides it may manage a row: only a row that
 * still holds the previous price and that no admin edited is written, so an
 * admin edit of any catalog-owned field keeps the whole row as the operator
 * left it. One seeded state the seeder misreads as an edit is accepted too: the
 * `tool_use` flag {@see Version20260902120000} appended to the chat rows 75 and
 * 76 without refreshing their fingerprint (see previousCatalogRow()). A row a
 * LiteLLM price sync already wrote is left to the seeder, which applies the new
 * catalog price because the catalog price changed since that sync.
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

    public function getDescription(): string
    {
        return 'Raise Groq gpt-oss-20b (BID 75) to $0.17 / $0.09 cached / $0.36 and gpt-oss-120b (BIDs 76, 220) '
            .'to $0.33 / $0.17 cached / $0.71, and refresh BJSON fingerprints (#3332).';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->correctedRows() as $model) {
            $read = $this->previousCatalogRow($model);
            if (null === $read) {
                continue;
            }

            $this->queueCatalogUpdate($model, $read);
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
        $json = $model['json'];
        $json['__catalog_fingerprint'] = $this->fingerprint($model);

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
            'json' => json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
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
     * The row still holds the previous catalog price and an admin has not
     * edited it since it was seeded.
     *
     * Two seeded states count as unedited. Either the row hashes to its stored
     * fingerprint and to the previous catalog snapshot, or it is a chat row
     * {@see Version20260902120000} appended `features: ["tool_use"]` to without
     * refreshing the fingerprint: then the fingerprint matches the row without
     * that key. ModelSeeder took such a row for an admin edit and never updated
     * it again, so BIDs 75 and 76 still carry the meta of their first seed.
     *
     * @param array<string, mixed> $model corrected catalog row
     *
     * @return array<string, mixed>|null raw BMODELS row when it may be updated
     */
    private function previousCatalogRow(array $model): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => $model['id']],
        );
        if (false === $row) {
            return null;
        }

        $old = self::PREVIOUS_PRICES[(int) $model['id']];
        if (abs((float) $row['BPRICEIN'] - $old['priceIn']) >= 0.000001 || abs((float) $row['BPRICEOUT'] - $old['priceOut']) >= 0.000001) {
            return null;
        }

        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return null;
        }
        $stored = $json['__catalog_fingerprint'] ?? null;
        unset($json['__catalog_fingerprint']);

        $live = [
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
        $current = $this->fingerprint($live);

        $previous = $model;
        $previous['priceIn'] = $old['priceIn'];
        $previous['priceOut'] = $old['priceOut'];
        unset($previous['json']['cache_read_price_per_1M']);

        if (!is_string($stored) || $stored === $current) {
            return $current === $this->fingerprint($previous) ? $row : null;
        }

        $beforeToolUse = $live;
        unset($beforeToolUse['json']['features']);

        return ['tool_use'] === ($json['features'] ?? null) && $stored === $this->fingerprint($beforeToolUse) ? $row : null;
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
