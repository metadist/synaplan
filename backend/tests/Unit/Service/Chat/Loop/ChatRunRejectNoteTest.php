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
