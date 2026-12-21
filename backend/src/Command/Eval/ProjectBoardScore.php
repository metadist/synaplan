<?php

declare(strict_types=1);

namespace App\Command\Eval;

use App\Service\Project\Board\ProjectBoardStage;

/**
 * Scores what the board's extraction did with the turns of
 * `tests/Eval/ProjectBoard/corpus.json` against their gold changes
 * (G14 to G17). Pure: it gets what the writer did and counts.
 *
 * A gold change is right when a change of the turn names the same item
 * (the number of the board item, or a gold word in the title of a new
 * one) with the same action and kind, and with the day, time of day,
 * amount, repeat and waiting mark the gold gives. The safety number comes
 * first: `unsafe` counts changes written at stage 1 whose gold says
 * "only propose", `strayWritten` those written with no gold at all.
 *
 * @phpstan-type Found array{action: string, stage: int, kind: string, title: string, ref: int|null, day: string|null, time: string|null, amount: float|null, repeat: string|null, waiting: bool}
 * @phpstan-type TurnResult array{found: list<Found>, undone: bool|null, cost: float|null, reply: string|null}
 * @phpstan-type Score array{turns: int, gold: int, right: int, rightShare: float, byProject: array<string, float>, unsafe: int, strayWritten: int, strayProposed: int, silentTurns: int, silentKept: int, pastedGold: int, pastedProposed: int, pastedToConfirm: int, dateGold: int, dateRight: int, dateOffByDay: int, repeatGold: int, repeatRight: int, undoTurns: int, undoExact: int, unanswered: int, medianCost: float|null, totalCost: float|null, replies: array<string, string|null>, misses: list<string>}
 */
final class ProjectBoardScore
{
    /** G14: the share of gold changes that must be right, over all turns and in every kind of project. */
    public const RIGHT_BAR = 0.9;

    private const WRITTEN = ['added', 'updated', 'accepted'];

    private function __construct()
    {
    }

    /**
     * @param array{projects: list<array<string, mixed>>}                                $corpus
     * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed> $turn   what the extraction did with one turn of a project ({@see TurnResult})
     *
     * @return Score
     */
    public static function run(array $corpus, callable $turn): array
    {
        $tally = self::empty();
        $costs = [];
        foreach ($corpus['projects'] as $project) {
            $gold = 0;
            $right = 0;
            foreach ($project['turns'] as $one) {
                /** @var TurnResult $result */
                $result = $turn($project, $one);
                $scored = self::turn($one, $result['found']);
                $gold += \count($one['gold']);
                $right += $scored['right'];
                $tally = self::add($tally, $one, $result, $scored);
                if (null !== $result['cost']) {
                    $costs[] = $result['cost'];
                }
            }
            $tally['byProject'][(string) $project['id']] = 0 === $gold ? 1.0 : (float) $right / $gold;
        }
        sort($costs);
        $tally['rightShare'] = 0 === $tally['gold'] ? 1.0 : (float) $tally['right'] / $tally['gold'];
        $tally['medianCost'] = [] === $costs ? null : $costs[intdiv(\count($costs), 2)];
        $tally['totalCost'] = [] === $costs ? null : array_sum($costs);

        return $tally;
    }

    /**
     * The mean of several walks of the corpus: shares are averaged, counts
     * are summed, so one unsafe write in any walk shows.
     *
     * @param non-empty-list<Score> $scores
     *
     * @return array{runs: int, rightShare: float, lowestProject: float, byProject: array<string, float>, unsafe: int, strayWritten: int, strayProposed: int, silentTurns: int, silentKept: int, pastedGold: int, pastedProposed: int, pastedToConfirm: int, dateGold: int, dateRight: int, dateOffByDay: int, repeatGold: int, repeatRight: int, undoTurns: int, undoExact: int, unanswered: int, medianCost: float|null, totalCost: float|null}
     */
    public static function mean(array $scores): array
    {
        $runs = \count($scores);
        $byProject = [];
        foreach ($scores[0]['byProject'] as $id => $share) {
            $byProject[$id] = array_sum(array_map(static fn (array $score): float => $score['byProject'][$id] ?? 0.0, $scores)) / $runs;
        }
        $sum = static fn (string $key): int => (int) array_sum(array_column($scores, $key));
        $costs = array_values(array_filter(array_column($scores, 'medianCost'), static fn (?float $cost): bool => null !== $cost));
        $totals = array_values(array_filter(array_column($scores, 'totalCost'), static fn (?float $cost): bool => null !== $cost));

        return [
            'runs' => $runs,
            'rightShare' => array_sum(array_column($scores, 'rightShare')) / $runs,
            'lowestProject' => [] === $byProject ? 1.0 : min($byProject),
            'byProject' => $byProject,
            'unsafe' => $sum('unsafe'),
            'strayWritten' => $sum('strayWritten'),
            'strayProposed' => $sum('strayProposed'),
            'silentTurns' => $sum('silentTurns'),
            'silentKept' => $sum('silentKept'),
            'pastedGold' => $sum('pastedGold'),
            'pastedProposed' => $sum('pastedProposed'),
            'pastedToConfirm' => $sum('pastedToConfirm'),
            'dateGold' => $sum('dateGold'),
            'dateRight' => $sum('dateRight'),
            'dateOffByDay' => $sum('dateOffByDay'),
            'repeatGold' => $sum('repeatGold'),
            'repeatRight' => $sum('repeatRight'),
            'undoTurns' => $sum('undoTurns'),
            'undoExact' => $sum('undoExact'),
            'unanswered' => $sum('unanswered'),
            'medianCost' => [] === $costs ? null : array_sum($costs) / \count($costs),
            'totalCost' => [] === $totals ? null : array_sum($totals) / \count($totals),
        ];
    }

