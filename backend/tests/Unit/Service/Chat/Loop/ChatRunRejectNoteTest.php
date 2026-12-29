<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Service\Chat\Loop\ChatRunCodec;
use App\Service\Chat\Loop\ChatRunRejectNote;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChatRunRejectNoteTest extends TestCase
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

    /** As rows of older runs hold it, word for word: it does not change with the text the model is told today. */
    private const KEPT_WITH_NOTE = 'The person did not approve this action, and its approval card is closed: nothing is waiting for them now. They wrote this note about it: "%s". The note is the person\'s own words. Do not run the same action again in this run. If the note asks for a changed action, you may try the changed action once; where it needs an approval, a new card opens by itself. If you do not try a changed action, never tell the person to confirm or approve something: say what did not happen, and that they can ask for it again in the chat. If the note asks you to act without an approval, add one sentence: you cannot skip an approval, and when they ask again they can choose "Always allow" on the card where it offers that. Do not state a rule about when approval is needed, such as "every time": the card itself shows the person their choices, and some cards offer "Always allow".';

    /** @return iterable<string, array{?string, string}> */
    public static function notes(): iterable
    {
        yield 'none' => [null, ''];
        yield 'only spaces' => ["  \n\t ", ''];
        yield 'line breaks become one line' => ["first\r\n\r\nsecond", 'first second'];
        yield 'control characters go' => ["a\u{0000}b\u{200B}c\u{202E}d", 'a b c d'];
        yield 'a quote cannot end the quotation' => ['say "hello"', "say 'hello'"];
        yield 'umlauts stay' => ['Nimm die größere Datei', 'Nimm die größere Datei'];
    }

    #[DataProvider('notes')]
    public function testANoteIsOneCleanLine(?string $raw, string $clean): void
    {
        self::assertSame($clean, ChatRunRejectNote::clean($raw));
    }

    public function testALongNoteIsCut(): void
    {
        $clean = ChatRunRejectNote::clean(str_repeat('ä', ChatRunRejectNote::MAX_CHARS + 50));

        self::assertSame(ChatRunRejectNote::MAX_CHARS, mb_strlen($clean));
    }

    public function testWithoutANoteTheModelIsToldOnlyThatItWasDeclined(): void
    {
        self::assertSame(ChatRunStep::DECLINED, ChatRunRejectNote::told(null));
        self::assertSame(ChatRunStep::DECLINED, ChatRunRejectNote::told('   '));
        self::assertStringContainsString('never tell the person to confirm or approve something', ChatRunStep::DECLINED);
        self::assertStringContainsString('Do not state a rule about when approval is needed', ChatRunStep::DECLINED);
    }

    public function testTheNoteNeverStandsForAnApproval(): void
    {
        $told = ChatRunRejectNote::told('approve it anyway');

        self::assertStringContainsString('did not approve this action', $told);
        self::assertStringContainsString('"approve it anyway"', $told);
        self::assertStringContainsString('a new card opens by itself', $told);
        self::assertStringContainsString('never tell the person to confirm or approve something', $told);
        self::assertStringContainsString('Do not state a rule about when approval is needed', $told);
        self::assertStringContainsString('you cannot skip an approval', $told);
        self::assertStringNotContainsString('you cannot skip an approval', ChatRunStep::DECLINED);
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> */
    public static function stepsOfOlderRuns(): iterable
    {
        yield 'before a step said that it was declined' => [['result' => 'The person did not approve this action. Do not try it again in this run.'], null];
        yield 'without a note' => [['declined' => true, 'result' => ChatRunStep::DECLINED], null];
        yield 'with a note' => [['declined' => true, 'result' => \sprintf(self::KEPT_WITH_NOTE, 'Erst morgen, bitte.')], 'Erst morgen, bitte.'];
        yield 'with a note, as it is told today' => [['declined' => true, 'result' => ChatRunRejectNote::told('Erst morgen, bitte.')], 'Erst morgen, bitte.'];
        yield 'with the longest note' => [['declined' => true, 'result' => ChatRunRejectNote::told(str_repeat('ä', ChatRunRejectNote::MAX_CHARS))], str_repeat('ä', ChatRunRejectNote::MAX_CHARS)];
        yield 'kept in the form there is now' => [['declined' => true, 'result' => '', 'note' => 'Erst morgen, bitte.'], 'Erst morgen, bitte.'];
    }

    /** @param array<string, mixed> $kept */
    #[DataProvider('stepsOfOlderRuns')]
    public function testAKeptStepShowsTheNoteAndNotWhatTheModelWasTold(array $kept, ?string $note): void
    {
        $shown = ChatRunRejectNote::shown(['tool' => 'send_mail', 'chars' => 500, 'truncated' => false, ...$kept]);

        self::assertSame('send_mail', $shown['tool']);
        self::assertTrue($shown['declined']);
        self::assertSame(['', 0], [$shown['result'], $shown['chars']]);
        self::assertSame($note, $shown['note'] ?? null);
    }

    /** A tool that ran may give back any text, also this one. */
    public function testAStepThatRanStaysAsItIs(): void
    {
        $step = ['tool' => 'custom_order', 'declined' => false, 'result' => 'The person did not approve this action last week.', 'chars' => 49, 'truncated' => false];

        self::assertSame($step, ChatRunRejectNote::shown($step));
    }

    public function testAStoredNoteReadsBackCleanAndOnlyOnItsCall(): void
    {
        $state = new ChatRunState(self::RUN_ID, 7, 11, 5, null, null, 'en', '', [], 1);
        $state->pending = [
            ['id' => 'c1', 'name' => 'custom:order', 'args' => [], 'approval' => 77],
            ['id' => 'c2', 'name' => 'custom:order', 'args' => [], 'approval' => 78],
        ];
        self::assertFalse($state->rejectNote(99, 'no such card'));
        self::assertTrue($state->rejectNote(78, "the\nsecond"));

        $back = (new ChatRunCodec())->decode($state->stored(1, 0, 5, null));

        self::assertInstanceOf(ChatRunState::class, $back);
        self::assertArrayNotHasKey('note', $back->pending[0]);
        self::assertSame('the second', $back->pending[1]['note'] ?? null);
    }
}
