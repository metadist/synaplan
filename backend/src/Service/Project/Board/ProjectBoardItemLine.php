<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Project\ProjectCurrency;

/**
 * One board item as one line a model reads: kind, state, title and, where
 * set, the time with its weekday, the place, the amount with its currency
 * and the contact.
 * The weekday is there because a model that works it out from the date gets
 * it wrong now and then.
 *
 * Title, place and contact were typed by a person or written by a model, so
 * they are data: one line each, no control or format characters, no angle
 * bracket that could write a tag, no double quote that could end the value.
 * All stand inside quotation marks, so none can write a field of its own.
 */
final class ProjectBoardItemLine
{
    private const SEPARATOR = ' · ';

    /** The two format characters that are part of a word: Persian and Indic scripts and emoji need them. */
    private const JOINERS = '\x{200C}\x{200D}';

    private function __construct()
    {
    }

    /**
     * @param string|null $state    the word for the item's state, when the reader needs another one than the stored state
     * @param string|null $currency the ISO 4217 code of the project's costs; a cost in another one names its own
     */
    public static function of(ProjectItem $item, \DateTimeZone $zone, ?string $state = null, ?string $currency = null): string
    {
        $parts = [
            $item->getKind(),
            $state ?? (ProjectItem::STATE_PROPOSED === $item->getState() ? 'proposed, not confirmed' : $item->getState()),
            '"'.self::value($item->getTitle()).'"',
        ];
        $at = $item->getStartAt() ?? $item->getEndAt();
        if (null !== $at) {
            $parts[] = (ProjectItem::KIND_TASK === $item->getKind() ? 'due ' : '').($item->isAllDay() ? $at->format('D Y-m-d') : $at->setTimezone($zone)->format('D Y-m-d H:i'));
        }
        if (null !== $item->getPlace()) {
            $parts[] = 'at "'.self::value($item->getPlace()).'"';
        }
        if (null !== $item->getAmount()) {
            $parts[] = $item->getAmount().(null === $currency ? '' : ' '.ProjectCurrency::ofItem($item, $currency)).($item->isEstimated() ? ' (estimate)' : '');
        }
        if (null !== $item->getContact() && !self::names($item->getTitle(), $item->getContact())) {
            $parts[] = 'with "'.self::value($item->getContact()).'"';
        }

        return implode(self::SEPARATOR, $parts);
    }

    /** A text a person typed, as one harmless line a model reads. */
    public static function text(string $text): string
    {
        return self::value($text);
    }

    /** Whether the title says the name already: the line would tell it twice ("call Anna with Anna"). */
    private static function names(string $title, string $contact): bool
    {
        return 1 === preg_match('/(?<![\p{L}\p{N}])'.preg_quote(mb_scrub($contact, 'UTF-8'), '/').'(?![\p{L}\p{N}])/iu', mb_scrub($title, 'UTF-8'));
    }

    private static function value(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/(?:[\p{Cc}\p{Zl}\p{Zp}]|(?!['.self::JOINERS.'])\p{Cf})+/u', ' ', $text);
        $text = strtr($text, ['<' => '‹', '>' => '›', '"' => "'"]);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
