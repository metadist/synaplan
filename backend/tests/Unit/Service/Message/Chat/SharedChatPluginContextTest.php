<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Chat;

use App\Entity\Message;
use App\Service\Document\ChatDocumentOutput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Memory\PendingMemoryExtraction;
use App\Service\Message\Chat\ChatMessageAssembler;
use App\Service\Message\Chat\ChatModelChoice;
use App\Service\Message\Chat\ChatSystemPromptAssembler;
use App\Service\Message\Chat\ChatTurn;
use App\Service\Prompt\ChatSystemPromptBuilder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A plugin adds what it holds for the person who asks (their casting list,
 * their invoices). In a chat several people write in, everybody would read
 * it in the answer: nobody's plugin is asked there.
 */
final class SharedChatPluginContextTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAPluginIsAskedOnlyInAChatOfOnePerson(bool $streamed): void
    {
        $sections = $this->createMock(ChatSystemPromptBuilder::class);
        $sections->method('decorateSelfAware')->willReturn(['prompt' => 'You help.', 'docs' => []]);
        $sections->expects(self::once())->method('pluginContext')->willReturn('The casting list of Ben.');
        $documents = $this->createStub(ChatDocumentOutput::class);
        $documents->method('withPdfExportHint')->willReturnArgument(0);
        $documents->method('withToolsHint')->willReturnArgument(0);
        $prompts = new ChatSystemPromptAssembler($sections, $documents, $this->createStub(ChatMessageAssembler::class), new NullLogger(), $this->createStub(PendingMemoryExtraction::class));
        $turn = new ChatTurn(new Message(), [], [], [], null, null, new PerfTimer());
        $model = new ChatModelChoice(null, null, null, 7, false, false, false);
        $told = static fn (array $options): string => ($streamed ? $prompts->forStreamedTurn($turn, $model, $options, null) : $prompts->forBufferedTurn($turn, $model, $options, null))->turnContext;

        self::assertStringContainsString('The casting list of Ben.', $told([]));
        self::assertStringNotContainsString('casting list', $told(['shared_chat' => true]));
    }
}
