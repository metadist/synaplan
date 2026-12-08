<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Plug\Extraction\ExtractionSense;
use App\Plug\Extraction\GateVerdict;

/**
 * The text an extraction chain falls back to when no step read the whole
 * document: the fullest of the partial reads, marked as partial so nobody
 * downstream takes it for the whole.
 *
 * A candidate is the `[text, meta]` pair a chain step returned, with the
 * gate's verdict in `meta.gate`.
 *
 * @phpstan-type Pair array{0: string, 1: array<string, mixed>}
 * @phpstan-type Step array{verdict: string, passed: bool, pair?: Pair, converted?: array{path: string, ext: string, mime: string}}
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
     * How much more a step must say before it overrules a step that counted
     * the pages. Pages found empty are pictures; a step that really read
     * them brings far more text, one that only repeats the same text does not.
     */
    private const CLEARLY_MORE_FACTOR = 2;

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

    /**
     * A step that passed without counting pages or slides does not overrule
     * an earlier step that counted them and found some empty. Tika reads a
     * deck with text on 10 of 40 slides as one flat text; that text looks
     * complete and is the same partial read. Unless the step says clearly
     * more, it becomes one more partial candidate with the known coverage.
     *
     * @param Pair|null $best the best partial read so far
     * @param Step      $step
     *
     * @return Step
     */
    public static function recheck(?array $best, array $step): array
    {
        $pair = $step['pair'] ?? null;
        if (null === $best || null === $pair || !$step['passed']) {
            return $step;
        }

        $known = \is_array($best[1]['gate'] ?? null) ? $best[1]['gate'] : [];
        $units = $known['units'] ?? null;
        $unread = $known['unread'] ?? null;
        $gate = \is_array($pair[1]['gate'] ?? null) ? $pair[1]['gate'] : [];
        if (!\is_int($units) || !\is_int($unread) || $unread < 1 || \is_int($gate['units'] ?? null)) {
            return $step;
        }

        $substance = ExtractionSense::substance(ReadingNote::withoutNotes($pair[0]));
        if ($substance > self::CLEARLY_MORE_FACTOR * self::substance($best)) {
            return $step;
        }

        $pair[1]['gate'] = GateVerdict::thin($substance, $units, $unread)->toArray();

        return ['verdict' => 'thin', 'passed' => false, 'pair' => $pair];
    }

    public static function overBudget(int $startedNs, int $nowNs): bool
    {
        return $nowNs - $startedNs > self::CHAIN_BUDGET_SECONDS * 1_000_000_000;
    }

    /**
     * The candidate as the chain's result: a reading note on top of the text
     * and of its Markdown form (the search index is built from the Markdown
     * when there is one), and the coverage in the meta for callers that tell
     * the user.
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
        // A deck converted to PDF on the way is still a deck to its owner.
        $unit = \in_array($meta['converted_from'] ?? $meta['ext'] ?? null, self::DECK_EXTENSIONS, true)
            ? ReadingNote::UNIT_SLIDE
            : ReadingNote::UNIT_PAGE;

        $meta['quality'] = self::QUALITY;
        $meta['coverage'] = ['unit' => $unit, 'total' => $total, 'unread' => $unread];
        $meta['attempts'] = $attempts;

        $note = ReadingNote::of($text) ?? ReadingNote::partial($total, $unread, $unit);
        if (\is_string($meta['markdown'] ?? null) && '' !== trim($meta['markdown'])) {
            $meta['markdown'] = self::noted($meta['markdown'], $note);
        }

        return [self::noted($text, $note), $meta];
    }

    private static function noted(string $text, string $note): string
    {
        return ReadingNote::isPartial($text) ? $text : $note."\n\n".$text;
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