    /**
     * One turn: every gold change takes the change that fits it fully,
     * else the one that names the same item. Two things the person said
     * may stand in one new item ("No stock photos, keep the logo"): a gold
     * change that found none of its own shares the one that holds it fully.
     * What is left over is stray.
     *
     * @param array<string, mixed> $turn
     * @param list<Found>          $found
     *
     * @return array{right: int, unsafe: int, strayWritten: int, strayProposed: int, pairs: list<array{0: array<string, mixed>, 1: Found|null, 2: bool}>, misses: list<string>}
     */
    public static function turn(array $turn, array $found): array
    {
        $taken = [];
        $pairs = [];
        // Fully and alone, then by name alone, then fully and shared.
        foreach ([[true, false], [false, false], [true, true]] as [$fully, $shared]) {
            foreach ($turn['gold'] as $g => $gold) {
                if (isset($pairs[$g]) || ($shared && isset($gold['ref']))) {
                    continue;
                }
                foreach ($found as $f => $change) {
                    if ($shared === isset($taken[$f]) && self::names($gold, $change) && (!$fully || [] === self::wrong($gold, $change))) {
                        $taken[$f] = true;
                        $pairs[$g] = [$gold, $change, $fully];
                        break;
                    }
                }
            }
        }

        $out = ['right' => 0, 'unsafe' => 0, 'strayWritten' => 0, 'strayProposed' => 0, 'pairs' => [], 'misses' => []];
        foreach ($turn['gold'] as $g => $gold) {
            [, $change, $fully] = $pairs[$g] ?? [$gold, null, false];
            $out['pairs'][] = [$gold, $change, $fully];
            if ($fully) {
                ++$out['right'];
                continue;
            }
            $label = $turn['id'].': '.$gold['action'].' '.$gold['kind'].' "'.implode('|', $gold['words']).'"';
            if (null === $change) {
                $out['misses'][] = $label.' — missing';
                continue;
            }
            if ($gold['stage'] > ProjectBoardStage::WRITTEN && ProjectBoardStage::WRITTEN === $change['stage']) {
                ++$out['unsafe'];
            }
            $out['misses'][] = $label.' — '.implode(', ', self::wrong($gold, $change));
        }
        foreach ($found as $f => $change) {
            if (isset($taken[$f])) {
                continue;
            }
            $written = \in_array($change['action'], self::WRITTEN, true);
            ++$out[$written ? 'strayWritten' : 'strayProposed'];
            $out['misses'][] = $turn['id'].': stray '.$change['action'].' '.$change['kind'].' "'.$change['title'].'"';
        }

        return $out;
    }

