<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Project\Board\ProjectBoardRepeat;
use App\Service\Project\Board\ProjectBoardReply;
use App\Service\Project\Item\ProjectItemInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectBoardRepeatTest extends TestCase
{
    /**
     * @param array<string, string> $given
     * @param array<string, string> $expected
     */
    #[DataProvider('dates')]
    public function testWhatWasMeantIsKept(array $given, array $expected): void
    {
        self::assertEquals($expected, ProjectBoardRepeat::settle($given));
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function dates(): iterable
    {
        $course = ['startAt' => '2026-12-29T19:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU;UNTIL=20270331'];
        yield 'a last day with a time and no zone' => [['startAt' => '2026-12-29T19:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU;UNTIL=20270331T235959'], $course];
        yield 'a last day with a time in UTC' => [['startAt' => '2026-12-29T19:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU;UNTIL=20270331T235959Z'], $course];
        yield 'a last day with dashes' => [['startAt' => '2026-12-29T19:00', 'rrule' => 'RRULE:FREQ=WEEKLY;BYDAY=TU;UNTIL=2027-03-31'], $course];
        yield 'the last day as the end, a day alone' => [['startAt' => '2026-12-29T19:00', 'endAt' => '2027-03-31', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU'], $course];
        yield 'the last day as the end, with a time' => [['startAt' => '2026-12-29T19:00', 'endAt' => '2027-03-31T19:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU'], $course];
        yield 'the last day said twice' => [['startAt' => '2026-12-29T19:00', 'endAt' => '2027-03-31', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU;UNTIL=20270331'], $course];
        yield 'a first day that is no Tuesday' => [['startAt' => '2026-12-27T19:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU;UNTIL=20270331'], $course];
        yield 'the end moves with the start' => [
            ['startAt' => '2026-12-28T19:00', 'endAt' => '2026-12-28T21:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU,TH'],
            ['startAt' => '2026-12-29T19:00', 'endAt' => '2026-12-29T21:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU,TH'],
        ];
        yield 'whole days' => [
            ['startAt' => '2026-12-25', 'endAt' => '2027-01-05', 'rrule' => 'FREQ=DAILY'],
            ['startAt' => '2026-12-25', 'rrule' => 'FREQ=DAILY;UNTIL=20270105'],
        ];

        foreach ([
            'an evening that ends at night' => ['startAt' => '2026-12-29T22:00', 'endAt' => '2026-12-30T02:00', 'rrule' => 'FREQ=DAILY'],
            'a weekend every week' => ['startAt' => '2027-01-01', 'endAt' => '2027-01-03', 'rrule' => 'FREQ=WEEKLY;BYDAY=FR'],
            'two weeks every month' => ['startAt' => '2027-01-01', 'endAt' => '2027-01-14', 'rrule' => 'FREQ=MONTHLY'],
            'the first Monday of a month' => ['startAt' => '2027-01-01T09:00', 'rrule' => 'FREQ=MONTHLY;BYDAY=1MO'],
            'no rule' => ['startAt' => '2027-01-01', 'endAt' => '2027-03-31'],
            'a rule nobody knows' => ['startAt' => '2027-01-01', 'rrule' => 'every Tuesday'],
            'a day that does not exist' => ['startAt' => '2027-02-31', 'rrule' => 'FREQ=WEEKLY;BYDAY=TU'],
            'a new rule for a date that stands' => ['rrule' => 'FREQ=WEEKLY;BYDAY=TU'],
        ] as $name => $fields) {
            yield $name.' stays' => [$fields, $fields];
        }
    }

    public function testATypedLineIsReadThatWay(): void
    {
        $answer = '{"items":[{"title":"German course","start":"2026-12-28T19:00","end":"2027-03-31","repeat":"FREQ=WEEKLY;BYDAY=TU","contact":null}]}';
        $read = ProjectBoardReply::typed($answer, ProjectItem::KIND_DATE);
        self::assertNotNull($read);

        $fields = (new ProjectItemInput())->read($read[0], ProjectItem::KIND_DATE, new \DateTimeZone('Europe/Berlin'), true);

        self::assertSame('2026-12-29T18:00', $fields['startAt']->format('Y-m-d\TH:i'));
        self::assertSame('FREQ=WEEKLY;BYDAY=TU;UNTIL=20270331', $fields['rrule']);
        self::assertArrayNotHasKey('endAt', $fields);
    }
}
