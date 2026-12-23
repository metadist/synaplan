<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Author the Kimi K2.6 cache-read rate (BIDs 202/203) on existing installs (#4047).
 *
 * Read 2026-12-22 from https://api.deepinfra.com/models/moonshotai/Kimi-K2.6:
 * 0.000075 cents per input token and `rate_per_input_token_cached` 0.2, so
 * $0.75 per 1M input tokens and $0.15 per 1M cached ones. The rows authored no
 * `cache_read_price_per_1M`, so billing fell back to
 * CachePriceResolver::CACHE_READ_DISCOUNT_DEFAULT (0.5x) and charged $0.375,
 * two and a half times the provider's rate. Input and output prices are
 * unchanged.
 *
 * Two states of a row are written, each with or without a stored fingerprint:
 *
 *   - the previous catalog snapshot;
 *   - the row an install seeded before 2026-07-13 still holds.
 *     {@see Version20260713190000} pinned it to DeepInfra and changed its price
 *     with raw SQL and kept `BJSON.__catalog_fingerprint` as it was. ModelSeeder
 *     has taken it for an operator's edit since, so no catalog change reached
 *     it, and {@see Version20261209160000} undoes only the `tool_use` append.
 *
 * Any other difference is an operator's edit and keeps the whole row as it is.
 * The full BJSON is written with the fingerprint of the corrected catalog row,
 * so ModelSeeder manages both states from here on. BJSON is the only column that
 * changes, and the UPDATE matches the BJSON that was read: an edit of another
 * column that lands in between is not overwritten, and ModelSeeder sees it as
 * an edit because the fingerprint no longer matches the row.
 *
 * Price history stays as it is: the price sync does not match these rows to a
 * LiteLLM entry, so an open interval on them is an administrator's.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20261222180000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    public function getDescription(): string
    {
        return 'Author the Kimi K2.6 cache-read rate of $0.15/1M (BIDs 202/203) '
            .'with matching BJSON fingerprints (#4047).';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->correctedRows() as $model) {
            $row = $this->connection->fetchAssociative(
                'SELECT BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BID = :id',
                ['id' => $model['id']],
            );
            if (false === $row || !$this->mayWrite($model, $row)) {
                continue;
            }

            $json = $model['json'];
            $json['__catalog_fingerprint'] = $this->fingerprint($model);

            $this->addSql('UPDATE BMODELS SET BJSON = :json WHERE BID = :id AND BJSON = :prevJson', [
                'json' => json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                'id' => $model['id'],
                'prevJson' => (string) $row['BJSON'],
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Removing the rate would bill every Kimi K2.6 cache
        // hit at two and a half times the provider's rate again.
    }

    /**
     * Whether the row is one of the two states the class comment names.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $row   raw BMODELS row
     */
    private function mayWrite(array $model, array $row): bool
    {
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return false;
        }
        $stored = $json['__catalog_fingerprint'] ?? null;
        unset($json['__catalog_fingerprint']);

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

        $previous = $model;
        unset($previous['json']['cache_read_price_per_1M']);
        $seeded = $this->rowBeforeThePin($model);
        $pinned = $seeded;
        $pinned['providerId'] = $model['providerId'];
        $pinned['priceIn'] = $model['priceIn'];
        $pinned['priceOut'] = $model['priceOut'];
        $pinned['json']['params']['model'] = $model['providerId'];

        return match ($current) {
            $this->fingerprint($previous) => null === $stored || $stored === $current,
            $this->fingerprint($pinned) => null === $stored || $stored === $this->fingerprint($seeded),
            default => false,
        };
    }

    /**
     * The row as ModelCatalog authored it from 2026-04-23 until the pin of
     * 2026-07-13, the only catalog version before it.
     *
     * @param array<string, mixed> $model corrected catalog row
     *
     * @return array<string, mixed>
     */
    private function rowBeforeThePin(array $model): array
    {
        $json = match ($model['id']) {
            202 => [
                'description' => 'Kimi K2.6 via HuggingFace - 1T parameter MoE (32B active) flagship for long-horizon coding, agentic workflows, and reasoning. 262K context. Routed through HF Inference Providers.',
                'max_tokens' => 16384,
                'params' => ['model' => 'moonshotai/Kimi-K2.6'],
                'features' => ['vision', 'reasoning', 'tool_use'],
                'meta' => ['context_window' => '262144', 'max_output' => '16384', 'routed_via' => 'huggingface'],
            ],
            203 => [
                'description' => 'Kimi K2.6 via HuggingFace for image analysis and vision tasks. Flagship multimodal Kimi model.',
                'prompt' => 'Describe the image in detail. Extract any text you see.',
                'params' => ['model' => 'moonshotai/Kimi-K2.6'],
                'meta' => ['supports_images' => true, 'routed_via' => 'huggingface'],
            ],
        };

        return ['providerId' => 'moonshotai/Kimi-K2.6', 'priceIn' => 0.60, 'priceOut' => 3.00, 'json' => $json] + $model;
    }

    /**
     * Snapshots of BIDs 202/203 exactly as authored in ModelCatalog on
     * 2026-12-22 — values AND json key order, because the fingerprint hashes
     * the encoded payload.
     *
     * @return list<array<string, mixed>>
     */
    private function correctedRows(): array
    {
        return [
            [
                'id' => 202,
                'service' => 'HuggingFace',
                'name' => 'Kimi K2.6',
                'tag' => 'chat',
                'providerId' => 'moonshotai/Kimi-K2.6:deepinfra',
                'priceIn' => 0.75,
                'inUnit' => 'per1M',
                'priceOut' => 3.50,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 1,
                'json' => [
                    'description' => 'Kimi K2.6 via HuggingFace - 1T parameter MoE (32B active) flagship for long-horizon coding, agentic workflows, and reasoning. 262K context. Pinned to DeepInfra.',
                    'max_tokens' => 16384,
                    'params' => ['model' => 'moonshotai/Kimi-K2.6:deepinfra'],
                    'features' => ['vision', 'reasoning', 'tool_use'],
                    'cache_read_price_per_1M' => 0.15,
                    'meta' => ['context_window' => '262144', 'max_output' => '16384', 'routed_via' => 'huggingface'],
                ],
            ],
            [
                'id' => 203,
                'service' => 'HuggingFace',
                'name' => 'Kimi K2.6 (Vision)',
                'tag' => 'pic2text',
                'providerId' => 'moonshotai/Kimi-K2.6:deepinfra',
                'priceIn' => 0.75,
                'inUnit' => 'per1M',
                'priceOut' => 3.50,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 1,
                'json' => [
                    'description' => 'Kimi K2.6 via HuggingFace for image analysis and vision tasks. Flagship multimodal Kimi model. Pinned to DeepInfra.',
                    'prompt' => 'Describe the image in detail. Extract any text you see.',
                    'params' => ['model' => 'moonshotai/Kimi-K2.6:deepinfra'],
                    'features' => ['vision'],
                    'cache_read_price_per_1M' => 0.15,
                    'meta' => ['supports_images' => true, 'routed_via' => 'huggingface'],
                ],
            ],
        ];
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that can
     * drift). Same contract as Version20261008120000.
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
