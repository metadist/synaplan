<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Assistant;

use App\Service\Api\OpenAiChatCaller;
use App\Service\Api\OpenAiChatCompletionRequest;
use App\Service\Api\OpenAiImageGenerationRequest;
use App\Service\Office\Assistant\EditorInstruction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Requests Collabora 26.04.7.1 sent to the gateway while a person asked about
 * a document, in `tests/Fixtures/collabora/`. Only the long descriptions are
 * shortened. They hold the gateway to what the editor really does.
 */
final class EditorRequestsTest extends TestCase
{
    private const AGENT = 'COOLWSD HTTP Agent 26.04.7.1';

    /** One question takes a request for every tool the assistant uses. It is one message of the person. */
    public function testTheResultOfAToolContinuesTheQuestion(): void
    {
        $question = self::caller('writer-question.json');
        $result = self::caller('writer-tool-result.json');

        self::assertSame([false, []], [$question->continuesTurn, $question->returnedCalls]);
        self::assertSame([true, ['fc_0b82ef80-4f75-42c2-8b3d-dc7b90e8a1e6']], [$result->continuesTurn, $result->returnedCalls]);
        self::assertSame($question->conversation, $result->conversation, 'the editor names no session, and the calls are known without one');
    }

    public function testOnlyTheLastResultIsNewWhenTheAssistantUsesTwoTools(): void
    {
        self::assertSame(['fc_ad5c7f18-8096-4645-9e81-242d8bed361a'], self::caller('calc-second-tool-result.json')->returnedCalls);
    }

    #[DataProvider('chatRequests')]
    public function testTheGatewayTakesTheRequestAndKeepsNoChatOfIt(string $fixture): void
    {
        $parsed = OpenAiChatCompletionRequest::fromJson(self::body($fixture));

        self::assertTrue($parsed->requestsTools());
        self::assertFalse($parsed->stream);
        self::assertTrue(self::caller($fixture)->keepsNoChat());
        self::assertFalse(OpenAiChatCaller::of(Request::create('/v1/chat/completions', 'POST'), $parsed->messages)->keepsNoChat(), 'any other client');
    }

    /** @return iterable<string, array{string}> */
    public static function chatRequests(): iterable
    {
        yield 'a question' => ['writer-question.json'];
        yield 'the text of the document' => ['writer-tool-result.json'];
        yield 'a changed cell' => ['calc-second-tool-result.json'];
    }

    /** A small model answers a short question at times without having read the document. */
    public function testTheQuestionSaysThatTheDocumentIsNotReadYet(): void
    {
        $parsed = OpenAiChatCompletionRequest::fromJson(self::body('writer-question.json'));
        $caller = self::caller('writer-question.json');
        [$own, $question] = $parsed->messages;
        $messages = EditorInstruction::addTo($parsed->messages, $parsed->tools, $caller);

        self::assertCount(2, $messages);
        self::assertSame($own, $messages[0], 'a sentence behind the long text of the editor is passed over');
        self::assertStringContainsString('until you have read it with a tool', $messages[1]['content']);
        self::assertStringEndsWith("\n\n".$question['content'], $messages[1]['content']);

        $inParts = EditorInstruction::addTo([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'When?']]]], $parsed->tools, $caller);
        self::assertStringContainsString('until you have read it', $inParts[0]['content'][0]['text']);
        self::assertSame('When?', $inParts[0]['content'][1]['text']);

        // Who cannot read the document, and who is another client, gets what was sent.
        self::assertSame($parsed->messages, EditorInstruction::addTo($parsed->messages, [], $caller));
        $other = OpenAiChatCaller::of(Request::create('/v1/chat/completions', 'POST'), $parsed->messages);
        self::assertSame($parsed->messages, EditorInstruction::addTo($parsed->messages, $parsed->tools, $other));
    }

    public function testWhatAToolHasReadIsPassedOnAsItIs(): void
    {
        $parsed = OpenAiChatCompletionRequest::fromJson(self::body('writer-tool-result.json'));

        self::assertSame($parsed->messages, EditorInstruction::addTo($parsed->messages, $parsed->tools, self::caller('writer-tool-result.json')));
    }

    /** The editor shows a picture only when its bytes are in the answer, and does not ask for them. */
    public function testThePictureIsSentAsBytes(): void
    {
        $body = json_decode(self::body('image.json'), true);

        self::assertSame('b64_json', OpenAiImageGenerationRequest::fromBody($body, fromEditor: true)->responseFormat);
        self::assertSame('url', OpenAiImageGenerationRequest::fromBody($body)->responseFormat);
        self::assertSame('url', OpenAiImageGenerationRequest::fromBody($body + ['response_format' => 'url'], fromEditor: true)->responseFormat);
    }

    private static function caller(string $fixture): OpenAiChatCaller
    {
        $request = Request::create('/v1/chat/completions', 'POST', server: ['HTTP_USER_AGENT' => self::AGENT]);

        return OpenAiChatCaller::of($request, OpenAiChatCompletionRequest::fromJson(self::body($fixture))->messages);
    }

    private static function body(string $fixture): string
    {
        return (string) file_get_contents(dirname(__DIR__, 4).'/Fixtures/collabora/'.$fixture);
    }
}
