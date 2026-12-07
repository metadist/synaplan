<?php

declare(strict_types=1);

namespace App\Command\Eval;

use App\Service\Project\File\ProjectSortContext;
use App\Service\Project\File\ProjectSortReply;

/**
 * Scores the project sorters against the G27 corpus (`PJ50b`). Each project
 * is walked the way a person fills it: most files arrive as one drop and are
 * placed in one call, the last {@see LATE_FILES} arrive later one by one and
 * see the groups that exist by then. The same scoring runs live
 * ({@see \App\Command\ProjectFilesEvalCommand}) and in CI on recorded
 * answers.
 *
 * The numbers: `gold` is the share of files whose group carries the gold
 * name or one a reader would accept; `pairs` is the share of pairs of files
 * of one project that lie together or apart as the gold says, whatever the
 * groups are called; `lateJoin` is the share of files added after the drop
 * that land in the group their kind already has (the bar of G27: a group
 * exists only for those; inside one drop `pairs` is the measure); `join` is
 * the same share over every file and is reported, not a bar; `maxGroups` is
 * the most groups one project ends with; `together` is the share of the
 * pairs the gold keeps together that the sorter keeps together (see
 * {@see split()} for why this and not `pairs` is measured); `named` is the share of
 * files that sit in a group whose name the second reader
 * ({@see ProjectFilesJudge}) accepts on all three questions. `gold`, the
 * share of files whose group carries the gold word or a listed one, is
 * reported only: the sorter is free in its words.
 *
 * The bars are measured on the projects marked `held` ({@see part()}):
 * they were written after the sorter's instruction and never shaped it.
 *
 * @phpstan-type CorpusFile array{id: string, name: string, kind: string, text: string, gold: string, accepted: list<string>}
 * @phpstan-type CorpusProject array{id: string, name: string, language: string, held?: bool, files: list<CorpusFile>}
 * @phpstan-type Corpus array{projects: list<CorpusProject>}
 * @phpstan-type Verdict array{fits: bool, plain: bool, language: bool, why: string}
 * @phpstan-type JudgeCall callable(CorpusProject, array<string, list<CorpusFile>>): array<string, Verdict>
 * @phpstan-type SortCall callable(list<CorpusFile>, ProjectSortContext): list<ProjectSortReply>
 * @phpstan-type Score array{files: int, gold: float, pairs: float, exact: float, together: float, named: float|null, join: float, lateJoin: float, maxGroups: int, noGroup: int, medianCost: float|null, projects: array<string, array{groups: list<string>, gold: int, files: int}>, answers: array<string, string|null>, verdicts: array<string, array<string, Verdict>>, labels: array<string, array<string, array{0: string, 1: string}>>, misses: list<string>}
 */
final class ProjectFilesScore
{
    public const LATE_FILES = 3;

    /** The bar of G27: the share of files under a name the second reader accepts. */
    public const NAMED_BAR = 0.85;
    public const NAMED_BAR_LOCAL = 0.75;

    /**
     * Floors, not goals: how finely a project is split is a matter of
     * taste, so the gold split is one good answer among several. A value
     * under the floor says the sorter got worse, not that it is good above.
     */
    public const TOGETHER_FLOOR = 0.70;
    public const LATE_JOIN_FLOOR = 0.85;

