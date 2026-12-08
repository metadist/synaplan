<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Chat;

use App\AI\Service\AiFacade;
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
