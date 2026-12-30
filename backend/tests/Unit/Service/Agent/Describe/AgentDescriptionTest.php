<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent\Describe;

use App\Service\Agent\Describe\AgentDescription;
use App\Service\Agent\Describe\DescribedAgent;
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

        self::assertNull($read->unread);
        self::assertSame('Open-source news', $read->name);
        self::assertSame([['unit' => 'day', 'on' => '', 'at' => '07:00']], $read->start->schedules);
        self::assertTrue($read->start->exact);
        self::assertSame('email', $read->start->delivery);
        self::assertSame('Collect five items.', $read->start->task);
        self::assertSame(['What is new?', 'And yesterday?', 'Top story?'], $read->starters);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, bool}> */
    public static function times(): iterable
    {
        yield 'a weekday' => [['unit' => 'week', 'on' => 'Friday', 'at' => '16:30'], 'friday', '16:30', true];
        yield 'a weekday nobody knows' => [['unit' => 'week', 'on' => 'Freitag', 'at' => '16:30'], 'monday', '16:30', false];
        yield 'once a week, whenever' => [['unit' => 'week', 'on' => null, 'at' => null], 'monday', '08:00', true];
        yield 'a day of the month as a number' => [['unit' => 'month', 'on' => 15, 'at' => '09:00'], '15', '09:00', true];
        yield 'a day of the month in letters' => [['unit' => 'month', 'on' => '1st', 'at' => '09:00'], '1', '09:00', true];
        yield 'a day February does not have' => [['unit' => 'month', 'on' => '31', 'at' => '09:00'], '28', '09:00', false];
        yield 'the last day of the month' => [['unit' => 'month', 'on' => 'last', 'at' => '09:00'], '28', '09:00', false];
        yield 'a day nobody knows' => [['unit' => 'month', 'on' => 'full moon', 'at' => '09:00'], '1', '09:00', false];
        yield 'a time that does not exist' => [['unit' => 'day', 'on' => null, 'at' => '25:00'], '', '08:00', false];
        yield 'a time in words' => [['unit' => 'day', 'on' => null, 'at' => 'at dawn'], '', '08:00', false];
        yield 'no time at all' => [['unit' => 'day', 'on' => null, 'at' => null], '', '08:00', true];
        yield 'a time with a dot' => [['unit' => 'day', 'on' => null, 'at' => '16.30'], '', '16:30', true];
        yield 'a time with seconds' => [['unit' => 'day', 'on' => null, 'at' => '16:30:00'], '', '16:30', true];
        yield 'an evening on the short clock' => [['unit' => 'day', 'on' => null, 'at' => '7:00 PM'], '', '19:00', true];
        yield 'noon on the short clock' => [['unit' => 'day', 'on' => null, 'at' => '12 pm'], '', '12:00', true];
        yield 'midnight on the short clock' => [['unit' => 'day', 'on' => null, 'at' => '12:15am'], '', '00:15', true];
        yield 'no such time on the short clock' => [['unit' => 'day', 'on' => null, 'at' => '13 pm'], '', '08:00', false];
        yield 'a weekday on a daily run' => [['unit' => 'day', 'on' => 'friday', 'at' => '06:15'], '', '06:15', false];
        yield 'every hour' => [['unit' => 'hour', 'on' => null, 'at' => null], '', '00:00', true];
    }

    /** @param array<string, mixed> $said */
    #[DataProvider('times')]
    public function testATimeIsOneAScheduleCanHaveAndAReplacedOneIsNotExact(array $said, string $on, string $at, bool $exact): void
    {
        $start = $this->read(['when' => 'schedule', 'schedules' => [$said]])->start;

        self::assertSame([['unit' => $said['unit'], 'on' => $on, 'at' => $at]], $start->schedules);
        self::assertSame($exact, $start->exact);
    }

    public function testEveryDayButOneIsKeptAndWhatIsLeftOutIsSaid(): void
    {
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        $week = array_map(static fn (string $day): array => ['unit' => 'week', 'on' => $day, 'at' => '07:00'], $days);

        $start = $this->read(['when' => 'schedule', 'schedules' => $week])->start;
        self::assertSame($week, $start->schedules);
        self::assertTrue($start->exact);

        $twice = $this->read(['when' => 'schedule', 'schedules' => [...$week, ...array_map(static fn (array $run): array => ['at' => '19:00'] + $run, $week)]])->start;
        self::assertCount(7, $twice->schedules);
        self::assertFalse($twice->exact);

        $part = $this->read(['when' => 'schedule', 'schedules' => [$week[0], ['unit' => 'fortnight', 'on' => null, 'at' => null]]])->start;
        self::assertSame([$week[0]], $part->schedules);
        self::assertFalse($part->exact);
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
        yield 'an address behind its name' => [['Ada Lovelace <ada@example.org>'], [], ['ada@example.org'], [], true];
        yield 'a domain with a star' => [['*@example.org'], [], ['@example.org'], [], true];
        yield 'a name alone is looked for in the mail' => [['Ada'], [], [], ['Ada'], false];
        yield 'a name beside words leaves the words' => [['Ada'], ['invoice'], [], ['invoice'], false];
        yield 'a name beside an address' => [['Ada', 'ben@example.org'], [], ['ben@example.org'], [], false];
        yield 'an address made up for a person' => [['Ada <ada@ada-lovelace.example>'], [], [], ['Ada'], false];
        yield 'an address made up for a company' => [['billing@mail.telekom.example'], [], [], ['Telekom'], false];
        yield 'a domain made up for a company, beside words' => [['telekom.example'], ['invoice'], [], ['invoice'], false];
        yield 'an address nobody spoke of' => [['info@nobody.example'], [], [], [], false];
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
        $sentence = 'Name the amount when Ada, ada@example.org, ben@example.org, somebody at example.org or @example.com, or the Telekom sends a mail.';
        $start = $this->read(['when' => 'mail', 'mail_from' => $named, 'mail_contains' => $words], $sentence)->start;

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

        self::assertSame(DescribedAgent::AS_TYPED, $typed->unread);
        self::assertSame('Prüfe jeden Vertrag, den ich', $typed->name);
        self::assertSame("Prüfe jeden Vertrag, den ich dir schicke!\nNenne Fristen.", $typed->instructions);
        self::assertSame('Prüfe jeden Vertrag, den ich dir schicke! Nenne Fristen.', $typed->description);
        self::assertSame(60, mb_strlen(AgentDescription::asTyped(str_repeat('x', 200))->name));
    }

    /**
     * @param array<string, mixed> $said
     */
    private function read(array $said, string $sentence = self::SENTENCE): AgentDescription
    {
        $read = AgentDescription::fromReply(json_encode($said + [
            'name' => 'News',
            'description' => 'Collects news.',
            'instructions' => 'You collect news.',
            'greeting' => 'Hi.',
            'internet' => true,
            'exact' => true,
        ], JSON_THROW_ON_ERROR), $sentence);
        self::assertInstanceOf(AgentDescription::class, $read);

        return $read;
    }
}
