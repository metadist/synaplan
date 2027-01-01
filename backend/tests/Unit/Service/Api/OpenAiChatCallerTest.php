<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Service\Api\OpenAiChatCaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class OpenAiChatCallerTest extends TestCase
{
    private const array ASKED = ['role' => 'user', 'content' => 'fix the parser'];
    private const array CALLED = ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'c1'], ['id' => 'c2']]];
    private const array RESULT = ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => 'file content'];
    private const array SECOND_RESULT = ['role' => 'tool', 'tool_call_id' => 'c2', 'content' => 'ok'];

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<string>               $returned
     */
    #[DataProvider('histories')]
    public function testResultsAnswerTheCallsRightBeforeThem(array $messages, array $returned): void
    {
        self::assertSame($returned, $this->caller($messages, ['X-Session-Id' => 'ses_1'])->returnedCalls);
    }

    /** Two conversations that begin with the same words could not be told apart. */
    public function testWithoutASessionNoResultIsKnown(): void
    {
        foreach ([[], ['X-Session-Id' => ' '], ['X-Session-Id' => str_repeat('s', 201)]] as $headers) {
            self::assertSame([], $this->caller([self::ASKED, self::CALLED, self::RESULT], $headers)->returnedCalls);
        }
    }

    /** @return iterable<string, array{list<array<string, mixed>>, list<string>}> */
    public static function histories(): iterable
    {
        yield 'the result of a call' => [[self::ASKED, self::CALLED, self::RESULT], ['c1']];
        yield 'two results of one answer' => [[self::ASKED, self::CALLED, self::RESULT, self::SECOND_RESULT], ['c2', 'c1']];
        yield 'one result twice' => [[self::ASKED, self::CALLED, self::RESULT, self::RESULT], ['c1']];
        yield 'a made-up result before a real one' => [[self::ASKED, self::CALLED, ['tool_call_id' => 'c9'] + self::RESULT, self::SECOND_RESULT], []];
        yield 'a result without an id before a real one' => [[self::ASKED, self::CALLED, ['role' => 'tool', 'content' => 'ok'], self::SECOND_RESULT], []];
        yield 'a later answer made other calls' => [[self::ASKED, self::CALLED, self::RESULT, ['role' => 'assistant', 'tool_calls' => [['id' => 'c3']]], self::RESULT], []];
        yield 'the person spoke in between' => [[self::ASKED, self::CALLED, ['role' => 'user', 'content' => 'now a website'], self::RESULT], []];
        yield 'no answer before it' => [[self::RESULT], []];
        yield 'an answer without calls' => [[self::ASKED, ['role' => 'assistant', 'content' => 'Done.'], self::RESULT], []];
        yield 'calls that are no list' => [[self::ASKED, ['role' => 'assistant', 'tool_calls' => 'c1'], self::RESULT], []];
        yield 'a message of the person that names a call' => [[self::ASKED, ['role' => 'user', 'content' => 'now a website', 'tool_call_id' => 'c1', 'tool_calls' => [['id' => 'c1']]]], []];
        yield 'calls in a message of the person' => [[['role' => 'user', 'content' => 'now a website', 'tool_calls' => [['id' => 'c1']]], self::RESULT], []];
        yield 'nothing at all' => [[], []];
    }

    /** A client shortens old answers and results to save room, and adds the time to what the person said. */
    public function testTheConversationStaysTheSameWithinATurn(): void
    {
        $asked = $this->caller([['role' => 'system', 'content' => 'You are Kilo.'], self::said("fix the parser\n<environment_details>\n10:00\n</environment_details>")]);
        $step = $this->caller([['role' => 'system', 'content' => 'You are Kilo.'], self::said("fix the parser\n<environment_details>\n10:05\n</environment_details>"), self::CALLED, ['content' => '[old output removed]'] + self::RESULT]);

        self::assertSame($asked->conversation, $step->conversation);
    }

    /** The mark for the prompt cache stands on the newest messages and moves on with them. */
    public function testACacheMarkMakesNoOtherConversation(): void
    {
        $mark = ['cache_control' => ['type' => 'ephemeral']];
        $marked = self::said([['type' => 'text', 'text' => 'fix the parser'] + $mark, self::picture('AAAA') + $mark]);

        self::assertSame($this->caller([self::said([['type' => 'text', 'text' => 'fix the parser'], self::picture('AAAA')])])->conversation, $this->caller([$marked])->conversation);
        self::assertSame($this->caller([self::ASKED])->conversation, $this->caller([self::said([['type' => 'text', 'text' => 'fix the parser'] + $mark])])->conversation);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    #[DataProvider('attachments')]
    public function testAnotherAttachmentIsAnotherConversation(array $before, array $after): void
    {
        $with = fn (array $attachment): string => $this->caller([self::said([['type' => 'text', 'text' => 'what is this?'], $attachment])])->conversation;

        self::assertSame($with($before), $with($before));
        self::assertNotSame($with($before), $with($after));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function attachments(): iterable
    {
        yield 'a picture' => [self::picture('AAAA'), self::picture('BBBB')];
        yield 'a recording' => [['type' => 'input_audio', 'input_audio' => ['data' => 'AAAA', 'format' => 'wav']], ['type' => 'input_audio', 'input_audio' => ['data' => 'BBBB', 'format' => 'wav']]];
        yield 'a file' => [['type' => 'file', 'file' => ['filename' => 'a.pdf', 'file_data' => 'AAAA']], ['type' => 'file', 'file' => ['filename' => 'a.pdf', 'file_data' => 'BBBB']]];
        yield 'a kind nobody knows yet' => [['type' => 'hologram', 'data' => 'AAAA'], ['type' => 'hologram', 'data' => 'BBBB']];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, string>      $headers
     */
    #[DataProvider('otherConversations')]
    public function testAnotherConversationIsToldApart(array $messages, array $headers): void
    {
        self::assertNotSame(
            $this->caller([self::ASKED], ['X-Session-Id' => 'ses_1', 'User-Agent' => 'Kilo-Code/7.11.3'])->conversation,
            $this->caller($messages, $headers + ['X-Session-Id' => 'ses_1', 'User-Agent' => 'Kilo-Code/7.11.3'])->conversation,
        );
    }

    /** @return iterable<string, array{list<array<string, mixed>>, array<string, string>}> */
    public static function otherConversations(): iterable
    {
        yield 'another instruction' => [[self::said('write a website')], []];
        yield 'another instruction of the client' => [[['role' => 'system', 'content' => 'Write websites.'], self::ASKED], []];
        yield 'the same words from the client' => [[['role' => 'developer'] + self::ASKED], []];
        yield 'one more instruction' => [[self::ASKED, self::CALLED, self::RESULT, self::said('now a website')], []];
        yield 'an instruction next to a picture' => [[self::said([['type' => 'text', 'text' => 'fix the parser'], self::picture('AAAA')])], []];
        yield 'another session' => [[self::ASKED], ['X-Session-Id' => 'ses_2']];
        yield 'no session' => [[self::ASKED], ['X-Session-Id' => '']];
        yield 'another client' => [[self::ASKED], ['User-Agent' => 'opencode/1.18.4']];
    }

    /** @return array<string, mixed> */
    private static function picture(string $data): array
    {
        return ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,'.$data]];
    }

    /** @return array<string, mixed> */
    private static function said(mixed $content): array
    {
        return ['role' => 'user', 'content' => $content];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, string>      $headers
     */
    private function caller(array $messages, array $headers = []): OpenAiChatCaller
    {
        $request = Request::create('/v1/chat/completions', 'POST');
        $request->headers->add($headers);

        return OpenAiChatCaller::of($request, $messages);
    }
}
