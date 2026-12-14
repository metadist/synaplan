<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bill the transcript of Gemini 3.5 Transcribe (BID 360), not only its audio.
 *
 * Google charges `gemini-3.5-transcribe` in two parts: $2.00 per 1M audio
 * input tokens, published as $0.003 per minute (25 tokens per second), and
 * $12.00 per 1M text output tokens, published as $0.002 per minute (175
 * tokens per minute), about $0.005 per minute together. Read 2026-12-10 from
 * https://aistudio.google.com/docs/pricing. The row held the audio part only
 * (0.003 `permin`, output 0 with unit `-`) since it was added on 2026-09-11,
 * so a minute was billed at $0.003.
 *
 * The row now carries the transcript at the per-minute rate Google publishes:
 * `priceOut` 0.002 `permin`. A `per_second` row bills both prices on the audio
 * duration, so a minute costs $0.005.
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
 * Only the row that is this model is written. Another model that holds id 360
 * is left alone, and so is a row a price sync stamped. A copy of this model
 * that the seeder placed under another id follows on the next seed.
 *
 * Billing reads the open price-history interval before the model row. Nothing
 * opens one for this row today: the price sync skips it, because LiteLLM lists
 * the model per token. Should an install hold an open interval at another rate
 * that is not an admin's, the row would keep billing that rate. So once the row
 * holds the corrected rate, such an interval is closed and the catalog rate
 * opens. Earlier intervals stay as they were.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 */
final class Version20261210143000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const BID = 360;

    /** The row as it was seeded: the audio rate, and no rate for the transcript. */
    private const PREVIOUS_PRICE_IN = 0.003;
    private const PREVIOUS_PRICE_OUT = 0.0;
    private const PREVIOUS_OUT_UNIT = '-';
    private const PREVIOUS_DESCRIPTION = 'Google Gemini 3.5 Transcribe - speech-to-text. ~$0.003/min of audio.';

    public function getDescription(): string
    {
        return 'Bill the transcript of Gemini 3.5 Transcribe (BID 360) at $0.002 per minute on top of the audio, '
            .'refresh the BJSON fingerprint and move open price history.';
    }

    public function up(Schema $schema): void
    {
        $model = $this->correctedRow();
        $row = $this->connection->fetchAssociative(
            'SELECT BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS WHERE BID = :id',
            ['id' => self::BID],
        );
        if (false === $row || !$this->isThisModel($model, $row)) {
            return;
        }
        $openAdminIntervals = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL AND BSOURCE = 'admin'",
            ['id' => self::BID],
        );
        if ($openAdminIntervals > 0) {
            return;
        }

        if ($this->mayWrite($model, $row)) {
            $this->queueCatalogUpdate($model, $row);
            $this->queueHistoryRepair($model, $this->storedJson($model));
        } elseif ($this->holdsTheCorrectedRow($model, $row)) {
            $this->queueHistoryRepair($model, (string) $row['BJSON']);
        }
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty. Reinstating the audio-only rate would under-bill
        // what Google charges, and re-break the fingerprint.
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
            'id' => self::BID,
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
     * Close an open interval at another rate that is not an admin's and open
     * the corrected rate. Both statements run only while BMODELS holds
     * the corrected row, every catalog-owned column and $bjson, so a row the
     * guarded UPDATE skipped or an operator edited after the read keeps its
     * history as well. Earlier intervals stay as they were.
     *
     * The row has no cached-input rate, so the interval it opens has none.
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
                    AND BCACHEPRICEIN IS NULL)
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
            'id' => self::BID,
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
            'json' => $bjson,
            // The clock the app writes and bills price history with.
            'now' => date('Y-m-d H:i:s'),
        ];

        $this->addSql(
            'INSERT INTO BMODEL_PRICE_HISTORY (BMODEL_ID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BCACHEPRICEIN, BSOURCE, BVALID_FROM, BVALID_TO, BCREATED_AT) '
            ."SELECT :id, :priceIn, :inUnit, :priceOut, :outUnit, NULL, 'catalog', :now, NULL, :now FROM BMODEL_PRICE_HISTORY WHERE "
            .$stale.' LIMIT 1',
            $params,
        );
        $this->addSql('UPDATE BMODEL_PRICE_HISTORY SET BVALID_TO = :now WHERE '.$stale, $params);
    }

    /**
     * The seeder can place a catalog model under another id when its own id is
     * taken, so the row at id 360 is this model only while it names the same
     * service, provider id and capability.
     *
     * @param array<string, mixed> $model corrected catalog row
     * @param array<string, mixed> $row   raw BMODELS row
     */
    private function isThisModel(array $model, array $row): bool
    {
        return $row['BSERVICE'] === $model['service']
            && $row['BPROVID'] === $model['providerId']
            && $row['BTAG'] === $model['tag'];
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
        if (abs($live['priceIn'] - self::PREVIOUS_PRICE_IN) >= 0.000001 || abs($live['priceOut'] - self::PREVIOUS_PRICE_OUT) >= 0.000001) {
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
        $previous = $model;
        $previous['priceIn'] = self::PREVIOUS_PRICE_IN;
        $previous['priceOut'] = self::PREVIOUS_PRICE_OUT;
        $previous['outUnit'] = self::PREVIOUS_OUT_UNIT;
        $previous['json']['description'] = self::PREVIOUS_DESCRIPTION;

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
     * Snapshot of the row exactly as authored in ModelCatalog on 2026-12-10 —
     * values AND json key order, because the fingerprint hashes the encoded
     * payload.
     *
     * @return array<string, mixed>
     */
    private function correctedRow(): array
    {
        return [
            'id' => self::BID,
            'service' => 'Google',
            'name' => 'Gemini 3.5 Transcribe',
            'tag' => 'sound2text',
            'selectable' => 1,
            'active' => 1,
            'providerId' => 'gemini-3.5-transcribe',
            'priceIn' => 0.003,
            'inUnit' => 'permin',
            'priceOut' => 0.002,
            'outUnit' => 'permin',
            'quality' => 9,
            'rating' => 1,
            'json' => [
                'description' => 'Google Gemini 3.5 Transcribe - speech-to-text. ~$0.005/min of audio.',
                'pricing_mode' => 'per_second',
                'params' => ['model' => 'gemini-3.5-transcribe'],
                'features' => [],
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
