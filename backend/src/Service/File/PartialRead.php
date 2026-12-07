<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * The text an extraction chain falls back to when no step read the whole
 * document: the fullest of the partial reads, marked as partial so nobody
 * downstream takes it for the whole.
 *
 * A candidate is the `[text, meta]` pair a chain step returned, with the
 * gate's verdict in `meta.gate`.
 *
 * @phpstan-type Pair array{0: string, 1: array<string, mixed>}
 */
final class PartialRead
{
    public const QUALITY = 'partial';

    /**
     * Seconds a chain may run before it stops improving on a usable read. A
     * chat upload waits for the chain, so a better read that comes too late
     * is worth less than an honest partial one now.
     */
    public const CHAIN_BUDGET_SECONDS = 45;

    private const DECK_EXTENSIONS = ['ppt', 'pptx', 'odp', 'key'];

    /**
     * @param Pair|null $best
     * @param Pair      $candidate
     *
     * @return Pair the one that says more
     */
    public static function better(?array $best, array $candidate): array
    {
        if (null === $best) {
            return $candidate;
        }

        return self::substance($candidate) > self::substance($best) ? $candidate : $best;
    }

    public static function overBudget(int $startedNs, int $nowNs): bool
    {
        return $nowNs - $startedNs > self::CHAIN_BUDGET_SECONDS * 1_000_000_000;
    }

    /**
     * The candidate as the chain's result: a reading note on top of the text,
     * and the coverage in the meta for callers that tell the user.
     *
     * @param Pair                                               $pair
     * @param list<array{key: string, verdict: string, ms: int}> $attempts
     *
     * @return Pair
     */
    public static function finish(array $pair, array $attempts): array
    {
        [$text, $meta] = $pair;
        $gate = \is_array($meta['gate'] ?? null) ? $meta['gate'] : [];
        $total = \is_int($gate['units'] ?? null) ? $gate['units'] : null;
        $unread = \is_int($gate['unread'] ?? null) ? $gate['unread'] : null;
        $unit = \in_array($meta['ext'] ?? null, self::DECK_EXTENSIONS, true)
            ? ReadingNote::UNIT_SLIDE
            : ReadingNote::UNIT_PAGE;

        $meta['quality'] = self::QUALITY;
        $meta['coverage'] = ['unit' => $unit, 'total' => $total, 'unread' => $unread];
        $meta['attempts'] = $attempts;

        if (!ReadingNote::isPartial($text)) {
            $text = ReadingNote::partial($total, $unread, $unit)."\n\n".$text;
        }

        return [$text, $meta];
    }

    /**
     * What an upload answer says about a partial read, so the person learns
     * it before they ask their question. Empty for a complete read.
     *
     * @param array<string, mixed> $meta the meta an extraction returned
     *
     * @return array{}|array{extraction_quality: string, extraction_coverage: array{unit: string, total: int|null, unread: int|null}}
     */
    public static function report(array $meta): array
    {
        $coverage = $meta['coverage'] ?? null;
        if (self::QUALITY !== ($meta['quality'] ?? null) || !\is_array($coverage)) {
            return [];
        }

        return [
            'extraction_quality' => self::QUALITY,
            'extraction_coverage' => [
                'unit' => ReadingNote::UNIT_SLIDE === ($coverage['unit'] ?? null) ? ReadingNote::UNIT_SLIDE : ReadingNote::UNIT_PAGE,
                'total' => \is_int($coverage['total'] ?? null) ? $coverage['total'] : null,
                'unread' => \is_int($coverage['unread'] ?? null) ? $coverage['unread'] : null,
            ],
        ];
    }

    /**
     * @param Pair $pair
     */
    private static function substance(array $pair): int
    {
        $gate = $pair[1]['gate'] ?? null;

        return \is_array($gate) && \is_int($gate['substance'] ?? null) ? $gate['substance'] : 0;
    }
}
