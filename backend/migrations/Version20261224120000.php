<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bill Gemini TTS by the tokens Google bills, not by the character (#4034).
 *
 * `gemini-3.8-flash-tts` and `gemini-3.8-flash-lite-tts` were stored with a
 * price per input character, converted from Google's audio rate with an
 * assumed 15 characters per second of speech. Google bills the text it reads
 * and the audio it returns by token (25 audio tokens for each second), so a
 * text of numbers, which is spoken slowly, cost several times what the usage
 * row billed. The rows now hold Google's own rates per 1M tokens and
 * `audio_tokens_per_second`; the application bills each call from the tokens
 * of its answer (App\Model\SpeechTokenUsage).
 *
 * Both sides of Google's price step of 2027-01-01 are moved: a row stored at
 * the per-character rate through 2026-12-31 gets the token rates through that
 * date, a row already stored at the rate from 2027-01-01 gets those. Billing
 * picks the side by the time of each request (App\Model\ScheduledPriceSteps),
 * whichever side of the date this migration runs on.
 *
 * What is written:
 *
 *   - Only the price of the row: BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, and
 *     in BJSON `pricing_mode`, `mode_prices.input_cost_per_character` (both
 *     removed) and `audio_tokens_per_second` (added). A name, a description
 *     or a voice an operator changed stays as it is, and so do the
 *     operator-owned switches.
 *   - The catalog fingerprint is written again only where it matched the row
 *     as it stood, so ModelSeeder keeps managing exactly the rows it managed.
 *     An unedited row ends byte for byte on the catalog row.
 *
 * What is kept:
 *
 *   - A row whose price is neither side of the step, in another unit, or not
 *     billed per character: that price is an operator's, and it stays billed
 *     per character.
 *   - A row with an open price-history interval at another price or in
 *     another unit. Billing reads that interval before the row, so it is the
 *     price in force and an operator's. Such a row also loses a matching
 *     fingerprint: the seed that follows the migrations would move the row to
 *     token rates otherwise, and billing would read the per-character
 *     interval as a token price.
 *
 * An open interval that only repeats the row's own per-character price (a
 * price set and set back in the admin) ends now, with the unit it was
 * written in. The row is the price from then on.
 *
 * Idempotent and Galera-safe: raw addSql, no Schema API access (see AGENTS.md —
 * the DBAL comparator throws on that cluster).
 *
 * @see \App\Model\ModelCatalog
 * @see \App\Model\ScheduledPriceSteps
 */
final class Version20261224120000 extends AbstractMigration
{
    /** Must match ModelCatalog::FINGERPRINT_FLOAT_PRECISION. */
    private const FINGERPRINT_FLOAT_PRECISION = 6;

    private const FINGERPRINT_KEY = '__catalog_fingerprint';

    /** The mark of the catalog id a row was seeded under; kept on the row, not part of a fingerprint. */
    private const ORIGIN_KEY = '__catalog_id';

    private const SERVICE = 'Google';
    private const TAG = 'text2sound';

    private const RATE_KEY = 'audio_tokens_per_second';

    /** Google counts 25 audio tokens for each second of speech. */
    private const AUDIO_TOKENS_PER_SECOND = 25;

    private const PER_CHARACTER_MODE = 'per_character';
    private const PER_CHARACTER_UNIT = 'perChar';
    private const PER_CHARACTER_MODE_PRICE = 'input_cost_per_character';
    private const PER_TOKEN_UNIT = 'per1M';

    /** The stored spellings, lowercased, of the per-1M-token unit. */
    private const PER_TOKEN_UNIT_SPELLINGS = ['per1m', 'per1mtokens'];

    private const PRICE_EPSILON = 1e-9;

    /**
     * Provider id => both sides of Google's price step of 2027-01-01: the
     * price per input character the row held, and Google's rates per 1M text
     * input tokens and per 1M audio output tokens.
     *
     * @var array<string, array<string, array{perCharacter: float, textIn: float, audioOut: float}>>
     */
    private const MODELS = [
        'gemini-3.8-flash-tts' => [
            'through 2026-12-31' => ['perCharacter' => 0.000015, 'textIn' => 0.50, 'audioOut' => 9.00],
            'from 2027-01-01' => ['perCharacter' => 0.00003, 'textIn' => 1.00, 'audioOut' => 18.00],
        ],
        'gemini-3.8-flash-lite-tts' => [
            'through 2026-12-31' => ['perCharacter' => 0.00001, 'textIn' => 0.50, 'audioOut' => 6.00],
            'from 2027-01-01' => ['perCharacter' => 0.00002, 'textIn' => 1.00, 'audioOut' => 12.00],
        ],
    ];

