<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Stream\StreamChunk;
use App\Service\Chat\Loop\ChatRunRejectNote;
use App\Service\Chat\Loop\ChatRunStepDetail;
use App\Service\Chat\Loop\ChatRunThinking;
use App\Service\Chat\Loop\ChatToolResult;
use PHPUnit\Framework\TestCase;

/**
 * What a kept step shows is cut to a fixed length and carries no credential.
 */
final class ChatRunStepDetailTest extends TestCase
{
    public function testAToolStepShowsItsArgumentsAndTheStartOfItsResult(): void
    {
        $call = ['id' => 'call_9', 'name' => 'web_search', 'args' => ['query' => 'release notes', 'limit' => 5]];

        $data = ChatRunStepDetail::tool($call, ChatToolResult::text('1. Release notes of May'), 840);

        self::assertSame('web_search', $data['tool']);
        self::assertSame('call_9', $data['id']);
        self::assertSame(840, $data['ms']);
        self::assertFalse($data['failed']);
        self::assertFalse($data['declined']);
        self::assertSame(23, $data['chars']);
        self::assertSame('1. Release notes of May', $data['result']);
        self::assertFalse($data['truncated']);
        self::assertSame(['query' => 'release notes', 'limit' => 5], json_decode($data['args'], true));
        self::assertArrayNotHasKey('title', $data);
    }

    /** What the model has to do next is not for the person. */
    public function testAResultWithWordsForThePersonShowsOnlyThose(): void
    {
        $call = ['id' => 'c', 'name' => 'share_link', 'args' => ['token' => 'abcdefgh12345678']];
        $result = ChatToolResult::text('Public link: https://a.example/f. Give the person this link exactly.')
            ->shownAs('https://a.example/f', '', 'abcdefgh12345678')
            ->within(20)->named('Public link', 'skill')->noting('Work on the copy.');

        $data = ChatRunStepDetail::tool($call, $result, 0);

        self::assertStringEndsWith('Work on the copy.', $result->text);
        self::assertStringStartsWith("https://a.example/f\n", $data['result']);
        self::assertStringNotContainsString('abcdefgh12345678', $data['result'], 'a secret of the call stays hidden here too');
        self::assertSame(mb_strlen("https://a.example/f\nabcdefgh12345678"), $data['chars']);
    }

    public function testANoteForTheModelIsNotShown(): void
    {
        $data = ChatRunStepDetail::tool(['id' => 'c', 'name' => 'export_pdf', 'args' => []], ChatToolResult::text('Made it.')->noting('Work on the copy.'), 0);

        self::assertSame('Made it.', $data['result']);
    }

    public function testADeclinedCallIsNeitherDoneNorFailed(): void
    {
        $call = ['id' => 'c', 'name' => 'send_mail', 'args' => ['subject' => 'Summary']];
        $declined = ChatToolResult::declined('The person did not approve this action.');

        $data = ChatRunStepDetail::tool($call, $declined, 0);

        self::assertTrue($data['declined']);
        self::assertFalse($data['failed']);
        self::assertSame('', $data['result'], 'what the model is told is no result for the person');
        self::assertSame(0, $data['chars']);
        self::assertArrayNotHasKey('note', $data);
        self::assertTrue($declined->within(20)->named('Send mail', 'builtin')->noting('More.')->declined, 'the state stays with the result');
    }

    public function testACallThatBrokeOffIsKeptAsUnknown(): void
    {
        $call = ['id' => 'c', 'name' => 'send_mail', 'args' => ['subject' => 'Summary']];
        $unknown = ChatToolResult::unknown('en')->within(20)->named('Send mail', 'builtin')->noting('More.');

        self::assertTrue(ChatRunStepDetail::tool($call, $unknown, 0)['unknown'] ?? null);
        self::assertArrayNotHasKey('unknown', ChatRunStepDetail::tool($call, ChatToolResult::failed('No.'), 0));
    }

    public function testADeclinedCallKeepsWhatItsPersonWrote(): void
    {
        $call = ['id' => 'c', 'name' => 'send_mail', 'args' => ['subject' => 'Summary']];

        $data = ChatRunStepDetail::tool($call, ChatToolResult::declined(ChatRunRejectNote::told('Nimm bitte "Bericht" als Betreff.')), 0);

        self::assertSame("Nimm bitte 'Bericht' als Betreff.", $data['note'] ?? null);
        self::assertSame('', $data['result']);
        self::assertStringNotContainsString('did not approve', (string) json_encode($data));
    }

