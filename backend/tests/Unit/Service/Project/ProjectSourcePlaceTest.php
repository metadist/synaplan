<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\ProjectFile;
use App\Service\Project\ProjectSourcePlace;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProjectSourcePlaceTest extends TestCase
{
    /** An app from before `older` refuses the whole list over a value it does not know, so it stands beside the outcome. */
    #[TestWith([null, null, false])]
    #[TestWith([ProjectFile::CALENDAR_READ, 'read', false])]
    #[TestWith([ProjectFile::CALENDAR_NOTHING_NEW, 'nothing', false])]
    #[TestWith([ProjectFile::CALENDAR_OLDER, 'nothing', true])]
    #[TestWith([ProjectFile::CALENDAR_FULL, 'full', false])]
    public function testAnOlderFileIsNothingNewWithAWordBesideIt(?string $outcome, ?string $calendar, bool $older): void
    {
        $place = (new ProjectSourcePlace(calendar: $outcome))->toArray();

        self::assertSame([$calendar, $older], [$place['calendar'], $place['calendarOlder']]);
    }
}