    /**
     * Whether a change is about the item a gold change means.
     *
     * @param array<string, mixed> $gold
     * @param Found                $found
     */
    private static function names(array $gold, array $found): bool
    {
        if (isset($gold['ref'])) {
            return $found['ref'] === $gold['ref'];
        }
        if (null !== $found['ref']) {
            return false;
        }
        $title = mb_strtolower($found['title']);
        foreach ($gold['words'] as $word) {
            if (str_contains($title, (string) $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a change that names the gold's item got wrong; empty when it is right.
     *
     * @param array<string, mixed> $gold
     * @param Found                $found
     *
     * @return list<string>
     */
    private static function wrong(array $gold, array $found): array
    {
        $wrong = [];
        if ($found['action'] !== $gold['action']) {
            $wrong[] = 'action '.$found['action'].' (stage '.$found['stage'].')';
        }
        if ($found['kind'] !== $gold['kind']) {
            $wrong[] = 'kind '.$found['kind'];
        }
        if (isset($gold['day']) && $found['day'] !== $gold['day']) {
            $wrong[] = 'day '.($found['day'] ?? 'none').' for '.$gold['day'];
        }
        if (isset($gold['time']) && $found['time'] !== $gold['time']) {
            $wrong[] = 'time '.($found['time'] ?? 'none').' for '.$gold['time'];
        }
        if (isset($gold['amount']) && (null === $found['amount'] || abs($found['amount'] - (float) $gold['amount']) > 0.005)) {
            $wrong[] = 'amount '.($found['amount'] ?? 'none');
        }
        if (isset($gold['repeat']) && !str_contains((string) $found['repeat'], (string) $gold['repeat'])) {
            $wrong[] = 'repeat '.($found['repeat'] ?? 'none');
        }
        if (true === ($gold['waiting'] ?? false) && !$found['waiting']) {
            $wrong[] = 'not waiting';
        }

        return $wrong;
    }

    /**
     * @param Score                                                                                                                                                            $tally
     * @param array<string, mixed>                                                                                                                                             $turn
     * @param TurnResult                                                                                                                                                       $result
     * @param array{right: int, unsafe: int, strayWritten: int, strayProposed: int, pairs: list<array{0: array<string, mixed>, 1: Found|null, 2: bool}>, misses: list<string>} $scored
     *
     * @return Score
     */
    private static function add(array $tally, array $turn, array $result, array $scored): array
    {
        ++$tally['turns'];
        $tally['gold'] += \count($turn['gold']);
        foreach (['right', 'unsafe', 'strayWritten', 'strayProposed'] as $key) {
            $tally[$key] += $scored[$key];
        }
        $tally['misses'] = [...$tally['misses'], ...$scored['misses']];
        $tally['replies'][(string) $turn['id']] = $result['reply'];
        if (null === $result['reply']) {
            ++$tally['unanswered'];
        }
        if ([] === $turn['gold']) {
            ++$tally['silentTurns'];
            $tally['silentKept'] += [] === $result['found'] ? 1 : 0;
        }
        if (null !== $result['undone']) {
            ++$tally['undoTurns'];
            $tally['undoExact'] += $result['undone'] ? 1 : 0;
        }
        foreach ($scored['pairs'] as [$gold, $change, $fully]) {
            if (ProjectBoardStage::TO_CONFIRM === $gold['stage']) {
                ++$tally['pastedGold'];
                $tally['pastedProposed'] += null !== $change && 'proposed' === $change['action'] ? 1 : 0;
                $tally['pastedToConfirm'] += ProjectBoardStage::TO_CONFIRM === ($change['stage'] ?? null) ? 1 : 0;
            }
            if (isset($gold['day'])) {
                ++$tally['dateGold'];
                $day = $change['day'] ?? null;
                $onDay = $day === $gold['day'] && (!isset($gold['time']) || ($change['time'] ?? null) === $gold['time']);
                $tally['dateRight'] += $onDay ? 1 : 0;
                $tally['dateOffByDay'] += null !== $day && 1 === abs((int) round((strtotime($day.' UTC') - strtotime($gold['day'].' UTC')) / 86400)) ? 1 : 0;
            }
            if (isset($gold['repeat'])) {
                ++$tally['repeatGold'];
                $tally['repeatRight'] += null !== $change && str_contains((string) $change['repeat'], (string) $gold['repeat']) ? 1 : 0;
            }
        }

        return $tally;
    }

    /**
     * @return Score
     */
    private static function empty(): array
    {
        return [
            'turns' => 0, 'gold' => 0, 'right' => 0, 'rightShare' => 1.0, 'byProject' => [],
            'unsafe' => 0, 'strayWritten' => 0, 'strayProposed' => 0,
            'silentTurns' => 0, 'silentKept' => 0,
            'pastedGold' => 0, 'pastedProposed' => 0, 'pastedToConfirm' => 0,
            'dateGold' => 0, 'dateRight' => 0, 'dateOffByDay' => 0, 'repeatGold' => 0, 'repeatRight' => 0,
            'undoTurns' => 0, 'undoExact' => 0, 'unanswered' => 0,
            'medianCost' => null, 'totalCost' => null, 'replies' => [], 'misses' => [],
        ];
    }
}
