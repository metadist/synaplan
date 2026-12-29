<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Stream;

use App\AI\Stream\StreamTextCapture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class StreamTextCaptureTest extends TestCase
{
    public function testPlainTokensAreTheAnswer(): void
    {
        $capture = StreamTextCapture::wrap(static function (): void {});
        $capture('Hel');
        $capture("lo\nthere");

        $this->assertSame("Hello\nthere", $capture->text());
    }

    /**
     * An answer may show the lines of an event stream, a YAML key or a list.
     *
     * @param list<string> $tokens
     */
    #[TestWith([['data: 42 is the value.']], 'the whole answer')]
    #[TestWith([["Set the key:\n", "data: /srv/app\n", 'and restart.']], 'a line that comes in one piece')]
    #[TestWith([["Set the key:\nda", "ta: /srv/app\nand", ' restart.']], 'a line split over two pieces')]
    #[TestWith([["event: ping\n", "data: {\"n\":1}\n", "\n", 'That is one event.']], 'an event stream as an example')]
    #[TestWith([["One.\r\n", "\r\ndata: two\r\nthree"]], 'other line breaks')]
    public function testALineOfTheAnswerThatLooksLikeAnEventStays(array $tokens): void
    {
        $capture = StreamTextCapture::wrap(static function (): void {});
        array_map($capture, $tokens);

        $this->assertSame(implode('', $tokens), $capture->text());
    }

    public function testReasoningIsNotPartOfTheAnswer(): void
    {
        $capture = StreamTextCapture::wrap(static function (): void {});
        $capture(['type' => 'reasoning', 'content' => 'secret']);
        $capture(['type' => 'content', 'content' => 'Hi']);

        $this->assertSame('Hi', $capture->text());
    }

    public function testMessagesDeltasAndSplitSseLinesAreJoined(): void
    {
        $seen = 0;
        $capture = StreamTextCapture::wrapEvents(static function () use (&$seen): void {
            ++$seen;
        });
        $capture([
            'event' => 'content_block_delta',
            'data' => ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'Yo']],
        ]);
        $capture("event: content_block_delta\n");
        $capture('data: {"type":"content_block_delta","delta":{"type":"text_delta","text":"Hel');
        $capture("lo\"}}\n");
        $capture("\nevent: content_block_delta\r\nda");
        $capture('ta: {"type":"content_block_delta","delta":{"type":"text_delta","text":"\\ndata: 42"}}'."\r\n");

        $this->assertSame("YoHello\ndata: 42", $capture->text());
        $this->assertSame(6, $seen);

        $capture('data: {"type":"content_block_delta","delta":{"type":"text_delta","text":"!"}}');
        $this->assertSame("YoHello\ndata: 42!", $capture->text(), 'a last line without its line break counts too');
    }

    public function testRawBytesWithoutADeltaAreNoText(): void
    {
        $capture = StreamTextCapture::wrapEvents(static function (): void {});
        $capture("event: ping\ndata: {\"type\":\"ping\"}\n\ndata: [DONE]\n\n");
        $capture('{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}');

        $this->assertSame('', $capture->text());
    }

    public function testTheOutputHoldsWhatTheAnswerDoesNot(): void
    {
        $capture = StreamTextCapture::wrap(static function (): void {});
        $hears = $capture->hearing(static function (mixed $chunk) use ($capture): void {
            // Something on the way keeps the tool call to itself.
            if (!\is_array($chunk) || 'tool_call_delta' !== $chunk['type']) {
                $capture($chunk);
            }
        });

        $hears(['type' => 'reasoning', 'content' => 'Think. ']);
        $hears('Here it is. ');
        $hears(['type' => 'tool_call_delta', 'index' => 0, 'id' => 'c1', 'name' => 'create_document', 'arguments' => '{"content":']);
        $hears(['type' => 'tool_call_delta', 'index' => 0, 'id' => null, 'name' => null, 'arguments' => '"Text"}']);
        $hears(['type' => 'finish', 'finish_reason' => 'tool_calls']);

        self::assertSame('Here it is. ', $capture->text());
        self::assertSame('Think. Here it is. create_document{"content":"Text"}', $capture->output());
    }
}