    public function testCredentialsNeverReachAKeptStep(): void
    {
        $call = ['id' => 'c', 'name' => 'custom_order', 'args' => [
            'api_key' => 'fake-key-for-the-test',
            'headers' => ['Authorization' => 'Bearer fake-token-0123456789abcdef', 'Accept' => 'application/json'],
            'note' => 'Bearer fake-token-0123456789abcdef',
            'city' => 'Bonn',
        ]];
        $result = ChatToolResult::failed('Sent with Authorization: Bearer fake-token-0123456789abcdef and failed.');

        $data = ChatRunStepDetail::tool($call, $result, 3);

        self::assertStringNotContainsString('fake-key-for-the-test', $data['args']);
        self::assertStringNotContainsString('fake-token-0123456789abcdef', $data['args']);
        self::assertStringContainsString('Bonn', $data['args']);
        self::assertStringContainsString('application/json', $data['args']);
        self::assertStringNotContainsString('fake-token-0123456789abcdef', $data['result']);
        self::assertStringContainsString('[redacted]', $data['result']);
        self::assertTrue($data['failed']);
    }

    /** "Sent the mail …" repeats what the arguments right above it hide. */
    public function testAResultDoesNotRepeatWhatTheArgumentsHide(): void
    {
        $opaque = str_repeat('a1B2', 10);
        $call = ['id' => 'c', 'name' => 'send_mail', 'args' => [
            'subject' => $opaque,
            'to' => ['ada@example.org'],
            'secrets' => ['door' => 'not-a-real-secret', 'pin' => 'an'],
        ]];

        $data = ChatRunStepDetail::tool($call, ChatToolResult::text('Sent the mail "'.$opaque.'" to ada@example.org and an attachment for not-a-real-secret.'), 3);

        self::assertSame('Sent the mail "[redacted]" to ada@example.org and an attachment for [redacted].', $data['result']);
    }

    public function testALongResultAndLongArgumentsAreCut(): void
    {
        $call = ['id' => 'c', 'name' => 'web_fetch', 'args' => ['text' => str_repeat('ä', 9000)]];

        $data = ChatRunStepDetail::tool($call, ChatToolResult::text(str_repeat('ö', 12000)), 1);

        self::assertSame(ChatRunStepDetail::RESULT_CHARS, mb_strlen($data['result']));
        self::assertTrue($data['truncated']);
        self::assertSame(12000, $data['chars']);
        self::assertSame(ChatRunStepDetail::ARGS_CHARS + 1, mb_strlen($data['args']));
        self::assertStringEndsWith('…', $data['args']);
    }

    public function testATitleAndASourceComeFromTheToolItself(): void
    {
        $result = ChatToolResult::text('ok')->named('  Fetch a page  ', 'mcp');

        $data = ChatRunStepDetail::tool(['id' => 'c', 'name' => 'notion_fetch', 'args' => []], $result, 1);

        self::assertSame('Fetch a page', $data['title']);
        self::assertSame('mcp', $data['source']);
        self::assertSame('{}', $data['args']);
    }

    public function testAThoughtAndASaidSentenceAreCutButNotChanged(): void
    {
        $thought = ChatRunStepDetail::thought(2, 4100, '  First the page, then each entry.  ');
        self::assertSame(['step' => 2, 'ms' => 4100, 'text' => 'First the page, then each entry.', 'truncated' => false], $thought);

        $said = ChatRunStepDetail::said(1, str_repeat('a', ChatRunStepDetail::SAID_CHARS + 5));
        self::assertSame(ChatRunStepDetail::SAID_CHARS, mb_strlen($said['text']));
        self::assertTrue($said['truncated']);
        self::assertSame(0, ChatRunStepDetail::thought(1, -1, '')['ms'], 'A duration is never negative.');
    }

    public function testThinkingGathersReasoningAndEndsWithTheFirstWordOrCall(): void
    {
        $thinking = new ChatRunThinking();
        $thinking->saw(StreamChunk::fromProviderChunk(['type' => 'reasoning', 'content' => 'The person wants ']));
        $thinking->saw(StreamChunk::fromProviderChunk(['type' => 'reasoning', 'content' => 'a list.']));
        $thinking->saw(StreamChunk::fromProviderChunk(['type' => 'content', 'content' => ' ']));
        $thinking->saw(StreamChunk::fromProviderChunk('Here it is.'));
        $ended = $thinking->ms();
        usleep(3000);

        self::assertSame('The person wants a list.', $thinking->text());
        self::assertSame($ended, $thinking->ms(), 'The clock stopped with the first word.');
        self::assertGreaterThanOrEqual(0, $ended);

        $silent = new ChatRunThinking();
        usleep(2000);
        self::assertGreaterThanOrEqual(1, $silent->ms(), 'A call that does not stream thinks until it returns.');
        self::assertSame('', $silent->text());
    }
}
