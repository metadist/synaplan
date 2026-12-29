<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Service\File\ConversationFile;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\ConversationFileHistory;
use PHPUnit\Framework\TestCase;

class ConversationFileHistoryTest extends TestCase
{
    public function testForChatSerializesCatalogEntries(): void
    {
        $entry = new ConversationFile(
            'file:77',
            'contract.pdf',
            ConversationFile::CATEGORY_DOCUMENT,
            ConversationFile::ORIGIN_UPLOADED,
            '/tmp/contract.pdf',
            '13/000/contract.pdf',
            77,
            100,
            'IN',
            'Clause 1.',
        );
        $entry->mime = 'application/pdf';

        $catalog = $this->createMock(ConversationFileCatalog::class);
        $catalog->expects($this->exactly(3))
            ->method('buildForChat')
            ->with(7, 42, false)
            ->willReturn([$entry]);

        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn(77);
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserAndIds')->willReturnMap([[8, [77], [$file]], [9, [77], []]]);
        $history = new ConversationFileHistory($catalog, $files);

        $row = [
            'id' => 77,
            'reference' => 'file:77',
            'name' => 'contract.pdf',
            'category' => 'document',
            'origin' => 'uploaded',
            'fileType' => 'pdf',
            'messageId' => 100,
            'hasText' => true,
            'mime' => 'application/pdf',
        ];
        $this->assertSame([$row], $history->forChat(7, 42));
        $this->assertSame([$row + ['mine' => true]], $history->forReader(8, 7, 42), 'the person who sent it');
        $this->assertSame([$row + ['mine' => false]], $history->forReader(9, 7, 42), 'somebody else');
    }
}
