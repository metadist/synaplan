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
 * @phpstan-type Step array{verdict: string, passed: bool, down?: bool, refused?: bool, opened?: bool, pair?: Pair, gate?: array<string, mixed>, converted?: array{path: string, ext: string, mime: string}}
 * @phpstan-type Count array{units: int, unread: int, substance: int}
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
     * The fuller of two partial reads. When both counted the same pages, the
     * one that left fewer unread is fuller, however short its text: ten
     * short transcripts say more than forty footers. Otherwise the one with
     * more letters and digits, and the earlier one on a tie.
     *
     * @param Pair|null $best
     * @param Pair      $candidate
     *
     * @return Pair
     */
    public static function better(?array $best, array $candidate): array
    {
        if (null === $best) {
            return $candidate;
        }

        $known = self::countOf($best[1]['gate'] ?? null);
        $new = self::countOf($candidate[1]['gate'] ?? null);
        if (null !== $known && null !== $new && $known['units'] === $new['units'] && $known['unread'] !== $new['unread']) {
            return $new['unread'] < $known['unread'] ? $candidate : $best;
        }

        return self::substance($candidate) > self::substance($best) ? $candidate : $best;
    }

    /**
     * What the chain knows about the document's pages or slides so far: the
     * count of the step that left the fewest unread. A step that found every
     * slide empty has no usable text, and still counted them.
     *
     * @param Count|null $counted
     * @param Step       $step
     *
     * @return Count|null
     */
    public static function counted(?array $counted, array $step): ?array
    {
        $count = $step['passed'] ? null : self::countOf($step['gate'] ?? null);
        if (null === $count || $count['unread'] < 1) {
            return $counted;
        }

        return null === $counted || $count['unread'] < $counted['unread'] ? $count : $counted;
    }

    /**
     * A step that passed without counting pages or slides does not overrule
     * a step that counted them and found some empty. Tika reads a deck as
     * one flat text: the text on 10 of 40 slides, or only the footers of a
     * deck of pictures. Either looks complete and is not.
     *
     * To stand as a complete read, such a step has to bring enough new text
     * to fill the unread pages: {@see ExtractionSense::MIN_UNIT_SUBSTANCE}
     * for each of them, on top of what the counted read had. Repeated lines
     * count once, so a footer on every slide fills nothing, with or without
     * a page number. Otherwise the step is one more partial candidate with
     * the known count.
     *
     * @param Count|null $counted
     * @param Step       $step
     *
     * @return Step
     */
    public static function recheck(?array $counted, array $step): array
    {
        $pair = $step['pair'] ?? null;
        if (null === $counted || null === $pair || !$step['passed'] || null !== self::countOf($pair[1]['gate'] ?? null)) {
            return $step;
        }

        $text = ReadingNote::withoutNotes($pair[0]);
        $needed = $counted['substance'] + $counted['unread'] * ExtractionSense::MIN_UNIT_SUBSTANCE;
        if (ExtractionSense::distinctSubstance($text, $counted['units']) >= $needed) {
            return $step;
        }

        $gate = GateVerdict::thin(ExtractionSense::substance($text), $counted['units'], $counted['unread'])->toArray();
        $pair[1]['gate'] = $gate;

        return ['verdict' => 'thin', 'passed' => false, 'pair' => $pair, 'gate' => $gate];
    }

    /**
     * A partial read that could not count the pages itself takes the total
     * the chain already has, with its own number of pages read. A PDF read
     * that stopped early knows it read 10 pages; an earlier step knows
     * there are 40.
     *
     * @param Count|null $counted
     * @param Pair       $pair
     *
     * @return Pair
     */
    public static function withKnownTotal(?array $counted, array $pair): array
    {
        $gate = $pair[1]['gate'] ?? null;
        $read = $pair[1]['pages_read'] ?? null;
        if (null === $counted || !\is_array($gate) || null !== self::countOf($gate)) {
            return $pair;
        }
        if (!\is_int($read) || $read < 0 || $read > $counted['units']) {
            return $pair;
        }

        $pair[1]['gate'] = ['units' => $counted['units'], 'unread' => $counted['units'] - $read] + $gate;

        return $pair;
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
     * The pages or slides a gate verdict counted, when it counted any.
     *
     * @return Count|null
     */
    private static function countOf(mixed $gate): ?array
    {
        if (!\is_array($gate) || !\is_int($gate['units'] ?? null) || !\is_int($gate['unread'] ?? null)) {
            return null;
        }

        return [
            'units' => $gate['units'],
            'unread' => $gate['unread'],
            'substance' => \is_int($gate['substance'] ?? null) ? $gate['substance'] : 0,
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
