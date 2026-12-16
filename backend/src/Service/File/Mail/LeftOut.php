<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * A part of a mail that is not stored, with the reason the mail's text names.
 */
final readonly class LeftOut
{
    public const INLINE_PICTURE = 'a picture inside the text, under 10 KB';
    public const SIGNATURE = 'a signature';
    public const TOO_DEEP = 'a mail nested more than %d deep';
    public const TOO_MANY = 'more than %d attachments';
    public const TREE_FULL = 'more than %d files from one mail';
    public const OUTLOOK_NESTED = 'inside an Outlook mail in a mail; Tika does not hand it out';
    public const NOT_HANDED_OUT = 'Tika did not hand it out';
    public const TYPE_REFUSED = 'file type not accepted';
    public const TOO_LARGE = 'too large';
    public const NOT_STORED = 'not stored: %s';

    /** Reasons a person would want named, as the code the list shows them by. */
    private const CODES = [
        self::TYPE_REFUSED => 'type_refused',
        self::TOO_LARGE => 'too_large',
        self::TOO_MANY => 'too_many',
        self::TREE_FULL => 'too_many',
        self::TOO_DEEP => 'too_deep',
        self::OUTLOOK_NESTED => 'not_handed_out',
        self::NOT_HANDED_OUT => 'not_handed_out',
        self::NOT_STORED => 'not_stored',
    ];

    /** A part nobody sent on purpose: a signature, a logo in the text. */
    private const UNNAMED = [self::SIGNATURE, self::INLINE_PICTURE];

    public function __construct(
        public string $name,
        public string $reason,
    ) {
    }

    /**
     * The code of a reason as the mail's text names it; null for a part
     * that is not worth naming. A reason this class does not know counts
     * as not stored.
     */
    public static function codeOf(string $reason): ?string
    {
        if (\in_array($reason, self::UNNAMED, true)) {
            return null;
        }
        foreach (self::CODES as $template => $code) {
            if (1 === preg_match('/^'.self::pattern($template).'$/su', $reason)) {
                return $code;
            }
        }

        return 'not_stored';
    }

    /**
     * Every reason this class writes, as one regex alternation. A line of
     * the mail's text is split by it, so a bracket in a file name or in the
     * sentence of a failed upload never moves the border between the two.
     */
    public static function reasonPattern(): string
    {
        return implode('|', array_map(self::pattern(...), [...self::UNNAMED, ...array_keys(self::CODES)]));
    }

    private static function pattern(string $template): string
    {
        return str_replace(['%d', '%s'], ['\d+', '.+'], preg_quote($template, '/'));
    }
}