    /**
     * @param Corpus         $corpus
     * @param SortCall       $sort   gets the files of one call: a drop, or one late file
     * @param JudgeCall|null $judge  reads the groups a project ended with; without it `named` is null
     *
     * @return Score
     */
    public static function run(array $corpus, callable $sort, ?callable $judge = null): array
    {
        $labels = [];
        $lateJoins = 0;
        $lateChances = 0;
        $files = 0;
        $joins = 0;
        $joinChances = 0;
        $noGroup = 0;
        $costs = [];
        $projects = [];
        $answers = [];
        $misses = [];
        $verdicts = [];
        $named = 0;

        foreach ($corpus['projects'] as $project) {
            /** @var array<string, int> $counts group => files */
            $counts = [];
            /** @var array<string, string> $byGold gold group => group the first such file got */
            $byGold = [];
            /** @var array<string, list<CorpusFile>> $members group => its files */
            $members = [];
            $hits = 0;
            /** @var array<string, ?string> $placed file id => its group */
            $placed = [];
            $queue = $project['files'];
            $step = 0;
            while ([] !== $queue) {
                $size = 0 === $step++ ? max(1, \count($project['files']) - self::LATE_FILES) : 1;
                $drop = array_splice($queue, 0, $size);
                $inDrop = array_column($drop, 'id');
                $others = array_values(array_map(
                    static fn (array $other): array => ['name' => $other['name'], 'group' => $placed[$other['id']] ?? null],
                    array_filter($project['files'], static fn (array $other): bool => !\in_array($other['id'], $inDrop, true)),
                ));
                $replies = $sort($drop, new ProjectSortContext($project['name'], $project['language'], self::listed($counts), $others));
                foreach ($drop as $i => $file) {
                    $reply = $replies[$i] ?? ProjectSortReply::none();
                    $placed[$file['id']] = $reply->group;
                    ++$files;
                    $answers[$file['id']] = $reply->raw;
                    if (null !== $reply->cost) {
                        $costs[] = $reply->cost;
                    }
                    $group = $reply->group;
                    if (null === $group) {
                        ++$noGroup;
                        $misses[] = $file['id'].': no group';
                        continue;
                    }
                    $counts[$group] = ($counts[$group] ?? 0) + 1;
                    $members[$group][] = $file;
                    if (self::matches($group, $file['gold'], $file['accepted'])) {
                        ++$hits;
                    } else {
                        $misses[] = $file['id'].': "'.$group.'" (gold "'.$file['gold'].'")';
                    }
                    if (isset($byGold[$file['gold']])) {
                        ++$joinChances;
                        $joins += $byGold[$file['gold']] === $group ? 1 : 0;
                        if (1 === \count($drop)) {
                            ++$lateChances;
                            $lateJoins += $byGold[$file['gold']] === $group ? 1 : 0;
                        }
                    } else {
                        $byGold[$file['gold']] = $group;
                    }
                    $labels[$project['id']][$file['id']] = [$file['gold'], $group];
                }
            }
            $verdicts[$project['id']] = null === $judge ? [] : $judge($project, $members);
            [$good, $nameMisses] = self::names($project['id'], $verdicts[$project['id']], $members);
            $named += $good;
            $misses = [...$misses, ...$nameMisses];
            $projects[$project['id']] = ['groups' => array_keys($counts), 'gold' => $hits, 'files' => \count($project['files'])];
        }
        sort($costs);
        [$pairs, $exact, $together] = self::split($labels);

        return [
            'files' => $files,
            'gold' => $files > 0 ? (float) (array_sum(array_column($projects, 'gold')) / $files) : 0.0,
            'join' => $joinChances > 0 ? (float) ($joins / $joinChances) : 1.0,
            'lateJoin' => $lateChances > 0 ? (float) ($lateJoins / $lateChances) : 1.0,
            'maxGroups' => [] === $projects ? 0 : max(array_map(static fn (array $p): int => \count($p['groups']), $projects)),
            'noGroup' => $noGroup,
            'medianCost' => [] === $costs ? null : $costs[intdiv(\count($costs), 2)],
            'projects' => $projects,
            'answers' => $answers,
            'verdicts' => $verdicts,
            'pairs' => $pairs,
            'exact' => $exact,
            'together' => $together,
            'labels' => $labels,
            'named' => null === $judge ? null : ($files > 0 ? (float) ($named / $files) : 0.0),
            'misses' => $misses,
        ];
    }

    /**
     * The score of one recorded walk: the answers and the verdicts of a
     * live run pass the same clean-up and the same counting again.
     *
     * @param Corpus                                                                                       $corpus
     * @param array{answers: array<string, string|null>, verdicts?: array<string, array<string, Verdict>>} $recorded
     *
     * @return Score
     */
    public static function replay(array $corpus, array $recorded): array
    {
        return self::run(
            $corpus,
            static function (array $files, ProjectSortContext $context) use ($recorded): array {
                $raw = (string) ($recorded['answers'][$files[0]['id']] ?? '');

                return 1 === \count($files)
                    ? [ProjectSortReply::parse($raw, $context->groups)]
                    : ProjectSortReply::parseMany($raw, \count($files), $context->groups);
            },
            static fn (array $project): array => $recorded['verdicts'][$project['id']] ?? [],
        );
    }

    /**
     * The bar holds for the mean of several walks, not for the best one: the
     * sort model does not give the same answer twice.
     *
     * @param non-empty-list<Score> $scores
     *
     * @return array{gold: float, pairs: float, exact: float, together: float, named: float|null, join: float, lateJoin: float, maxGroups: int, noGroup: int, medianCost: float|null}
     */
    public static function mean(array $scores): array
    {
        $n = \count($scores);
        $costs = array_values(array_filter(array_column($scores, 'medianCost'), static fn (?float $cost): bool => null !== $cost));

        return [
            'gold' => array_sum(array_column($scores, 'gold')) / $n,
            'pairs' => array_sum(array_column($scores, 'pairs')) / $n,
            'exact' => array_sum(array_column($scores, 'exact')) / $n,
            'together' => array_sum(array_column($scores, 'together')) / $n,
            'named' => \in_array(null, array_column($scores, 'named'), true) ? null : array_sum(array_column($scores, 'named')) / $n,
            'join' => array_sum(array_column($scores, 'join')) / $n,
            'lateJoin' => array_sum(array_column($scores, 'lateJoin')) / $n,
            'maxGroups' => max(array_column($scores, 'maxGroups')),
            'noGroup' => max(array_column($scores, 'noGroup')),
            'medianCost' => [] === $costs ? null : array_sum($costs) / \count($costs),
        ];
    }

