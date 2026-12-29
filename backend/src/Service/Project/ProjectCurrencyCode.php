<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Service\Project\Item\ProjectItemInput;

/**
 * ISO 4217 codes as the board of a project reads and writes them.
 *
 * A project has one currency. A cost that is in another one keeps its
 * amount, and its detail text starts with the code of that currency:
 * "USD" alone, or "USD · " in front of the text. The board has no column
 * for it (owner, 2026-12-29), so that start of the detail is where the
 * currency of such a cost is kept and read from.
 */
final class ProjectCurrencyCode
{
    /** For an account without a language. */
    public const FALLBACK = 'EUR';

    /** What stands between the code and the text of a detail. */
    public const SEPARATOR = ' · ';

    /** The currency an account language stands for until a cost names one. */
    private const OF_LANGUAGE = ['de' => 'EUR', 'en' => 'USD', 'es' => 'EUR', 'fr' => 'EUR', 'tr' => 'TRY'];

    /** Signs a model writes now and then where the code was asked for. */
    private const OF_SIGN = ['€' => 'EUR', '$' => 'USD', '£' => 'GBP', '¥' => 'JPY', '₺' => 'TRY', '₹' => 'INR'];

    /** The codes in use, and two that old papers still name (ANG, BGN). */
    private const CODES = [
        'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF',
        'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC',
        'CUP', 'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS',
        'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR', 'ISK', 'JMD',
        'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW', 'KWD', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL',
        'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD',
        'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD',
        'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SYP', 'SZL',
        'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VES', 'VND',
        'VUV', 'WST', 'XAF', 'XCD', 'XCG', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
    ];

    private function __construct()
    {
    }

    /**
     * The code a model or a person gave, or null when it is none: a text
     * that only looks like a code ("TBD", "N/A") names no currency.
     */
    public static function read(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);
        $code = self::OF_SIGN[$value] ?? strtoupper($value);

        return \in_array($code, self::CODES, true) ? $code : null;
    }

    public static function ofLanguage(?string $language): string
    {
        return self::OF_LANGUAGE[$language ?? ''] ?? self::FALLBACK;
    }

    /** The currency the detail of a cost starts with, null when it names none. */
    public static function ofDetail(?string $detail): ?string
    {
        if (null === $detail || 1 !== preg_match('/^([A-Z]{3})(?:'.preg_quote(self::SEPARATOR, '/').'|$)/u', $detail, $match)) {
            return null;
        }

        return self::read($match[1]);
    }

    /** The detail without the currency it starts with. */
    public static function text(?string $detail): string
    {
        $detail = trim($detail ?? '');
        $code = self::ofDetail($detail);
        if (null === $code) {
            return $detail;
        }

        return trim(mb_substr($detail, mb_strlen($code.self::SEPARATOR)));
    }

    /**
     * The detail of a cost in the given currency; null for the project's
     * own, which no detail names.
     */
    public static function detail(?string $code, ?string $detail): ?string
    {
        $text = self::text($detail);
        if (null === $code) {
            return '' === $text ? null : $text;
        }

        return mb_substr('' === $text ? $code : $code.self::SEPARATOR.$text, 0, ProjectItemInput::DETAIL_MAX);
    }
}
