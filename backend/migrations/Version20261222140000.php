<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Author the Kimi K3 cache-read rate (BIDs 328/329) on existing installs (#4031).
 *
 * Read 2026-12-22 from https://api.deepinfra.com/models/moonshotai/Kimi-K3:
 * 0.000285 cents per input token and `rate_per_input_token_cached` 0.1, so
 * $2.85 per 1M input tokens and $0.285 per 1M cached ones. The rows authored no
 * `cache_read_price_per_1M`, so billing fell back to
 * CachePriceResolver::CACHE_READ_DISCOUNT_DEFAULT (0.5x) and charged $1.425,
 * five times the provider's rate. Input and output prices are unchanged.
 *
 * A bare JSON_SET without refreshing `BJSON.__catalog_fingerprint` freezes the
 * row out of every future catalog update ({@see Version20260907120000}), so the
 * whole BJSON is written with the fingerprint of the corrected catalog row.
 *
 * Only a row that is exactly the previous catalog snapshot is written, with or
 * without a stored fingerprint, so an admin edit of any catalog-owned field
 * keeps the whole row as the operator left it. BJSON is the only column that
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
final class Version20261222140000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    public function getDescription(): string
    {
        return 'Author the Kimi K3 cache-read rate of $0.285/1M (BIDs 328/329) '
            .'with matching BJSON fingerprints (#4031).';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->correctedRows() as $model) {
            $row = $this->connection->fetchAssociative(
                'SELECT BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BID = :id',
                ['id' => $model['id']],
            );
            if (false === $row || !$this->isThePreviousCatalogRow($model, $row)) {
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
        // Deliberately empty. Removing the rate would bill every Kimi K3 cache
        // hit at five times the provider's rate again, and re-break the
        // fingerprint.
    }

    /**
     * Whether the row's catalog-owned columns are the previous catalog
     * snapshot, and a stored fingerprint, when there is one, says so too.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $row   raw BMODELS row
     */
    private function isThePreviousCatalogRow(array $model, array $row): bool
    {
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return false;
        }

        $previousModel = $model;
        unset($previousModel['json']['cache_read_price_per_1M']);
        $previous = $this->fingerprint($previousModel);

        $stored = $json['__catalog_fingerprint'] ?? $previous;
        unset($json['__catalog_fingerprint']);

        return $stored === $previous && $previous === $this->fingerprint([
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
    }

    /**
     * Snapshots of BIDs 328/329 exactly as authored in ModelCatalog on
     * 2026-12-22 — values AND json key order, because the fingerprint hashes
     * the encoded payload.
     *
     * @return list<array<string, mixed>>
     */
    private function correctedRows(): array
    {
        return [
            [
                'id' => 328,
                'service' => 'HuggingFace',
                'name' => 'Kimi K3',
                'tag' => 'chat',
                'providerId' => 'moonshotai/Kimi-K3:deepinfra',
                'priceIn' => 2.85,
                'inUnit' => 'per1M',
                'priceOut' => 14.25,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 1,
                'json' => [
                    'description' => 'Kimi K3 via HuggingFace - 2.8T parameter MoE (104B active) flagship with native vision, always-on thinking, and a 1M-token context window. Pinned to DeepInfra.',
                    'max_tokens' => 32768,
                    'params' => ['model' => 'moonshotai/Kimi-K3:deepinfra'],
                    'features' => ['vision', 'reasoning', 'tool_use'],
                    'cache_read_price_per_1M' => 0.285,
                    'meta' => ['context_window' => '1048576', 'max_output' => '32768', 'routed_via' => 'huggingface', 'forced_thinking' => true],
                ],
            ],
            [
                'id' => 329,
                'service' => 'HuggingFace',
                'name' => 'Kimi K3 (Vision)',
                'tag' => 'pic2text',
                'providerId' => 'moonshotai/Kimi-K3:deepinfra',
                'priceIn' => 2.85,
                'inUnit' => 'per1M',
                'priceOut' => 14.25,
                'outUnit' => 'per1M',
                'quality' => 10,
                'rating' => 1,
                'json' => [
                    'description' => 'Kimi K3 via HuggingFace for image analysis and vision tasks. Native multimodal (MoonViT-V2) with strong document and chart reading. Pinned to DeepInfra.',
                    'prompt' => 'Describe the image in detail. Extract any text you see.',
                    'params' => ['model' => 'moonshotai/Kimi-K3:deepinfra'],
                    'features' => ['vision'],
                    'cache_read_price_per_1M' => 0.285,
                    'meta' => ['supports_images' => true, 'routed_via' => 'huggingface', 'forced_thinking' => true],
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
