<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent\Describe;

use App\Service\Agent\Describe\AgentDescription;
use App\Service\Agent\Describe\DescribedStart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgentDescriptionTest extends TestCase
{
    private const SENTENCE = 'Every morning at 7, mail me the open-source news.';

    public function testAMorningMailIsReadWithItsTimeAndDelivery(): void
    {
        $read = $this->read([
            'name' => ' "Open-source news." ',
            'schedules' => [['unit' => 'day', 'on' => null, 'at' => '7:00']],
            'when' => 'schedule',
            'delivery' => 'email',
            'task' => 'Collect five items.',
            'starters' => ['What is new?', ' What  is new? ', '', 7, 'And yesterday?', 'Top story?', 'One too many?'],
        ]);

        self::assertTrue($read->understood);
        self::assertSame('Open-source news', $read->name);
        self::assertSame([['unit' => 'day', 'on' => '', 'at' => '07:00']], $read->start->schedules);
        self::assertTrue($read->start->exact);
        self::assertSame('email', $read->start->delivery);
        self::assertSame('Collect five items.', $read->start->task);
        self::assertSame(['What is new?', 'And yesterday?', 'Top story?'], $read->starters);
    }

    /** @return iterable<string, array{array<string, mixed>, array{unit: string, on: string, at: string}}> */
    public static function times(): iterable
    {
        yield 'a weekday' => [['unit' => 'week', 'on' => 'Friday', 'at' => '16:30'], ['unit' => 'week', 'on' => 'friday', 'at' => '16:30']];
        yield 'a weekday nobody knows' => [['unit' => 'week', 'on' => 'Freitag', 'at' => '16:30'], ['unit' => 'week', 'on' => 'monday', 'at' => '16:30']];
        yield 'a day of the month as a number' => [['unit' => 'month', 'on' => 15, 'at' => '09:00'], ['unit' => 'month', 'on' => '15', 'at' => '09:00']];
        yield 'a day no month has' => [['unit' => 'month', 'on' => '45', 'at' => '09:00'], ['unit' => 'month', 'on' => '31', 'at' => '09:00']];
        yield 'a time that does not exist' => [['unit' => 'day', 'on' => null, 'at' => '25:00'], ['unit' => 'day', 'on' => '', 'at' => '08:00']];
        yield 'a weekday on a daily run' => [['unit' => 'day', 'on' => 'friday', 'at' => '06:15'], ['unit' => 'day', 'on' => '', 'at' => '06:15']];
        yield 'every hour' => [['unit' => 'hour', 'on' => null, 'at' => null], ['unit' => 'hour', 'on' => '', 'at' => '00:00']];
    }

    /**
     * @param array<string, mixed>                        $said
     * @param array{unit: string, on: string, at: string} $schedule
     */
    #[DataProvider('times')]
    public function testATimeIsOneAScheduleCanHave(array $said, array $schedule): void
    {
        self::assertSame([$schedule], $this->read(['when' => 'schedule', 'schedules' => [$said]])->start->schedules);
    }

    public function testAScheduleWithoutAUsableTimeSaysSo(): void
    {
        $start = $this->read(['when' => 'schedule', 'schedules' => [['unit' => 'fortnight']], 'exact' => true])->start;

        self::assertSame([['unit' => 'day', 'on' => '', 'at' => '08:00']], $start->schedules);
        self::assertFalse($start->exact);
    }

    public function testARunWithoutATaskOfItsOwnGetsTheSentence(): void
    {
        self::assertSame(self::SENTENCE, $this->read(['when' => 'schedule', 'schedules' => [], 'task' => null])->start->task);
    }

    /** @return iterable<string, array{list<string>, list<string>, list<string>, list<string>, bool}> */
    public static function senders(): iterable
    {
        yield 'an address' => [['ada@example.org'], [], ['ada@example.org'], [], true];
        yield 'a domain, with and without its sign' => [['example.org', '@example.com'], [], ['@example.org', '@example.com'], [], true];
        yield 'a name alone is looked for in the mail' => [['Ada'], [], [], ['Ada'], false];
        yield 'a name beside words leaves the words' => [['Ada'], ['invoice'], [], ['invoice'], false];
        yield 'a name beside an address' => [['Ada', 'ben@example.org'], [], ['ben@example.org'], [], false];
    }

    /**
     * @param list<string> $named
     * @param list<string> $words
     * @param list<string> $from
     * @param list<string> $contains
     */
    #[DataProvider('senders')]
    public function testAMailIsRecognizedByWhatTheFilterCanMatch(array $named, array $words, array $from, array $contains, bool $known): void
    {
        $start = $this->read(['when' => 'mail', 'mail_from' => $named, 'mail_contains' => $words])->start;

        self::assertSame(DescribedStart::MAIL, $start->kind);
        self::assertSame($from, $start->mailFrom);
        self::assertSame($contains, $start->mailContains);
        self::assertSame($known, $start->senderKnown);
    }

    /** @return iterable<string, array{string}> */
    public static function noAnswers(): iterable
    {
        yield 'prose' => ['I would be glad to help.'];
        yield 'cut off' => ['{"name": "News", "instructions": "You'];
        yield 'a list' => ['[1, 2]'];
        yield 'no name' => ['{"name": " ", "instructions": "You collect news."}'];
        yield 'no instructions' => ['{"name": "News", "instructions": null}'];
    }

    #[DataProvider('noAnswers')]
    public function testAnAnswerWithoutTheEssentialsIsNone(string $reply): void
    {
        self::assertNull(AgentDescription::fromReply($reply, self::SENTENCE));
    }

    public function testAnAnswerInACodeFenceIsRead(): void
    {
        $read = AgentDescription::fromReply("```json\n{\"name\": \"News\", \"instructions\": \"You collect news.\"}\n```", self::SENTENCE);

        self::assertSame('News', $read?->name);
        self::assertSame(DescribedStart::CHAT, $read->start->kind);
        self::assertTrue($read->internet);
    }

    public function testWhatWasTypedIsNeverLost(): void
    {
        $typed = AgentDescription::asTyped("  Prüfe jeden Vertrag, den ich dir schicke!\nNenne Fristen. ");

        self::assertFalse($typed->understood);
        self::assertSame('Prüfe jeden Vertrag, den ich', $typed->name);
        self::assertSame("Prüfe jeden Vertrag, den ich dir schicke!\nNenne Fristen.", $typed->instructions);
        self::assertSame('Prüfe jeden Vertrag, den ich dir schicke! Nenne Fristen.', $typed->description);
        self::assertSame(60, mb_strlen(AgentDescription::asTyped(str_repeat('x', 200))->name));
    }

    /**
     * @param array<string, mixed> $said
     */
    private function read(array $said): AgentDescription
    {
        $read = AgentDescription::fromReply(json_encode($said + [
            'name' => 'News',
            'description' => 'Collects news.',
            'instructions' => 'You collect news.',
            'greeting' => 'Hi.',
            'internet' => true,
            'exact' => true,
        ], JSON_THROW_ON_ERROR), self::SENTENCE);
        self::assertInstanceOf(AgentDescription::class, $read);

        return $read;
    }
}
