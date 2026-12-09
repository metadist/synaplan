<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\ModelRepository;
use App\Service\Document\ChatDocumentOutput;
use App\Service\File\GeneratedFileWriter;
use App\Service\Message\GeneratedMediaTextRenderer;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A buffered reply that carries a document envelope either becomes a file
 * or says why it did not: a model that wrote a document nobody could store
 * is a different failure from a model that wrote none.
 */
final class ChatDocumentOutputTest extends TestCase
{
    private const ENVELOPE = '{"BFILEPATH":"notes.docx","BFILETEXT":"# Notes\n\nFirst line."}';

    public function testADocumentThatCannotBeStoredSaysSo(): void
    {
        $writer = $this->createStub(GeneratedFileWriter::class);
        $writer->method('store')->willReturn(null);

        [$reply, $metadata] = $this->documents($writer)->deliverBufferedReply(
            self::ENVELOPE,
            [],
            new Message(),
            'officemaker',
            ['language' => 'en'],
            false,
        );

        self::assertSame(GeneratedMediaTextRenderer::MARKER_FILE_FAILED, $reply);
        self::assertSame(
            ['created' => false, 'reason' => ChatDocumentOutput::REASON_NOT_STORED],
            $metadata['document_generation'],
        );
        self::assertArrayNotHasKey('generated_file', $metadata);
    }

    public function testAStoredDocumentCarriesNoFailureReason(): void
    {
        $file = new File();
        $file->setFileName('notes.docx');
        $writer = $this->createStub(GeneratedFileWriter::class);
        $writer->method('store')->willReturn($file);

        [$reply, $metadata] = $this->documents($writer)->deliverBufferedReply(
            self::ENVELOPE,
            [],
            new Message(),
            'officemaker',
            ['language' => 'en'],
            false,
        );

        self::assertNotSame(GeneratedMediaTextRenderer::MARKER_FILE_FAILED, $reply);
        self::assertSame('notes.docx', $metadata['generated_file']['filename']);
        self::assertArrayNotHasKey('document_generation', $metadata);
    }

    private function documents(GeneratedFileWriter $writer): ChatDocumentOutput
    {
        return new ChatDocumentOutput(
            $this->createStub(ModelRepository::class),
            $this->createStub(EntityManagerInterface::class),
            $writer,
            new NullLogger(),
        );
    }
}
