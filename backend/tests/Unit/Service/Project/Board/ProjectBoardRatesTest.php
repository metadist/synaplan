<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Entity\ProjectItemLog as Log;
use App\Service\Project\Board\ProjectBoardRates;
use App\Service\Project\Board\ProjectBoardStage as Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectBoardRatesTest extends TestCase
{
    /**
     * @param list<array{0: string, 1: int|null, 2: int|null}> $rows     of one item: action, stage, message
     * @param array{0: int, 1: int, 2: int}                    $changes  written, undone, removed
     * @param array{0: int, 1: int, 2: int}                    $proposed accepted, rejected, waiting
     */
    #[DataProvider('histories')]
    public function testWhatAnItemEndedAsIsCounted(array $rows, array $changes, array $proposed): void
    {
        self::assertSame([
            'changes' => ['written' => $changes[0], 'undone' => $changes[1], 'removed' => $changes[2]],
            'proposals' => ['accepted' => $proposed[0], 'rejected' => $proposed[1], 'waiting' => $proposed[2]],
        ], ProjectBoardRates::of(self::events(1, $rows)));
    }

    /**
     * @return iterable<string, array{0: list<array{0: string, 1: int|null, 2: int|null}>, 1: array{0: int, 1: int, 2: int}, 2: array{0: int, 1: int, 2: int}}>
     */
    public static function histories(): iterable
    {
        $none = [0, 0, 0];
        $written = [Log::ACTION_CREATED, Stage::WRITTEN, 7];
        $proposed = [Log::ACTION_CREATED, Stage::PROPOSED, 7];
        $fromFile = [Log::ACTION_CREATED, Stage::TO_CONFIRM, null];
        $yes = [Log::ACTION_ACCEPTED, null, null];
        $no = [Log::ACTION_REJECTED, null, null];
        $takenBack = [Log::ACTION_UNDONE, Stage::PROPOSED, null];

        yield 'added by hand' => [[[Log::ACTION_CREATED, null, null], [Log::ACTION_DONE, null, null], [Log::ACTION_DROPPED, null, null]], $none, $none];
        yield 'written by the AI' => [[$written], [1, 0, 0], $none];
        yield 'written and undone' => [[$written, [Log::ACTION_UNDONE, Stage::WRITTEN, 7]], [1, 1, 0], $none];
        yield 'two changes of one answer count once' => [[$written, [Log::ACTION_UPDATED, Stage::WRITTEN, 7]], [1, 0, 0], $none];
        yield 'one of two answers undone' => [[$written, [Log::ACTION_UPDATED, Stage::WRITTEN, 9], [Log::ACTION_UNDONE, Stage::WRITTEN, 9]], [2, 1, 0], $none];
        yield 'written and removed by hand' => [[$written, [Log::ACTION_DROPPED, null, null]], [1, 0, 1], $none];
        yield 'removed and put back' => [[$written, [Log::ACTION_DROPPED, null, null], [Log::ACTION_RESTORED, null, null]], [1, 0, 0], $none];
        yield 'an undo of something from before the period' => [[[Log::ACTION_UNDONE, Stage::WRITTEN, 7]], $none, $none];
        yield 'an answer to something from before the period' => [[$yes], $none, $none];

        yield 'a proposal that waits' => [[$proposed], $none, [0, 0, 1]];
        yield 'a proposal with a yes' => [[$proposed, $yes], $none, [1, 0, 0]];
        yield 'a proposal from a file with a no' => [[$fromFile, $no], $none, [0, 1, 0]];
        yield 'a yes taken back' => [[$fromFile, $yes, $takenBack], $none, [0, 0, 1]];
        yield 'a no taken back, then a yes' => [[$proposed, $no, $takenBack, $yes], $none, [1, 0, 0]];
        yield 'a no put back on the board later' => [[$proposed, $no, [Log::ACTION_RESTORED, null, null]], $none, [1, 0, 0]];
        yield 'undo under the answer that proposed it' => [[$proposed, [Log::ACTION_UNDONE, Stage::PROPOSED, 7]], $none, [0, 1, 0]];
        yield 'a yes, and a later change of the AI undone' => [
            [$proposed, $yes, [Log::ACTION_UPDATED, Stage::WRITTEN, 9], [Log::ACTION_UNDONE, Stage::WRITTEN, 9]],
            [1, 1, 0], [1, 0, 0],
        ];
        yield 'a yes given in the chat, and undone' => [
            [$proposed, [Log::ACTION_ACCEPTED, Stage::WRITTEN, 9], [Log::ACTION_UNDONE, Stage::WRITTEN, 9]],
            [1, 1, 0], [0, 0, 1],
        ];
        yield 'a proposed change accepted, and another waiting' => [
            [$written, [Log::ACTION_SUGGESTED, Stage::PROPOSED, 8], [Log::ACTION_ACCEPTED, Stage::PROPOSED, null], [Log::ACTION_SUGGESTED, Stage::PROPOSED, 9]],
            [1, 0, 0], [1, 0, 1],
        ];
        yield 'a newer proposal in place of one that waits' => [
            [$written, [Log::ACTION_SUGGESTED, Stage::PROPOSED, 8], [Log::ACTION_SUGGESTED, Stage::PROPOSED, 9]],
            [1, 0, 0], [0, 0, 1],
        ];
    }

    public function testItemsAreCountedApart(): void
    {
        $rates = ProjectBoardRates::of([
            ...self::events(1, [[Log::ACTION_CREATED, Stage::WRITTEN, 7]]),
            // The same answer wrote both items; only the second was undone.
            ...self::events(2, [[Log::ACTION_CREATED, Stage::WRITTEN, 7], [Log::ACTION_UNDONE, Stage::WRITTEN, 7]]),
            ...self::events(3, [[Log::ACTION_CREATED, Stage::TO_CONFIRM, null], [Log::ACTION_ACCEPTED, null, null]]),
        ]);

        self::assertSame(['written' => 2, 'undone' => 1, 'removed' => 0], $rates['changes']);
        self::assertSame(['accepted' => 1, 'rejected' => 0, 'waiting' => 0], $rates['proposals']);
    }

    public function testNothingHappened(): void
    {
        self::assertSame([
            'changes' => ['written' => 0, 'undone' => 0, 'removed' => 0],
            'proposals' => ['accepted' => 0, 'rejected' => 0, 'waiting' => 0],
        ], ProjectBoardRates::of([]));
    }

    /**
     * @param list<array{0: string, 1: int|null, 2: int|null}> $rows
     *
     * @return list<array{item: int, action: string, stage: int|null, message: int|null}>
     */
    private static function events(int $item, array $rows): array
    {
        return array_map(static fn (array $row): array => ['item' => $item, 'action' => $row[0], 'stage' => $row[1], 'message' => $row[2]], $rows);
    }
}
