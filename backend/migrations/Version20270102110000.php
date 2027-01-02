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
 * The rows are found by what they are (service and provider id), not by a
 * fixed BID: an installation can hold them under another id.
 *
 * A row moves only when it holds exactly the previous input and output price
 * per 1M tokens. Any other price is an operator's and stays. The cached-input
 * rate moves only while it is the previous one.
 *
 * A row whose stored fingerprint matches it gets the fingerprint of the moved
 * row, so ModelSeeder keeps managing it. A row an administrator edited in
 * another field keeps that field and its stale fingerprint; ModelSeeder leaves
 * such a row alone, so without this migration it would keep the old price for
 * good.
 *
 * Price history stays as it is. The price sync does not write these rows, so
 * an open interval on them is an administrator's: the price they set, which
 * billing reads before the row.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20270102110000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const PROVIDER_ID = 'moonshotai/Kimi-K3.1-Pro:together';

    private const PREVIOUS = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.20];
    private const CHARGED = ['priceIn' => 1.0, 'priceOut' => 5.0, 'cacheRead' => 0.10];

    /** The spellings of "per 1M tokens" billing accepts. */
    private const PER_MILLION = ['per1m', 'per1mtokens'];

    public function getDescription(): string
    {
        return 'Lower the stored Kimi K3.1 Pro price of the Together pin from $2 / $10 to the $1 / $5 per 1M '
            .'the HuggingFace router charges, with a matching BJSON fingerprint (#4439).';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BID, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS '
            ."WHERE LOWER(BSERVICE) = 'huggingface' AND BPROVID = :providerId ORDER BY BID",
            ['providerId' => self::PROVIDER_ID],
        );
        foreach ($rows as $row) {
            $this->queueRow($row);
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. The previous price is twice what a call costs.
    }

    /**
     * BSELECTABLE / BACTIVE / BISDEFAULT / BSHOWWHENFREE are operator-owned and
     * stay out of the statement, as does every column that is not a price.
     *
     * @param array<string, mixed> $row raw BMODELS row
     */
    private function queueRow(array $row): void
    {
        if (!$this->holdsPreviousPrice($row)) {
            return;
        }
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return;
        }
        $managed = ($json['__catalog_fingerprint'] ?? null) === $this->fingerprint($row, $json);

        $cacheRead = $json['cache_read_price_per_1M'] ?? null;
        if (is_numeric($cacheRead) && abs((float) $cacheRead - self::PREVIOUS['cacheRead']) < 1e-9) {
            $json['cache_read_price_per_1M'] = self::CHARGED['cacheRead'];
        }
        if ($managed) {
            $moved = ['BPRICEIN' => self::CHARGED['priceIn'], 'BPRICEOUT' => self::CHARGED['priceOut']] + $row;
            $json['__catalog_fingerprint'] = $this->fingerprint($moved, $json);
        }

        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BPRICEIN = :priceIn,
                   BPRICEOUT = :priceOut,
                   BJSON = :json
             WHERE BID = :id
               AND ABS(BPRICEIN - :previousIn) < 0.000001
               AND ABS(BPRICEOUT - :previousOut) < 0.000001
               AND BJSON = :prevJson
            SQL, [
            'priceIn' => self::CHARGED['priceIn'],
            'priceOut' => self::CHARGED['priceOut'],
            'json' => json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
            'id' => $row['BID'],
            'previousIn' => self::PREVIOUS['priceIn'],
            'previousOut' => self::PREVIOUS['priceOut'],
            'prevJson' => (string) $row['BJSON'],
        ]);
    }

    /**
     * @param array<string, mixed> $row raw BMODELS row
     */
    private function holdsPreviousPrice(array $row): bool
    {
        foreach (['BINUNIT', 'BOUTUNIT'] as $unit) {
            if (!in_array(strtolower((string) $row[$unit]), self::PER_MILLION, true)) {
                return false;
            }
        }

        return abs((float) $row['BPRICEIN'] - self::PREVIOUS['priceIn']) < 1e-9
            && abs((float) $row['BPRICEOUT'] - self::PREVIOUS['priceOut']) < 1e-9;
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that can
     * drift). `__catalog_id` is the mark older releases wrote next to the key.
     *
     * @param array<string, mixed> $row  raw BMODELS row
     * @param array<string, mixed> $json its decoded BJSON
     */
    private function fingerprint(array $row, array $json): string
    {
        unset($json['__catalog_fingerprint'], $json['__catalog_id']);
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
            (string) json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)
        );
    }
}
