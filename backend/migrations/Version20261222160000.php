<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Move every stored Gemini 4 Carbon price from the introductory to the regular
 * rate (#4038).
 *
 * Google charges $4 / $20 per 1M and $0.20 per 1M cached input since
 * 2026-12-01 (https://ai.google.dev/gemini-api/docs/pricing, read 2026-12-22);
 * until 2026-11-30 it was $2 / $10 and $0.10. ScheduledPriceSteps billed the
 * regular rate from the date on, also where the introductory price was still
 * stored. That entry is removed together with this migration, so a price left
 * at the introductory rate would be billed as stored, half of what Google
 * charges. Two places can still hold it:
 *
 *   - a BMODELS row the seeder does not write, because an administrator edited
 *     another field of it, or it was not seeded since the date;
 *   - the open BMODEL_PRICE_HISTORY interval, which billing reads before the
 *     row and the seeder never writes.
 *
 * Both move only when they hold exactly the introductory input and output
 * price per 1M tokens, the condition the registry used. Any other price is an
 * operator's and stays. The cached-input rate moves only while it is the
 * introductory one.
 *
 * A row whose stored fingerprint matches it gets the fingerprint of the moved
 * row, so ModelSeeder keeps managing it. A row an administrator edited keeps
 * its stale fingerprint and stays theirs in every other field.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20261222160000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const PROVIDER_ID = 'gemini-4-carbon';

    private const INTRO = ['priceIn' => 2.0, 'priceOut' => 10.0, 'cacheRead' => 0.10];
    private const REGULAR = ['priceIn' => 4.0, 'priceOut' => 20.0, 'cacheRead' => 0.20];

    public function getDescription(): string
    {
        return 'Move stored Gemini 4 Carbon prices (BMODELS and open price history) from the introductory '
            .'$2 / $10 to the regular $4 / $20 per 1M, with a matching BJSON fingerprint (#4038).';
    }

    public function up(Schema $schema): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT BID, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS '
            ."WHERE LOWER(BSERVICE) = 'google' AND BPROVID = :providerId ORDER BY BID",
            ['providerId' => self::PROVIDER_ID],
        );
        foreach ($rows as $row) {
            $this->queueRow($row);
            $this->queueHistory((int) $row['BID']);
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. The introductory price ended on 2026-11-30.
    }

    /**
     * BSELECTABLE / BACTIVE / BISDEFAULT / BSHOWWHENFREE are operator-owned and
     * stay out of the statement, as does every column that is not a price.
     *
     * @param array<string, mixed> $row raw BMODELS row
     */
    private function queueRow(array $row): void
    {
        if (!$this->isIntroPrice($row)) {
            return;
        }
        $json = json_decode((string) $row['BJSON'], true);
        if (!is_array($json)) {
            return;
        }
        $managed = ($json['__catalog_fingerprint'] ?? null) === $this->fingerprint($row, $json);

        if ($this->isIntroCacheRead($json['cache_read_price_per_1M'] ?? null)) {
            $json['cache_read_price_per_1M'] = self::REGULAR['cacheRead'];
        }
        if ($managed) {
            $moved = ['BPRICEIN' => self::REGULAR['priceIn'], 'BPRICEOUT' => self::REGULAR['priceOut']] + $row;
            $json['__catalog_fingerprint'] = $this->fingerprint($moved, $json);
        }

        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BPRICEIN = :priceIn,
                   BPRICEOUT = :priceOut,
                   BJSON = :json
             WHERE BID = :id
               AND ABS(BPRICEIN - :introIn) < 0.000001
               AND ABS(BPRICEOUT - :introOut) < 0.000001
               AND BJSON = :prevJson
            SQL, [
            'priceIn' => self::REGULAR['priceIn'],
            'priceOut' => self::REGULAR['priceOut'],
            'json' => json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
            'id' => $row['BID'],
            'introIn' => self::INTRO['priceIn'],
            'introOut' => self::INTRO['priceOut'],
            'prevJson' => (string) $row['BJSON'],
        ]);
    }

    /**
     * Close the open interval at the introductory price and open one at the
     * regular price under the same source, so an administrator's interval
     * stays an administrator's. Earlier intervals stay as they were.
     *
     * Billing reads only the newest open interval. An older one that was left
     * open is not looked at: reopened from now, it would replace the newer
     * price.
     */
    private function queueHistory(int $modelId): void
    {
        $interval = $this->connection->fetchAssociative(
            'SELECT BID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN FROM BMODEL_PRICE_HISTORY '
            .'WHERE BMODEL_ID = :id AND BVALID_TO IS NULL ORDER BY BVALID_FROM DESC, BID DESC LIMIT 1',
            ['id' => $modelId],
        );
        if (false === $interval || !$this->isIntroPrice($interval)) {
            return;
        }
        $cacheRead = $interval['BCACHEPRICEIN'];
        // The clock the app writes and bills price history with.
        $now = date('Y-m-d H:i:s');
        $this->addSql(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            .'SELECT BMODEL_ID, :priceIn, BINUNIT, :priceOut, BOUTUNIT, :cacheRead, BSOURCE, :now, NULL, :now '
            .'FROM BMODEL_PRICE_HISTORY WHERE BID = :intervalId AND BVALID_TO IS NULL',
            [
                'priceIn' => self::REGULAR['priceIn'],
                'priceOut' => self::REGULAR['priceOut'],
                'cacheRead' => $this->isIntroCacheRead($cacheRead) ? self::REGULAR['cacheRead'] : $cacheRead,
                'now' => $now,
                'intervalId' => $interval['BID'],
            ],
        );
        $this->addSql(
            'UPDATE BMODEL_PRICE_HISTORY SET BVALID_TO = :now WHERE BID = :intervalId AND BVALID_TO IS NULL',
            ['now' => $now, 'intervalId' => $interval['BID']],
        );
    }

    /**
     * @param array<string, mixed> $row raw BMODELS or BMODEL_PRICE_HISTORY row
     */
    private function isIntroPrice(array $row): bool
    {
        // The two spellings of "per 1M tokens" the registry accepted.
        foreach (['BINUNIT', 'BOUTUNIT'] as $unit) {
            if (!in_array(strtolower((string) $row[$unit]), ['per1m', 'per1mtokens'], true)) {
                return false;
            }
        }

        return abs((float) $row['BPRICEIN'] - self::INTRO['priceIn']) < 1e-9
            && abs((float) $row['BPRICEOUT'] - self::INTRO['priceOut']) < 1e-9;
    }

    private function isIntroCacheRead(mixed $cacheRead): bool
    {
        return is_numeric($cacheRead) && abs((float) $cacheRead - self::INTRO['cacheRead']) < 1e-9;
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that can
     * drift). `__catalog_id` is the mark of a catalog row under another id.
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
