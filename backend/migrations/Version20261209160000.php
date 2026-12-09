<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hand the chat rows {@see Version20260902120000} froze back to ModelSeeder.
 *
 * That migration appended `tool_use` to BJSON.features with raw SQL and kept
 * `BJSON.__catalog_fingerprint` as it was. ModelSeeder compares the stored
 * fingerprint with the row, took every such row for an admin edit and has
 * preserved it ever since, so no catalog change reached it again: no
 * description, meta or cache rate. {@see Version20261209150000} found this on
 * the Groq gpt-oss rows and repaired only those two.
 *
 * The append was the only write. This migration undoes it in memory, exactly as
 * the SQL did it: a `features` key the append created is dropped, and a
 * `tool_use` appended to an existing list, the empty list included, is popped.
 * When one of those rows hashes to the stored fingerprint, nothing else
 * changed since the seed, and the
 * fingerprint is refreshed for the row as it stands. The next seed then rolls
 * the current catalog into the row, as for every other managed row, and keeps
 * `tool_use`, which the catalog now lists on these rows.
 *
 * Any other difference is an operator's edit or a price sync's write and keeps
 * the row frozen as before: no admin edit is overwritten. Prices do not change
 * here; the seeder writes them only where the catalog moved.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Seed\ModelSeeder
 */
