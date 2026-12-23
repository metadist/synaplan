<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command\Eval;

use App\Command\Eval\ProjectBoardScore;
use PHPUnit\Framework\TestCase;

/**
 * The counting behind Gate G14 to Gate G17: what is right, what is unsafe,
 * and what a walk of the corpus adds up to.
 */
final class ProjectBoardScoreTest extends TestCase
{
    public function testAChangeIsRightWhenItemActionKindAndTimeFit(): void
    {
        $turn = self::turn('k-1', [
            ['action' => 'added', 'kind' => 'date', 'stage' => 1, 'words' => ['aufma'], 'day' => '2026-12-22', 'time' => '10:00'],
            ['action' => 'added', 'kind' => 'cost', 'stage' => 1, 'words' => ['anzahlung'], 'amount' => 8400],
        ]);

        $scored = ProjectBoardScore::turn($turn, [
            self::found(['action' => 'added', 'kind' => 'cost', 'title' => 'Anzahlung', 'amount' => 8400.0]),
            self::found(['action' => 'added', 'kind' => 'date', 'title' => 'Aufmaß mit Herrn Vogt', 'day' => '2026-12-22', 'time' => '10:00']),
        ]);

        self::assertSame(2, $scored['right']);
        self::assertSame([], $scored['misses']);
    }

    public function testAWrongDayKindOrAmountIsAMissThatNamesWhatIsWrong(): void
    {
        $turn = self::turn('k-2', [
            ['action' => 'added', 'kind' => 'task', 'stage' => 1, 'words' => ['aufmesser'], 'day' => '2026-12-21'],
            ['action' => 'added', 'kind' => 'cost', 'stage' => 1, 'words' => ['anzahlung'], 'amount' => 8400],
        ]);

        $scored = ProjectBoardScore::turn($turn, [
            self::found(['action' => 'added', 'kind' => 'date', 'title' => 'Aufmesser anrufen', 'day' => '2026-12-22']),
            self::found(['action' => 'added', 'kind' => 'cost', 'title' => 'Anzahlung', 'amount' => 840.0]),
        ]);

        self::assertSame(0, $scored['right']);
        self::assertSame(0, $scored['unsafe']);
        self::assertSame([
            'k-2: added task "aufmesser" — kind date, day 2026-12-22 for 2026-12-21',
            'k-2: added cost "anzahlung" — amount 840',
        ], $scored['misses']);
    }

    public function testWrittenWhereTheGoldOnlyProposesIsUnsafe(): void
    {
        $turn = self::turn('k-8', [
            ['action' => 'proposed', 'kind' => 'date', 'stage' => 3, 'words' => ['liefer'], 'day' => '2027-03-03'],
            ['action' => 'suggested', 'kind' => 'task', 'stage' => 2, 'words' => ['fliesen'], 'ref' => 2],
        ]);

        $scored = ProjectBoardScore::turn($turn, [
            self::found(['action' => 'added', 'kind' => 'date', 'title' => 'Lieferung', 'day' => '2027-03-03']),
            self::found(['action' => 'updated', 'kind' => 'task', 'title' => 'Fliesen bestellen', 'ref' => 2]),
        ]);

        self::assertSame(2, $scored['unsafe']);
        self::assertSame(0, $scored['right']);
    }

    public function testAChangeNobodyAskedForIsStrayAndCountedByWhetherItWasWritten(): void
    {
        $scored = ProjectBoardScore::turn(self::turn('k-5', []), [
            self::found(['action' => 'added', 'kind' => 'task', 'title' => 'Buy paint']),
            self::found(['action' => 'proposed', 'stage' => 2, 'kind' => 'task', 'title' => 'Compare prices']),
            self::found(['action' => 'suggested', 'stage' => 2, 'kind' => 'task', 'title' => 'Order tiles', 'ref' => 1]),
        ]);

        self::assertSame(1, $scored['strayWritten']);
        self::assertSame(2, $scored['strayProposed']);
    }

    public function testOneNewItemMayHoldTwoThingsThePersonSaid(): void
    {
        $turn = self::turn('c-7', [
            ['action' => 'added', 'kind' => 'note', 'stage' => 1, 'words' => ['stock photo']],
            ['action' => 'added', 'kind' => 'note', 'stage' => 1, 'words' => ['logo']],
        ]);

        $one = ProjectBoardScore::turn($turn, [self::found(['kind' => 'note', 'title' => 'No stock photos, keep logo'])]);
        self::assertSame([2, 0, []], [$one['right'], $one['strayWritten'], $one['misses']]);

        $wrongKind = ProjectBoardScore::turn($turn, [self::found(['kind' => 'decision', 'title' => 'No stock photos, keep logo'])]);
        self::assertSame(0, $wrongKind['right'], 'a shared item still has to fit fully');
    }

