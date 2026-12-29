<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Memory;

use App\Service\Memory\LoadedMemoriesNote;
use PHPUnit\Framework\TestCase;

/**
 * #3527: what a reply notes about the memories of its turn, and how that
 * note is read back.
 */
final class LoadedMemoriesNoteTest extends TestCase
{
    public function testEachMemoryIsNotedWithTheTimeOfItsLastChange(): void
    {
        $note = LoadedMemoriesNote::write([
            ['id' => 1796649562357527, 'updated' => 1_800_000_000],
            ['id' => '42', 'updated' => '1800000060'],
            ['id' => 7],
            ['id' => 8, 'updated' => 0],
            ['key' => 'no id'],
            ['id' => -3, 'updated' => 5],
            'not a memory',
        ]);

        self::assertSame('1796649562357527:1800000000,42:1800000060,7,8', $note);
        self::assertSame([1796649562357527 => 1_800_000_000, 42 => 1_800_000_060, 7 => null, 8 => null], LoadedMemoriesNote::read($note));
    }

    public function testNoMemoriesGiveNoNote(): void
    {
        self::assertSame('', LoadedMemoriesNote::write([]));
        self::assertSame('', LoadedMemoriesNote::write([['key' => 'no id']]));
        self::assertSame([], LoadedMemoriesNote::read(''));
    }

    /** A note is read from a stored value: whatever is not an id is passed over. */
    public function testWhatIsNoIdIsPassedOver(): void
    {
        self::assertSame([42 => null, 7 => 5], LoadedMemoriesNote::read('42:soon, 7:5 ,x:1,0,:9,-4'));
    }
}
