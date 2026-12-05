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
 * the most groups one project ends with.
 *
 * @phpstan-type CorpusFile array{id: string, name: string, kind: string, text: string, gold: string, accepted: list<string>}
 * @phpstan-type Corpus array{projects: list<array{id: string, name: string, language: string, files: list<CorpusFile>}>}
 * @phpstan-type SortCall callable(list<CorpusFile>, ProjectSortContext): list<ProjectSortReply>
 * @phpstan-type Score array{files: int, gold: float, pairs: float, join: float, lateJoin: float, maxGroups: int, noGroup: int, medianCost: float|null, projects: array<string, array{groups: list<string>, gold: int, files: int}>, answers: array<string, string|null>, misses: list<string>}
 */
final class ProjectFilesScore
{
    public const LATE_FILES = 3;

    /**
     * @param Corpus   $corpus
     * @param SortCall $sort   gets the files of one call: a drop, or one late file
     *
     * @return Score
     */
    public static function run(array $corpus, callable $sort): array
    {
        $labels = [];
        $lateJoins = 0;
        $lateChances = 0;
        $files = 0;
        $gold = 0;
        $joins = 0;
        $joinChances = 0;
        $noGroup = 0;
        $costs = [];
        $projects = [];
        $answers = [];
        $misses = [];

        foreach ($corpus['projects'] as $project) {
            /** @var array<string, int> $counts group => files */
            $counts = [];
            /** @var array<string, string> $byGold gold group => group the first such file got */
            $byGold = [];
            $hits = 0;
            /** @var array<string, ?string> $placed file id => its group */
            $placed = [];
            $queue = $project['files'];
            $step = 0;
            while ([] !== $queue) {
                $size = 0 === $step++ ? max(1, \count($project['files']) - self::LATE_FILES) : 1;
                $drop = array_splice($queue, 0, $size);
                $inDrop = array_column($drop, 'id');
                $others = [];
                foreach ($project['files'] as $other) {
                    if (!\in_array($other['id'], $inDrop, true)) {
                        $others[] = ['name' => $other['name'], 'group' => $placed[$other['id']] ?? null];
                    }
                }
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
            $gold += $hits;
            $projects[$project['id']] = ['groups' => array_keys($counts), 'gold' => $hits, 'files' => \count($project['files'])];
        }
        sort($costs);

        return [
            'files' => $files,
            'gold' => $files > 0 ? (float) ($gold / $files) : 0.0,
            'join' => $joinChances > 0 ? (float) ($joins / $joinChances) : 1.0,
            'lateJoin' => $lateChances > 0 ? (float) ($lateJoins / $lateChances) : 1.0,
            'maxGroups' => [] === $projects ? 0 : max(array_map(static fn (array $p): int => \count($p['groups']), $projects)),
            'noGroup' => $noGroup,
            'medianCost' => [] === $costs ? null : $costs[intdiv(\count($costs), 2)],
            'projects' => $projects,
            'answers' => $answers,
            'pairs' => self::pairs($labels),
            'misses' => $misses,
        ];
    }

    /**
     * The bar holds for the mean of several walks, not for the best one: the
     * sort model does not give the same answer twice.
     *
     * @param non-empty-list<Score> $scores
     *
     * @return array{gold: float, pairs: float, join: float, lateJoin: float, maxGroups: int, noGroup: int, medianCost: float|null}
     */
    public static function mean(array $scores): array
    {
        $n = \count($scores);
        $costs = array_values(array_filter(array_column($scores, 'medianCost'), static fn (?float $cost): bool => null !== $cost));

        return [
            'gold' => array_sum(array_column($scores, 'gold')) / $n,
            'pairs' => array_sum(array_column($scores, 'pairs')) / $n,
            'join' => array_sum(array_column($scores, 'join')) / $n,
            'lateJoin' => array_sum(array_column($scores, 'lateJoin')) / $n,
            'maxGroups' => max(array_column($scores, 'maxGroups')),
            'noGroup' => max(array_column($scores, 'noGroup')),
            'medianCost' => [] === $costs ? null : array_sum($costs) / \count($costs),
        ];
    }

    /**
     * How well the split into groups agrees with the gold split, whatever
     * the groups are called: of all pairs of files of one project, the share
     * the sorter keeps together or apart as the gold does.
     *
     * @param array<string, array<string, array{0: string, 1: string}>> $labels
     */
    private static function pairs(array $labels): float
    {
        $all = 0;
        $same = 0;
        foreach ($labels as $files) {
            $files = array_values($files);
            for ($i = 0, $n = \count($files); $i < $n; ++$i) {
                for ($j = $i + 1; $j < $n; ++$j) {
                    ++$all;
                    if (($files[$i][0] === $files[$j][0]) === ($files[$i][1] === $files[$j][1])) {
                        ++$same;
                    }
                }
            }
        }

        return $all > 0 ? (float) ($same / $all) : 1.0;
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
