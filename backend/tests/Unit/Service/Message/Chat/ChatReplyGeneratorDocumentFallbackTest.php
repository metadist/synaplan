<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Chat;

use App\AI\Service\AiFacade;
use App\Entity\Message;
use App\Prompt\PromptCatalog;
use App\Service\Chat\ProviderTranscriptCapture;
use App\Service\Document\ChatDocumentOutput;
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
 * When the document tools give the turn back, the model is asked for the JSON
 * envelope. The hint for the tools says "Do NOT return a BFILEPATH", so it
 * must not be in that request.
 */
final class ChatReplyGeneratorDocumentFallbackTest extends TestCase
{
    private const SYSTEM = 'Answer with a BFILEPATH envelope.';

    /** @var list<array<string, mixed>> */
    private array $asked = [];

    public function testTheBufferedAnswerIsAskedForWithoutTheToolsHint(): void
    {
        $this->generator()->complete($this->turn(), $this->model(), $this->messages(), [], [], null);

        self::assertSame(self::SYSTEM.' Project notes.', $this->asked[0]['content']);
    }

    public function testTheStreamedAnswerIsAskedForWithoutTheToolsHint(): void
    {
        $this->generator()->stream($this->turn(), $this->model(), $this->messages(), [], static function (): void {}, false, null);

        self::assertSame(self::SYSTEM.' Project notes.', $this->asked[0]['content']);
    }

    public function testTheHintIsAlsoRemovedFromAPromptInsideAUserMessage(): void
    {
        $messages = [['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => self::SYSTEM.PromptCatalog::officeMakerToolsAppendix()."\n\nWrite an offer."],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AA==']],
        ]]];

        $cleaned = ChatDocumentOutput::withoutToolsHint($messages);

        self::assertSame(self::SYSTEM."\n\nWrite an offer.", $cleaned[0]['content'][0]['text']);
        self::assertSame($messages[0]['content'][1], $cleaned[0]['content'][1]);
    }

    private function generator(): ChatReplyGenerator
    {
        $documents = $this->createStub(ChatDocumentOutput::class);
        $documents->method('tryToolsEdit')->willReturn(null);
        $aiFacade = $this->createStub(AiFacade::class);
        $aiFacade->method('chat')->willReturnCallback(function (array $messages): array {
            $this->asked = $messages;

            return ['content' => 'Offer', 'provider' => 'test', 'model' => 'test-model'];
        });
        $aiFacade->method('chatStream')->willReturnCallback(function (array $messages, callable $callback): array {
            $this->asked = $messages;
            $callback('Offer');

            return ['provider' => 'test', 'model' => 'test-model', 'usage' => []];
        });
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
        return [
            ['role' => 'system', 'content' => self::SYSTEM.PromptCatalog::officeMakerToolsAppendix().' Project notes.'],
            ['role' => 'user', 'content' => 'Write an offer as a Word document.'],
        ];
    }

    private function turn(): ChatTurn
    {
        $message = (new Message())->setUserId(7)->setText('Write an offer as a Word document.');

        return new ChatTurn($message, [], [], [], null, null, new PerfTimer());
    }

    private function model(): ChatModelChoice
    {
        return new ChatModelChoice(431, 'test', 'test-model', 7, false, false, false);
    }
}