    public function getDescription(): string
    {
        return 'Move the Gemini 3.8 TTS rows from a price per character to Google\'s rates per 1M text input '
            .'and audio output tokens, so a call is billed by the tokens of its answer (#4034).';
    }

    public function up(Schema $schema): void
    {
        foreach (self::MODELS as $providerId => $sides) {
            foreach ($this->rowsOf($providerId) as $row) {
                $json = json_decode((string) $row['BJSON'], true);
                $side = is_array($json) ? $this->perCharacterSide($row, $json, $sides) : null;
                if (null === $side) {
                    continue;
                }

                $managed = $this->isManaged($row, $json);
                if ($this->anotherPriceIsInForce((int) $row['BID'], $side['perCharacter'])) {
                    if ($managed) {
                        $this->queueRowUpdate($row, $row, $this->encode($this->without((string) $row['BJSON'], [self::FINGERPRINT_KEY])));
                    }
                    continue;
                }

                $this->queueEndOfTheRepeatedPrice((int) $row['BID']);
                $priced = ['BPRICEIN' => $side['textIn'], 'BINUNIT' => self::PER_TOKEN_UNIT, 'BPRICEOUT' => $side['audioOut'], 'BOUTUNIT' => self::PER_TOKEN_UNIT] + $row;
                $this->queueRowUpdate($row, $priced, $this->encode($this->restamped($this->asTokenRow((string) $row['BJSON']), $priced, $managed)));
            }
        }
    }