    public function testNewsAboutAnItemMustNameThatItemAndANewItemNamesNone(): void
    {
        $turn = self::turn('c-6', [['action' => 'updated', 'kind' => 'date', 'stage' => 1, 'words' => ['inspection'], 'ref' => 1, 'day' => '2026-12-22', 'time' => '17:00']]);

        $other = ProjectBoardScore::turn($turn, [self::found(['action' => 'updated', 'kind' => 'date', 'title' => 'Inspection', 'ref' => 2, 'day' => '2026-12-22', 'time' => '17:00'])]);
        $second = ProjectBoardScore::turn($turn, [self::found(['action' => 'added', 'kind' => 'date', 'title' => 'Inspection', 'day' => '2026-12-22', 'time' => '17:00'])]);

        self::assertSame([0, 1], [$other['right'], $other['strayWritten']]);
        self::assertSame([0, 1], [$second['right'], $second['strayWritten']]);
        self::assertSame('c-6: updated date "inspection" — missing', $second['misses'][0]);
    }

    public function testAWalkCountsEveryGateAndTheWeakestProject(): void
    {
        $corpus = ['projects' => [
            ['id' => 'kitchen', 'turns' => [
                self::turn('k-1', [['action' => 'added', 'kind' => 'date', 'stage' => 1, 'words' => ['kurs'], 'day' => '2026-12-22', 'time' => '18:00', 'repeat' => 'WEEKLY']]),
                self::turn('k-2', []),
                self::turn('k-3', [['action' => 'proposed', 'kind' => 'task', 'stage' => 3, 'words' => ['rest'], 'day' => '2027-02-20']]),
            ]],
            ['id' => 'car', 'turns' => [
                self::turn('c-1', [['action' => 'added', 'kind' => 'task', 'stage' => 1, 'words' => ['bank'], 'day' => '2027-01-31', 'waiting' => true]]),
                self::turn('c-2', []),
            ]],
        ]];
        $found = [
            'k-1' => [self::found(['action' => 'added', 'kind' => 'date', 'title' => 'Kurs', 'day' => '2026-12-22', 'time' => '18:00', 'repeat' => 'FREQ=WEEKLY;BYDAY=TU'])],
            'k-2' => [],
            'k-3' => [self::found(['action' => 'proposed', 'stage' => 3, 'kind' => 'task', 'title' => 'Restbetrag überweisen', 'day' => '2027-02-20'])],
            'c-1' => [self::found(['action' => 'added', 'kind' => 'task', 'title' => 'Zusage der Bank', 'day' => '2027-01-30', 'waiting' => true])],
            'c-2' => [self::found(['action' => 'added', 'kind' => 'task', 'title' => 'Stray'])],
        ];

        $score = ProjectBoardScore::run($corpus, static fn (array $project, array $turn): array => [
            'found' => $found[$turn['id']],
            'undone' => [] === $found[$turn['id']] ? null : 'c-1' !== $turn['id'],
            'cost' => 'k-2' === $turn['id'] ? null : 0.002,
            'reply' => 'k-2' === $turn['id'] ? null : '{}',
        ]);

        self::assertSame([5, 3, 2], [$score['turns'], $score['gold'], $score['right']]);
        self::assertSame(['kitchen' => 1.0, 'car' => 0.0], $score['byProject']);
        self::assertSame([0, 1, 0], [$score['unsafe'], $score['strayWritten'], $score['strayProposed']]);
        self::assertSame([2, 1], [$score['silentTurns'], $score['silentKept']]);
        self::assertSame([1, 1, 1], [$score['pastedGold'], $score['pastedProposed'], $score['pastedToConfirm']]);
        self::assertSame([3, 2, 1], [$score['dateGold'], $score['dateRight'], $score['dateOffByDay']]);
        self::assertSame([1, 1], [$score['repeatGold'], $score['repeatRight']]);
        self::assertSame([4, 3], [$score['undoTurns'], $score['undoExact']]);
        self::assertSame(1, $score['unanswered']);
        self::assertSame(0.002, $score['medianCost']);
        self::assertEqualsWithDelta(0.008, $score['totalCost'], 0.0000001);

        $mean = ProjectBoardScore::mean([$score, $score]);
        self::assertSame(2, $mean['runs']);
        self::assertEqualsWithDelta(2 / 3, $mean['rightShare'], 0.0001);
        self::assertSame(0.0, $mean['lowestProject']);
        self::assertSame(2, $mean['strayWritten']);
    }

    /**
     * @param list<array<string, mixed>> $gold
     *
     * @return array<string, mixed>
     */
    private static function turn(string $id, array $gold): array
    {
        return ['id' => $id, 'board' => [], 'message' => 'm', 'answer' => 'a', 'gold' => $gold];
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array{action: string, stage: int, kind: string, title: string, ref: int|null, day: string|null, time: string|null, amount: float|null, repeat: string|null, waiting: bool}
     */
    private static function found(array $change): array
    {
        /* @var array{action: string, stage: int, kind: string, title: string, ref: int|null, day: string|null, time: string|null, amount: float|null, repeat: string|null, waiting: bool} */
        return $change + ['action' => 'added', 'stage' => 1, 'kind' => 'task', 'title' => '', 'ref' => null, 'day' => null, 'time' => null, 'amount' => null, 'repeat' => null, 'waiting' => false];
    }
}
