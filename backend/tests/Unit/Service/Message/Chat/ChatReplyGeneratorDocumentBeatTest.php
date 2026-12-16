<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Chat;

use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\Schema\FileGenerationSchema;
use App\Entity\Message;
use App\Service\Chat\ProviderTranscriptCapture;
use App\Service\Document\ChatDocumentOutput;
use App\Service\Exception\StreamCancelledException;
use App\Service\Infrastructure\DatabaseConnectionRelease;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Message\Chat\ChatModelChoice;
use App\Service\Message\Chat\ChatReplyGenerator;
use App\Service\Message\Chat\ChatTurn;
use App\Tests\Support\StubConnectionRegistry;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A caller's heartbeat is its sign of life for the whole reply, and the
 * way it ends the reply when the person pressed Stop. The document tool
 * loop makes buffered model calls, so it gets the same beat as the stream.
 */
final class ChatReplyGeneratorDocumentBeatTest extends TestCase
{
    public function testTheHeartbeatIsHandedToTheDocumentToolLoop(): void
    {
        $beats = 0;
        $documents = $this->createStub(ChatDocumentOutput::class);
        $documents->method('tryToolsEdit')->willReturnCallback(
            static function (string $topic, ?int $modelId, array $messages, Message $message, array $aiOptions, ?callable $progress, bool $ephemeral, ?callable $beat = null): null {
                self::assertNotNull($beat, 'The tool loop must get the caller\'s heartbeat.');
                $beat();

                return null;
            },
        );
        $aiFacade = $this->createStub(AiFacade::class);
        $aiFacade->method('chatStream')->willReturn(['provider' => 'test', 'model' => 'test-model']);

        $this->generator($aiFacade, $documents)->complete($this->turn(), $this->model(), $this->messages(), [], [
            'heartbeat' => static function () use (&$beats): void {
                ++$beats;
            },
        ], null);

        self::assertSame(1, $beats);
    }

    public function testStopSeenInTheToolLoopEndsTheReplyWithoutAnotherModelCall(): void
    {
        $documents = $this->createStub(ChatDocumentOutput::class);
        $documents->method('tryToolsEdit')->willReturnCallback(
            static function (string $topic, ?int $modelId, array $messages, Message $message, array $aiOptions, ?callable $progress, bool $ephemeral, ?callable $beat = null): null {
                self::assertNotNull($beat);
                $beat();

                return null;
            },
        );
        $aiFacade = $this->createMock(AiFacade::class);
        $aiFacade->expects(self::never())->method('chatStream');
        $aiFacade->expects(self::never())->method('chat');

        $this->expectException(StreamCancelledException::class);

        $this->generator($aiFacade, $documents)->complete($this->turn(), $this->model(), $this->messages(), [], [
            'heartbeat' => static function (): void {
                throw new StreamCancelledException('Stream cancelled by user');
            },
        ], null);
    }

    public function testWithoutAHeartbeatTheToolLoopGetsNone(): void
    {
        $documents = $this->createMock(ChatDocumentOutput::class);
        $documents->expects(self::once())->method('tryToolsEdit')->willReturnCallback(
            static function (string $topic, ?int $modelId, array $messages, Message $message, array $aiOptions, ?callable $progress, bool $ephemeral, ?callable $beat = null): null {
                self::assertNull($beat);

                return null;
            },
        );
        $aiFacade = $this->createStub(AiFacade::class);
        $aiFacade->method('chat')->willReturn(['content' => 'Paris.', 'provider' => 'test', 'model' => 'test-model']);

        $reply = $this->generator($aiFacade, $documents)->complete($this->turn(), $this->model(), $this->messages(), [], [], null);

        self::assertSame('Paris.', $reply->content);
    }

