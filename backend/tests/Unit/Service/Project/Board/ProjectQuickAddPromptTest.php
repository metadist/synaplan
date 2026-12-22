<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Project\Board\ProjectBoardPrompt;
use App\Service\Project\Board\ProjectQuickAddPrompt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectQuickAddPromptTest extends TestCase
{
    public function testTheLineIsShownTheDaysBeforeTodayInTheProjectsOwnTime(): void
    {
        // 23:30 UTC on the 20th is already the 21st in Berlin.
        $prompt = ProjectQuickAddPrompt::build(new \DateTimeImmutable('2026-12-20 23:30', new \DateTimeZone('UTC')), new \DateTimeZone('Europe/Berlin'), 'Kaution zahlen gestern');

        self::assertStringContainsString("Today: Monday, 2026-12-21, 00:30 (Europe/Berlin)\n", $prompt);
        self::assertStringContainsString('The days after today: Tuesday 2026-12-22, Wednesday 2026-12-23, ', $prompt);
        self::assertStringContainsString(
            "\nThe days before today: Sunday 2026-12-20 (yesterday), Saturday 2026-12-19, Friday 2026-12-18, ",
            $prompt,
        );
        self::assertStringContainsString(", Monday 2026-12-07\n\nThe line:\n<line>\nKaution zahlen gestern\n</line>", $prompt, 'two weeks back, then the line');
        self::assertSame(1, substr_count($prompt, '(yesterday)'));
    }

    #[DataProvider('kinds')]
    public function testTheInstructionSaysThatADayBeforeTodayIsADay(string $kind): void
    {
        $instruction = ProjectQuickAddPrompt::instruction($kind);

        self::assertStringContainsString('A day before today is a day like any other', $instruction);
        self::assertStringContainsString('"yesterday", "gestern"', $instruction);
        self::assertStringContainsString('"The days before today"', $instruction);
        self::assertStringContainsString('Give it its date, never null.', $instruction);
        self::assertStringContainsString('Never invent a day or a time.', $instruction);
    }

    #[DataProvider('kinds')]
    public function testTheInstructionSaysThatNextTuesdayIsTheFirstTuesdayAhead(string $kind): void
    {
        $instruction = ProjectQuickAddPrompt::instruction($kind);

        self::assertStringContainsString('"next Tuesday",', $instruction);
        self::assertStringContainsString('Tuesday on the line, also when today is a Tuesday: never a week later.', $instruction);
        self::assertStringContainsString('"Tuesday in two weeks"', $instruction);
        self::assertStringContainsString('with no weekday is a day', $instruction);
        self::assertStringContainsString('too: seven days after today.', $instruction);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function kinds(): iterable
    {
        yield 'task' => [ProjectItem::KIND_TASK];
        yield 'date' => [ProjectItem::KIND_DATE];
    }

    public function testTheChatsExtractionIsNotShownTheDaysBeforeToday(): void
    {
        $prompt = ProjectBoardPrompt::build('Kitchen', new \DateTimeImmutable('2026-12-20'), new \DateTimeZone('Europe/Berlin'), [], 'Hello', 'Hi');

        self::assertStringNotContainsString('The days before today', $prompt);
    }
}