    /**
     * How alike two walks of the same files are, whatever the gold says: of
     * all pairs of files of one project, the share that two walks both keep
     * together or both keep apart, over every pair of walks. A person who
     * drops the same files twice expects the same folder.
     *
     * @param list<Score> $scores
     */
    public static function stability(array $scores): ?float
    {
        $all = 0;
        $same = 0;
        for ($a = 0, $n = \count($scores); $a < $n; ++$a) {
            for ($b = $a + 1; $b < $n; ++$b) {
                foreach ($scores[$a]['labels'] as $project => $files) {
                    $ids = array_keys($files);
                    $other = $scores[$b]['labels'][$project] ?? [];
                    for ($i = 0, $m = \count($ids); $i < $m; ++$i) {
                        for ($j = $i + 1; $j < $m; ++$j) {
                            $first = $files[$ids[$i]][1] === $files[$ids[$j]][1];
                            $second = isset($other[$ids[$i]], $other[$ids[$j]]) && $other[$ids[$i]][1] === $other[$ids[$j]][1];
                            ++$all;
                            $same += $first === $second ? 1 : 0;
                        }
                    }
                }
            }
        }

        return $all > 0 ? (float) ($same / $all) : null;
    }

    /**
     * The files that sit under a name the second reader accepts, and why it
     * does not accept the others.
     *
     * @param array<string, Verdict>          $verdicts
     * @param array<string, list<CorpusFile>> $members
     *
     * @return array{0: int, 1: list<string>}
     */
    private static function names(string $projectId, array $verdicts, array $members): array
    {
        $good = 0;
        $misses = [];
        foreach ($members as $group => $inGroup) {
            $verdict = $verdicts[$group] ?? null;
            if (null !== $verdict && $verdict['fits'] && $verdict['plain'] && $verdict['language']) {
                $good += \count($inGroup);
            } else {
                $misses[] = $projectId.': name "'.$group.'" '.(null === $verdict ? 'not judged' : ('' !== $verdict['why'] ? $verdict['why'] : 'not accepted'));
            }
        }

        return [$good, $misses];
    }

    /**
     * The projects the bars are measured on (`held`), or the ones the
     * sorter's instruction was shaped on.
     *
     * @param Corpus $corpus
     *
     * @return Corpus
     */
    public static function part(array $corpus, bool $held): array
    {
        return ['projects' => array_values(array_filter(
            $corpus['projects'],
            static fn (array $project): bool => ($project['held'] ?? false) === $held,
        ))];
    }

    /**
     * How the split into groups agrees with the gold split, whatever the
     * groups are called. `pairs`: of all pairs of files of one project, the
     * share the sorter keeps together or apart as the gold does. `exact`:
     * the share of projects where that holds for every pair. `together`:
     * of the pairs the gold keeps together, the share the sorter keeps
     * together too.
     *
     * Only `together` has a floor ({@see TOGETHER_FLOOR}). How finely a
     * project is split is a matter of taste, and a coarser split than the
     * gold is not wrong; tearing apart what belongs together is. The other
     * way round (a group that holds what does not belong together) is the
     * second reader's call.
     *
     * @param array<string, array<string, array{0: string, 1: string}>> $labels
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private static function split(array $labels): array
    {
        $all = 0;
        $same = 0;
        $exact = 0;
        $mates = 0;
        $kept = 0;
        foreach ($labels as $files) {
            $files = array_values($files);
            $wrong = 0;
            for ($i = 0, $n = \count($files); $i < $n; ++$i) {
                for ($j = $i + 1; $j < $n; ++$j) {
                    ++$all;
                    $goldSame = $files[$i][0] === $files[$j][0];
                    $gotSame = $files[$i][1] === $files[$j][1];
                    $mates += $goldSame ? 1 : 0;
                    $kept += $goldSame && $gotSame ? 1 : 0;
                    if ($goldSame === $gotSame) {
                        ++$same;
                    } else {
                        ++$wrong;
                    }
                }
            }
            $exact += 0 === $wrong ? 1 : 0;
        }

        return [
            $all > 0 ? (float) ($same / $all) : 1.0,
            [] === $labels ? 1.0 : (float) ($exact / \count($labels)),
            $mates > 0 ? (float) ($kept / $mates) : 1.0,
        ];
    }

    /**
     * @param list<string> $accepted
     */
    public static function matches(string $group, string $gold, array $accepted): bool
    {
        $name = mb_strtolower($group);
        foreach ([$gold, ...$accepted] as $ok) {
            if ($name === mb_strtolower($ok)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<string>
     */
    private static function listed(array $counts): array
    {
        uksort($counts, static fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_map(static fn (int|string $name): string => (string) $name, array_keys($counts));
    }
}