    /**
     * Back to the price per character, for a release that bills by the
     * character: it reads a per-token row without tokens and would bill it at
     * zero. A row with an open price-history interval is left alone.
     */
    public function down(Schema $schema): void
    {
        foreach (self::MODELS as $providerId => $sides) {
            foreach ($this->rowsOf($providerId) as $row) {
                $json = json_decode((string) $row['BJSON'], true);
                $side = is_array($json) ? $this->perTokenSide($row, $json, $sides) : null;
                if (null === $side || $this->hasAnOpenInterval((int) $row['BID'])) {
                    continue;
                }

                $priced = ['BPRICEIN' => $side['perCharacter'], 'BINUNIT' => self::PER_CHARACTER_UNIT, 'BPRICEOUT' => 0.0, 'BOUTUNIT' => self::PER_CHARACTER_UNIT] + $row;
                $this->queueRowUpdate($row, $priced, $this->encode($this->restamped(
                    $this->asCharacterRow((string) $row['BJSON'], $side['perCharacter']),
                    $priced,
                    $this->isManaged($row, $json),
                )));
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsOf(string $providerId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT BID, BSERVICE, BNAME, BTAG, BPROVID, BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT, BQUALITY, BRATING, BJSON FROM BMODELS '
            .'WHERE BSERVICE = :service AND BTAG = :tag AND BINARY BPROVID = :providerId',
            ['service' => self::SERVICE, 'tag' => self::TAG, 'providerId' => $providerId],
        );
    }

    /**
     * The side of the step a row billed per character is stored at. Null for
     * a row with any other price, unit or pricing mode: it is not the
     * catalog's price and stays as it is.
     *
     * @param array<string, mixed>                                                      $row
     * @param array<string, mixed>                                                      $json
     * @param array<string, array{perCharacter: float, textIn: float, audioOut: float}> $sides
     *
     * @return array{perCharacter: float, textIn: float, audioOut: float}|null
     */
    private function perCharacterSide(array $row, array $json, array $sides): ?array
    {
        $unit = strtolower(self::PER_CHARACTER_UNIT);
        if (self::PER_CHARACTER_MODE !== ($json['pricing_mode'] ?? null)
            || $unit !== strtolower((string) $row['BINUNIT'])
            || $unit !== strtolower((string) $row['BOUTUNIT'])
            || !$this->same((float) $row['BPRICEOUT'], 0.0)) {
            return null;
        }

        foreach ($sides as $side) {
            if ($this->same((float) $row['BPRICEIN'], $side['perCharacter'])) {
                return $side;
            }
        }

        return null;
    }

    /**
     * The side of the step a row this migration moved is stored at.
     *
     * @param array<string, mixed>                                                      $row
     * @param array<string, mixed>                                                      $json
     * @param array<string, array{perCharacter: float, textIn: float, audioOut: float}> $sides
     *
     * @return array{perCharacter: float, textIn: float, audioOut: float}|null
     */
    private function perTokenSide(array $row, array $json, array $sides): ?array
    {
        if (isset($json['pricing_mode'])
            || !is_numeric($json[self::RATE_KEY] ?? null)
            || !in_array(strtolower((string) $row['BINUNIT']), self::PER_TOKEN_UNIT_SPELLINGS, true)
            || !in_array(strtolower((string) $row['BOUTUNIT']), self::PER_TOKEN_UNIT_SPELLINGS, true)) {
            return null;
        }

        foreach ($sides as $side) {
            if ($this->same((float) $row['BPRICEIN'], $side['textIn']) && $this->same((float) $row['BPRICEOUT'], $side['audioOut'])) {
                return $side;
            }
        }

        return null;
    }

    /**
     * Whether ModelSeeder manages the row: the stored fingerprint is that of
     * the row as it stands.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $json
     */
    private function isManaged(array $row, array $json): bool
    {
        $stored = $json[self::FINGERPRINT_KEY] ?? null;

        return is_string($stored) && $stored === $this->fingerprint($row, $json);
    }

    /**
     * An open price-history interval at another price than the row's own, or
     * in another unit. Billing reads the interval before the row.
     */
    private function anotherPriceIsInForce(int $id, float $perCharacter): bool
    {
        foreach ($this->openIntervals($id) as $interval) {
            $repeatsTheRow = strtolower(self::PER_CHARACTER_UNIT) === strtolower((string) $interval['BINUNIT'])
                && strtolower(self::PER_CHARACTER_UNIT) === strtolower((string) $interval['BOUTUNIT'])
                && $this->same((float) $interval['BPRICEIN'], $perCharacter)
                && $this->same((float) $interval['BPRICEOUT'], 0.0);
            if (!$repeatsTheRow) {
                return true;
            }
        }

        return false;
    }

    private function hasAnOpenInterval(int $id): bool
    {
        return [] !== $this->openIntervals($id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openIntervals(int $id): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT BPRICEIN, BINUNIT, BPRICEOUT, BOUTUNIT FROM BMODEL_PRICE_HISTORY WHERE BMODEL_ID = :id AND BVALID_TO IS NULL',
            ['id' => $id],
        );
    }

    /**
     * Ends an open interval in the per-character unit: the row is billed by
     * token from now on, and a per-character price read as a token price
     * would bill next to nothing. Only reached when every open interval
     * repeats the row's own price, so no price changes with it.
     */
    private function queueEndOfTheRepeatedPrice(int $id): void
    {
        $this->addSql(
            'UPDATE BMODEL_PRICE_HISTORY SET BVALID_TO = :now WHERE BMODEL_ID = :id AND BVALID_TO IS NULL AND LOWER(BINUNIT) = :unit AND LOWER(BOUTUNIT) = :unit',
            // The clock the app writes and bills price history with.
            ['id' => $id, 'unit' => strtolower(self::PER_CHARACTER_UNIT), 'now' => date('Y-m-d H:i:s')],
        );
    }

    /**
     * The JSON of a row billed by token: no per-character pricing, the audio
     * rate added. The keys keep their order and an empty object stays an
     * object. The catalog marks move to the end, where the seeder writes
     * them, so an unedited row ends byte for byte on the catalog row.
     */
    private function asTokenRow(string $raw): \stdClass
    {
        $json = $this->without($raw, ['pricing_mode']);
        if (($json->mode_prices ?? null) instanceof \stdClass) {
            unset($json->mode_prices->{self::PER_CHARACTER_MODE_PRICE});
            if ([] === get_object_vars($json->mode_prices)) {
                unset($json->mode_prices);
            }
        }
        $marks = $this->takeMarks($json);
        $json->{self::RATE_KEY} = self::AUDIO_TOKENS_PER_SECOND;

        return $this->withMarks($json, $marks);
    }

    /**
     * The JSON of a row billed per character, in the order the catalog
     * authored it: the pricing follows the description.
     */
    private function asCharacterRow(string $raw, float $perCharacter): \stdClass
    {
        $json = $this->without($raw, [self::RATE_KEY, 'pricing_mode', 'mode_prices']);
        $marks = $this->takeMarks($json);
        $pricing = ['pricing_mode' => self::PER_CHARACTER_MODE, 'mode_prices' => [self::PER_CHARACTER_MODE_PRICE => $perCharacter]];

        $ordered = new \stdClass();
        if (!property_exists($json, 'description')) {
            foreach ($pricing as $key => $value) {
                $ordered->{$key} = $value;
            }
        }
        foreach (get_object_vars($json) as $key => $value) {
            $ordered->{$key} = $value;
            if ('description' === $key) {
                foreach ($pricing as $pricingKey => $pricingValue) {
                    $ordered->{$pricingKey} = $pricingValue;
                }
            }
        }

        return $this->withMarks($ordered, $marks);
    }

    /**
     * @param list<string> $keys
     */
    private function without(string $raw, array $keys): \stdClass
    {
        $json = json_decode($raw, false, 512, \JSON_THROW_ON_ERROR);
        if (!$json instanceof \stdClass) {
            throw new \UnexpectedValueException('BJSON of a model row is not a JSON object.');
        }
        foreach ($keys as $key) {
            unset($json->{$key});
        }

        return $json;
    }

    /**
     * @return array<string, mixed> the fingerprint and the origin mark, taken off the JSON
     */
    private function takeMarks(\stdClass $json): array
    {
        $marks = [];
        foreach (get_object_vars($json) as $key => $value) {
            if (in_array($key, [self::FINGERPRINT_KEY, self::ORIGIN_KEY], true)) {
                $marks[$key] = $value;
                unset($json->{$key});
            }
        }

        return $marks;
    }

    /**
     * @param array<string, mixed> $marks
     */
    private function withMarks(\stdClass $json, array $marks): \stdClass
    {
        foreach ($marks as $key => $value) {
            $json->{$key} = $value;
        }

        return $json;
    }

    /**
     * A row the seeder managed gets the fingerprint of the row as it will be
     * stored. Any other row keeps the mark it has: it stays an operator's.
     *
     * @param array<string, mixed> $priced the row with its new price columns
     */
    private function restamped(\stdClass $json, array $priced, bool $managed): \stdClass
    {
        if ($managed) {
            $json->{self::FINGERPRINT_KEY} = $this->fingerprint($priced, (array) json_decode($this->encode($json), true, 512, \JSON_THROW_ON_ERROR));
        }

        return $json;
    }

    private function encode(\stdClass $json): string
    {
        return json_encode($json, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * The UPDATE matches every column of the row that was read and that the
     * migration writes or derives the fingerprint from. addSql runs after
     * up() returns, so a narrower WHERE would overwrite an edit that landed
     * in between. The text columns and BJSON are compared byte for byte: a
     * collation can ignore case, and the guard does not depend on how an
     * install created BJSON.
     *
     * @param array<string, mixed> $read   the row as it was read
     * @param array<string, mixed> $priced the row with the price columns to write
     */
    private function queueRowUpdate(array $read, array $priced, string $json): void
    {
        $this->addSql(<<<'SQL'
            UPDATE BMODELS
               SET BPRICEIN = :priceIn,
                   BINUNIT = :inUnit,
                   BPRICEOUT = :priceOut,
                   BOUTUNIT = :outUnit,
                   BJSON = :json
             WHERE BID = :id
               AND BINARY BSERVICE = :service
               AND BINARY BTAG = :tag
               AND BINARY BPROVID = :providerId
               AND BINARY BNAME = :prevName
               AND BINARY BINUNIT = :prevInUnit
               AND BINARY BOUTUNIT = :prevOutUnit
               AND ABS(BPRICEIN - :prevPriceIn) < 0.000000001
               AND ABS(BPRICEOUT - :prevPriceOut) < 0.000000001
               AND ROUND(BQUALITY, 6) = ROUND(:prevQuality, 6)
               AND ROUND(BRATING, 6) = ROUND(:prevRating, 6)
               AND BINARY BJSON = :prevJson
            SQL, [
            'priceIn' => (float) $priced['BPRICEIN'],
            'inUnit' => (string) $priced['BINUNIT'],
            'priceOut' => (float) $priced['BPRICEOUT'],
            'outUnit' => (string) $priced['BOUTUNIT'],
            'json' => $json,
            'id' => (int) $read['BID'],
            'service' => (string) $read['BSERVICE'],
            'tag' => (string) $read['BTAG'],
            'providerId' => (string) $read['BPROVID'],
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

    private function same(float $a, float $b): bool
    {
        return abs($a - $b) < self::PRICE_EPSILON;
    }

    /**
     * Local copy of ModelCatalog::fingerprint() frozen at authoring time, so the
     * migration stays self-contained (migrations must not import app code that can
     * drift). Same contract as Version20261222180000.
     *
     * @param array<string, mixed> $row  raw BMODELS row
     * @param array<string, mixed> $json its BJSON, decoded
     */
    private function fingerprint(array $row, array $json): string
    {
        unset($json[self::FINGERPRINT_KEY], $json[self::ORIGIN_KEY]);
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
