<?php

declare(strict_types=1);

namespace App\Plug\Extraction;

/**
 * What {@see ExtractionSense} found in one extracted text.
 */
final readonly class SenseVerdict
{
    public const OK = 'ok';

    /** Real text, but most of the document is missing from it. */
    public const THIN = 'thin';

    /** Glyphs with no character behind them. */
    public const UNREADABLE = 'unreadable';

    public const EMPTY = 'empty';

    /**
     * @param int      $substance letters and digits in the text
     * @param int|null $units     pages or slides the document has, when known
     * @param int|null $unread    how many of them gave no text
     */
    private function __construct(
        public string $state,
        public int $substance,
        public ?int $units = null,
        public ?int $unread = null,
    ) {
    }

    public static function ok(int $substance, ?int $units = null, ?int $unread = null): self
    {
        return new self(self::OK, $substance, $units, $unread);
    }

    public static function thin(int $substance, ?int $units = null, ?int $unread = null): self
    {
        return new self(self::THIN, $substance, $units, $unread);
    }

    public static function unreadable(int $substance): self
    {
        return new self(self::UNREADABLE, $substance);
    }

    /**
     * @param int|null $units pages or slides that were counted and all found empty
     */
    public static function empty(?int $units = null): self
    {
        return new self(self::EMPTY, 0, $units, $units);
    }
}