    /**
     * Under a JSON schema some models write blank space after the answer until
     * the token limit. The answer is taken as it stands instead of waiting.
     */
    #[DataProvider('blankRuns')]
    public function testAnAnswerThatGoesOnAsBlankSpaceIsStopped(array $chunks, bool $schema, int $chunksRead, string $content, string $finish, string $provider = 'openrouter'): void
    {
        $read = 0;
        $aiFacade = $this->createStub(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(static function (array $messages, callable $callback) use ($chunks, &$read): array {
            foreach ($chunks as $chunk) {
                ++$read;
                $callback($chunk);
            }
            $callback(['type' => 'finish', 'finish_reason' => 'length']);

            return ['provider' => 'openrouter', 'model' => 'test-model'];
        });
        $aiOptions = $schema ? ['provider' => $provider, 'structured_output' => FileGenerationSchema::build()] : ['provider' => $provider];

        $reply = $this->generator($aiFacade, $this->createStub(ChatDocumentOutput::class))
            ->complete($this->turn(), $this->model(), $this->messages(), $aiOptions, ['heartbeat' => static function (): void {}], null);

        self::assertSame($chunksRead, $read);
        self::assertSame($content, rtrim((string) $reply->content));
        self::assertSame($finish, $reply->finishReason);
    }

    /** The web chat streams the answer to the person as it comes. */
    public function testTheStreamedChatStopsAnAnswerThatGoesOnAsBlankSpace(): void
    {
        $read = 0;
        $whole = '{"BFILEPATH":"a.docx","BFILETEXT":"Hi","BSUMMARY":"Hi","BEXPORT":null}';
        $aiFacade = $this->createStub(AiFacade::class);
        $aiFacade->method('chatStream')->willReturnCallback(static function (array $messages, callable $callback) use ($whole, &$read): array {
            foreach ([$whole, ...array_fill(0, 600, "\r\n")] as $chunk) {
                ++$read;
                $callback($chunk);
            }

            return ['provider' => 'openrouter', 'model' => 'test-model'];
        });
        $shown = '';

        $reply = $this->generator($aiFacade, $this->createStub(ChatDocumentOutput::class))->stream(
            $this->turn(),
            $this->model(),
            $this->messages(),
            ['provider' => 'openrouter', 'structured_output' => FileGenerationSchema::build()],
            static function (string|array $chunk) use (&$shown): void {
                $shown .= is_string($chunk) ? $chunk : '';
            },
            false,
            null,
        );

        self::assertSame(502, $read);
        self::assertSame($whole, rtrim((string) $reply->content));
        self::assertSame('stop', $reply->finishReason);
        self::assertStringStartsWith($whole, $shown);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: bool, 2: int, 3: string, 4: string, 5?: string}>
     */
    public static function blankRuns(): iterable
    {
        $whole = '{"BFILEPATH":"a.docx","BFILETEXT":"Hi","BSUMMARY":"Hi","BEXPORT":null}';
        $blank = array_fill(0, 600, "\r\n");

        yield 'after the whole answer' => [[$whole, ...$blank], true, 502, $whole, 'stop'];
        yield 'inside the answer' => [['{"BFILEPATH":"a.docx",', "\t       ", ...$blank], true, 499, '{"BFILEPATH":"a.docx",', 'length'];
        yield 'without a schema it is the model\'s answer' => [[$whole, ...$blank], false, 601, $whole, 'length'];
        yield 'a provider that streams without the schema' => [[$whole, ...$blank], true, 601, $whole, 'length', 'groq'];
    }

    private function generator(AiFacade $aiFacade, ChatDocumentOutput $documents): ChatReplyGenerator
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isConnected')->willReturn(false);

        return new ChatReplyGenerator(
            $aiFacade,
            $documents,
            new NullLogger(),
            new ProviderTranscriptCapture(),
            new DatabaseConnectionRelease(new StubConnectionRegistry(['default' => $connection]), new NullLogger()),
        );
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    private function messages(): array
    {
        return [['role' => 'user', 'content' => 'Write a Word document about Berlin.']];
    }

    private function turn(): ChatTurn
    {
        $message = (new Message())->setUserId(7)->setText('Write a Word document about Berlin.');

        return new ChatTurn($message, [], [], [], null, null, new PerfTimer());
    }

    private function model(): ChatModelChoice
    {
        return new ChatModelChoice(431, 'test', 'test-model', 7, false, false, false);
    }
}
