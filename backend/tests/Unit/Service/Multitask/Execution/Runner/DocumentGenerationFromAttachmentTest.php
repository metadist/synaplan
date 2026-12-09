<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\File;
use App\Entity\Message;
use App\Service\File\GeneratedDocumentBundle;
use App\Service\File\GeneratedDocumentStore;
use App\Service\File\UnreadSourceGuard;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;
use App\Service\Multitask\Execution\Runner\DocumentGenerationRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DocumentGenerationFromAttachmentTest extends TestCase
{
    private const SCAN = 'Kannst du mir daraus eine neue pdf Datei machen, Unreinheiten vom Scan beseitigen, den Hintergrund sauber weiß machen. Der Original Bogen sollte erhalten bleiben';

    public function testALongScanIsWrittenFromItsText(): void
    {
        $body = str_repeat("1. Frage zur Anamnese? Ja / Nein\n", 80);
        $stored = new File();
        $stored->setFileName('bogen.pdf');
        $stored->setFilePath('1/bogen.pdf');
        $stored->setFileType('pdf');
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects($this->never())->method('handle');
        $documents = $this->createMock(GeneratedDocumentStore::class);
        $documents->expects($this->once())->method('store')->with(
            $this->callback(function (array $data) use ($body): bool {
                return $data['content'] === trim($body)
                    && 'docx' === $data['extension']
                    && 'pdf' === ($data['export'] ?? null)
                    && str_ends_with((string) $data['filename'], '.docx');
            }),
            $this->isInstanceOf(Message::class),
        )->willReturn(new GeneratedDocumentBundle($stored));

        $result = $this->runner($handler, $documents)->run(
            new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => self::SCAN]),
            new NodeContext($this->message(self::SCAN, $body), [], 1, ['language' => 'de']),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame('attached_text', $result->metadata['document_generation']['source']);
        self::assertSame('/api/v1/files/uploads/1/bogen.pdf', $result->files[0]['path']);
    }

    public function testAScanWithoutTextDoesNotCallTheModel(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects($this->never())->method('handle');
        $documents = $this->createMock(GeneratedDocumentStore::class);
        $documents->expects($this->never())->method('store');

        $result = $this->runner($handler, $documents)->run(
            new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => self::SCAN]),
            new NodeContext($this->message(self::SCAN, ''), [], 1, ['language' => 'de']),
        );

        self::assertFalse($result->isSuccessful());
        self::assertSame('The attached document has no readable text, so no new file was created.', $result->error);
    }

    public function testAFileThatCannotBeWrittenIsNotBlamedOnAModel(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects($this->never())->method('handle');
        $documents = $this->createStub(GeneratedDocumentStore::class);
        $documents->method('store')->willReturn(null);

        $result = $this->runner($handler, $documents)->run(
            new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => self::SCAN]),
            new NodeContext($this->message(self::SCAN, str_repeat("1. Frage zur Anamnese? Ja / Nein\n", 80)), [], 1, ['language' => 'de']),
        );

        self::assertFalse($result->isSuccessful());
        self::assertSame('Ich konnte das Dokument nicht erstellen: Bei uns ist etwas schiefgegangen. Bitte versuche es noch einmal.', $result->error);
        self::assertFalse($result->metadata[ModelFallbackRunner::META_FAILURE]['retryable']);
    }

    public function testAProviderTimeoutDoesNotNameTheProvider(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects($this->once())->method('handle')->willThrowException(new \RuntimeException(
            'Google chat error: Idle timeout reached for "https://generativelanguage.googleapis.com/v1beta/models/gemini:generateContent".',
        ));

        $result = $this->runner($handler, null)->run(
            new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => 'Schreibe eine kurze Preisliste als PDF']),
            new NodeContext($this->message('Schreibe eine kurze Preisliste als PDF', 'Bier 3'), [], 1, ['language' => 'de']),
        );

        self::assertFalse($result->isSuccessful());
        self::assertSame(
            'Ich konnte das Dokument nicht erstellen: Das KI-Modell hat nicht rechtzeitig geantwortet. Bitte versuche es in ein paar Minuten noch einmal.',
            $result->error,
        );
        self::assertStringNotContainsString('Google', (string) $result->error);
        self::assertStringNotContainsString('http', (string) $result->error);
    }

    private function runner(ChatHandler $handler, ?GeneratedDocumentStore $documents): DocumentGenerationRunner
    {
        $guard = $this->createStub(UnreadSourceGuard::class);
        $guard->method('refusalFor')->willReturn(null);

        return new DocumentGenerationRunner($handler, new NullLogger(), $guard, null, $documents);
    }

    private function message(string $text, string $fileText): Message
    {
        $file = new File();
        $file->setFileName('bogen.pdf');
        $file->setFileType('pdf');
        $file->setFileText($fileText);
        $message = new Message();
        $message->setText($text);
        $message->setUserId(1);
        $message->addFile($file);

        return $message;
    }
}