final class Version20261209160000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const FINGERPRINT_KEY = '__catalog_fingerprint';

    private const TOOL_USE = 'tool_use';

    /**
     * The rows Version20260902120000 wrote, selected the same way:
     * service + provider id on a `chat` row.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const TARGETS = [
        ['OpenAI', 'gpt-4o-mini'],
        ['OpenAI', 'gpt-5.4'],
        ['OpenAI', 'gpt-5.5'],
        ['OpenAI', 'gpt-5.5-pro'],
        ['OpenAI', 'gpt-5.6-sol'],
        ['OpenAI', 'gpt-5.6-terra'],
        ['OpenAI', 'gpt-5.6-luna'],
        ['OpenAI', 'gpt-5.4-mini'],
        ['OpenAI', 'gpt-5.4-nano'],
        ['Groq', 'qwen/qwen3.6-27b'],
        ['Groq', 'openai/gpt-oss-20b'],
        ['Groq', 'openai/gpt-oss-120b'],
        ['Anthropic', 'claude-haiku-4-5-20251001'],
        ['Anthropic', 'claude-opus-4-8'],
        ['Anthropic', 'claude-fable-5'],
        ['Anthropic', 'claude-sonnet-5'],
        ['Anthropic', 'claude-opus-5'],
        ['Anthropic', 'claude-fable-5-1'],
        ['Google', 'gemini-2.5-pro'],
        ['Google', 'gemini-2.5-flash'],
        ['Google', 'gemini-3.1-pro-preview'],
        ['Google', 'gemini-3.1-flash-lite'],
        ['Google', 'gemini-3.5-flash'],
        ['Google', 'gemini-3-flash-preview'],
        ['Google', 'gemini-2.5-flash-lite'],
        ['Mistral', 'mistral-medium-latest'],
        ['Mistral', 'mistral-large-latest'],
        ['xAI', 'grok-4.6'],
        ['xAI', 'grok-4.5'],
        ['HuggingFace', 'moonshotai/Kimi-K2.5:deepinfra'],
        ['HuggingFace', 'moonshotai/Kimi-K2.6:deepinfra'],
        ['HuggingFace', 'moonshotai/Kimi-K2.7-Code:deepinfra'],
        ['HuggingFace', 'moonshotai/Kimi-K3:deepinfra'],
        ['TrustedTokens', 'zai-org/GLM-5.2'],
        ['TrustedTokens', 'Qwen/Qwen3.6-35B-A3B-FP8'],
        ['TrustedTokens', 'openai/gpt-oss-120b'],
        ['TrustedTokens', 'zai-org/GLM-5.3'],
        ['TrustedTokens', 'zai-org/GLM-5.3-Flash'],
        ['TrustedTokens', 'tngtech/DeepSeek-TNG-R1T2-Chimera'],
        ['TrustedTokens', 'deepseek-ai/DeepSeek-V4-Flash'],
        ['TrustedTokens', 'deepseek-ai/DeepSeek-V4-Flash-0731'],
        ['TrustedTokens', 'deepseek-ai/DeepSeek-V4-Pro-0813'],
    ];

    public function getDescription(): string
    {
        return 'Refresh the catalog fingerprint of chat rows the tool_use append froze, so ModelSeeder manages them again';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TARGETS as [$service, $providerId]) {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT BID, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BSERVICE = :service AND BPROVID = :providerId AND BTAG = 'chat'",
                ['service' => $service, 'providerId' => $providerId],
            );
            foreach ($rows as $row) {
                $json = $this->restampedJson($row);
                if (null !== $json) {
                    $this->queueRestamp($row, $json);
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Restoring the stale fingerprint would freeze the
        // rows out of every catalog update again.
    }

    /**
     * BJSON with a fingerprint of the row as it stands, when the append is the
     * only change since the seed. Null for any other row.
     *
     * @param array<string, mixed> $row raw BMODELS row
     */
    private function restampedJson(array $row): ?string
    {
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return null;
        }
        $stored = $json[self::FINGERPRINT_KEY] ?? null;
        if (!is_string($stored)) {
            return null;
        }

        $current = $this->fingerprint($row, $json);
        if ($stored === $current) {
            return null;
        }
        $matches = array_filter(
            $this->beforeTheAppend($json),
            fn (array $seeded): bool => $stored === $this->fingerprint($row, $seeded),
        );
        if ([] === $matches) {
            return null;
        }

        $json[self::FINGERPRINT_KEY] = $current;

        return json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * BJSON as it may have been before Version20260902120000 wrote it. That
     * migration set `features: ["tool_use"]` where the key was missing and
     * appended `tool_use` to a list that lacked it, the empty list included, so
     * `["tool_use"]` has two possible origins. A list that already held
     * `tool_use` was not written, so it is not undone either.
     *
     * @param array<string, mixed> $json
     *
     * @return list<array<string, mixed>>
     */
    private function beforeTheAppend(array $json): array
    {
        $features = $json['features'] ?? null;
        if (!is_array($features) || !array_is_list($features) || self::TOOL_USE !== end($features)) {
            return [];
        }

        array_pop($features);
        if (in_array(self::TOOL_USE, $features, true)) {
            return [];
        }
        $appended = $json;
        $appended['features'] = $features;
        if ([] !== $features) {
            return [$appended];
        }

        unset($json['features']);

        return [$json, $appended];
    }

    /**
     * Only the fingerprint changes. The UPDATE matches every catalog-owned
     * column of the row that was read, because addSql runs after up() returns
     * and an edit in between must not be stamped as the catalog's.
     *
     * @param array<string, mixed> $read raw BMODELS row
     */
    private function queueRestamp(array $read, string $json): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BJSON = :json
             WHERE BID = :id
               AND BSERVICE = :service
               AND BNAME = :name
               AND BTAG = :tag
               AND BPROVID = :providerId
               AND BINUNIT = :inUnit
               AND BOUTUNIT = :outUnit
               AND ABS(BPRICEIN - :priceIn) < 0.000001
               AND ABS(BPRICEOUT - :priceOut) < 0.000001
               AND ABS(BQUALITY - :quality) < 0.000001
               AND ABS(BRATING - :rating) < 0.000001
               AND BJSON = :prevJson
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
     * can drift). Same contract as Version20261209150000.
     *
     * @param array<string, mixed> $row  raw BMODELS row
     * @param array<string, mixed> $json its BJSON
     */
    private function fingerprint(array $row, array $json): string
    {
        unset($json[self::FINGERPRINT_KEY]);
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
