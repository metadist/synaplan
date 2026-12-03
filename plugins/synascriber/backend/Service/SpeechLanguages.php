<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Service;

/**
 * The languages a meeting can be written down in: every language Whisper
 * knows, by the code its transcription API takes, plus "auto" (Whisper
 * listens and decides per window). How well one works depends on the speech
 * server's model; a model tuned for German writes other languages worse.
 */
final class SpeechLanguages
{
    public const AUTO = 'auto';

    /** Whisper's codes: ISO 639-1 where one exists, "haw" and "yue", and "jw" for Javanese. */
    public const CODES = [
        'af', 'am', 'ar', 'as', 'az', 'ba', 'be', 'bg', 'bn', 'bo', 'br', 'bs', 'ca', 'cs', 'cy',
        'da', 'de', 'el', 'en', 'es', 'et', 'eu', 'fa', 'fi', 'fo', 'fr', 'gl', 'gu', 'ha', 'haw',
        'he', 'hi', 'hr', 'ht', 'hu', 'hy', 'id', 'is', 'it', 'ja', 'jw', 'ka', 'kk', 'km', 'kn',
        'ko', 'la', 'lb', 'ln', 'lo', 'lt', 'lv', 'mg', 'mi', 'mk', 'ml', 'mn', 'mr', 'ms', 'mt',
        'my', 'ne', 'nl', 'nn', 'no', 'oc', 'pa', 'pl', 'ps', 'pt', 'ro', 'ru', 'sa', 'sd', 'si',
        'sk', 'sl', 'sn', 'so', 'sq', 'sr', 'su', 'sv', 'sw', 'ta', 'te', 'tg', 'th', 'tk', 'tl',
        'tr', 'tt', 'uk', 'ur', 'uz', 'vi', 'yi', 'yo', 'yue', 'zh',
    ];

    /**
     * Whether a meeting may be offered this language: "auto" or one of Whisper's.
     */
    public static function offerable(string $code): bool
    {
        return self::AUTO === $code || in_array($code, self::CODES, true);
    }
}
