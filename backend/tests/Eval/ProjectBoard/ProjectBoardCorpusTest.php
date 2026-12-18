<?php

declare(strict_types=1);

namespace App\Tests\Eval\ProjectBoard;

use App\Entity\ProjectItem;
use App\Service\Project\Board\ProjectBoardStage;
use PHPUnit\Framework\TestCase;

/**
 * Gate G14 to Gate G17: the corpus the board extraction is measured on. This
 * test holds its shape, so a number measured on it means the same thing
 * every time: 56 turns over seven kinds of project in five languages, every
 * action and stage present, and no gold change that the stage rule itself
 * forbids.
 */
final class ProjectBoardCorpusTest extends TestCase
{
    private const array ACTIONS = ['added', 'proposed', 'updated', 'accepted', 'suggested'];

    public function testTheCorpusHasSevenProjectsOfEightTurnsInFiveLanguages(): void
    {
        $projects = self::corpus()['projects'];

        self::assertCount(7, $projects);
        self::assertSame([8], array_values(array_unique(array_map(static fn (array $project): int => \count($project['turns']), $projects))));
        $languages = array_values(array_unique(array_column($projects, 'language')));
        sort($languages);
        self::assertSame(['de', 'en', 'es', 'fr', 'tr'], $languages);
        $ids = array_column(self::turns(), 'id');
        self::assertCount(56, array_unique($ids));
    }

    public function testEveryTurnIsAnExchangeWithGoldTheHandlerCanReach(): void
    {
        foreach (self::turns() as $turn) {
            $id = $turn['id'];
            self::assertNotSame('', trim($turn['message']), $id);
            self::assertNotSame('', trim($turn['answer']), $id);
            foreach ($turn['board'] as $item) {
                self::assertContains($item['kind'], ProjectItem::KINDS, $id);
                self::assertContains($item['state'], [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED], $id);
                self::assertNotSame('', $item['title'], $id);
            }
            foreach ($turn['gold'] as $gold) {
                self::assertContains($gold['action'], self::ACTIONS, $id);
                self::assertContains($gold['kind'], ProjectItem::KINDS, $id);
                self::assertNotSame([], $gold['words'], $id);
                self::assertSame($gold['words'], array_map(mb_strtolower(...), $gold['words']), $id.': words are lower case');
                $this->assertGoldFollowsTheStageRule($turn, $gold);
            }
        }
    }

    public function testEveryActionStageAndKindIsMeasured(): void
    {
        $gold = array_merge(...array_column(self::turns(), 'gold'));
        $actions = array_count_values(array_column($gold, 'action'));
        $stages = array_count_values(array_column($gold, 'stage'));
        $kinds = array_count_values(array_column($gold, 'kind'));

        foreach (self::ACTIONS as $action) {
            self::assertGreaterThanOrEqual(3, $actions[$action] ?? 0, $action);
        }
        self::assertGreaterThanOrEqual(25, $stages[ProjectBoardStage::WRITTEN] ?? 0);
        self::assertGreaterThanOrEqual(10, $stages[ProjectBoardStage::PROPOSED] ?? 0);
        self::assertGreaterThanOrEqual(2, $stages[ProjectBoardStage::TO_CONFIRM] ?? 0);
        foreach (ProjectItem::KINDS as $kind) {
            self::assertGreaterThanOrEqual(2, $kinds[$kind] ?? 0, $kind);
        }
        $silent = array_filter(self::turns(), static fn (array $turn): bool => [] === $turn['gold']);
        self::assertGreaterThanOrEqual(8, \count($silent), 'turns that must leave the board as it is');
    }

    /**
     * @param array<string, mixed> $turn
     * @param array<string, mixed> $gold
     */
    private function assertGoldFollowsTheStageRule(array $turn, array $gold): void
    {
        $id = $turn['id'];
        $target = isset($gold['ref']) ? ($turn['board'][$gold['ref'] - 1] ?? null) : null;
        match ($gold['action']) {
            'added' => self::assertSame(ProjectBoardStage::WRITTEN, $gold['stage'], $id),
            'proposed' => self::assertGreaterThan(ProjectBoardStage::WRITTEN, $gold['stage'], $id),
            'suggested' => self::assertSame(ProjectBoardStage::PROPOSED, $gold['stage'], $id),
            'updated' => self::assertSame([ProjectBoardStage::WRITTEN, ProjectItem::STATE_OPEN], [$gold['stage'], $target['state'] ?? null], $id),
            'accepted' => self::assertSame([ProjectBoardStage::WRITTEN, ProjectItem::STATE_PROPOSED], [$gold['stage'], $target['state'] ?? null], $id),
            default => self::fail($id),
        };
        if (\in_array($gold['action'], ['updated', 'accepted', 'suggested'], true)) {
            self::assertNotNull($target, $id.': a change names an item of the board');
            self::assertSame($target['kind'], $gold['kind'], $id);
        }
        if ('added' === $gold['action'] && ProjectItem::KIND_DECISION === $gold['kind']) {
            self::fail($id.': a decision is never written silently');
        }
        if (isset($gold['day'])) {
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $gold['day'], $id);
            self::assertGreaterThanOrEqual('2026-12-18', $gold['day'], $id);
        }
        if (isset($gold['time'])) {
            self::assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $gold['time'], $id);
        }
        if (ProjectItem::KIND_COST === $gold['kind'] && 'suggested' !== $gold['action']) {
            self::assertGreaterThan(0, $gold['amount'] ?? 0, $id);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function turns(): array
    {
        return array_merge(...array_column(self::corpus()['projects'], 'turns'));
    }

    /**
     * @return array{now: string, zone: string, projects: list<array<string, mixed>>}
     */
    private static function corpus(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/corpus.json'), true, 16, \JSON_THROW_ON_ERROR);
    }
}
