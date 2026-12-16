<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\FileCategory;
use App\Model\FileExtraction;
use App\Model\FileTypes;
use App\Service\File\FileStorageService;
use PHPUnit\Framework\TestCase;

/**
 * One declaration per extension (#1915). The sets below are the lists the
 * separate classes used to keep, frozen so a new type is a conscious edit
 * of FileTypes and not a second copy.
 */
final class FileTypesTest extends TestCase
{
    public function testStoredExtensionsMatchTheUploadAllowList(): void
    {
        $stored = FileTypes::storedExtensions();
        sort($stored);

        self::assertSame([
            'avi', 'csv', 'doc', 'docx', 'gif', 'heic', 'heif', 'ics', 'jar', 'jpeg', 'jpg', 'key',
            'm4a', 'md', 'mkv', 'mov', 'mp3', 'mp4', 'numbers', 'ocnote', 'odf', 'odg', 'odp', 'ods',
            'odt', 'ogg', 'pages', 'pdf', 'png', 'ppt', 'pptx', 'rtf', 'txt', 'wav', 'webm', 'webp',
            'xls', 'xlsx',
        ], $stored);
        self::assertSame($stored, $this->sorted(FileStorageService::getAllowedExtensions()));
    }

    public function testWhatsAppAcceptsItsOwnContainersAndNotOfficeExtras(): void
    {
        $accepted = FileTypes::whatsappExtensions();
        sort($accepted);

        self::assertSame([
            '3gp', 'amr', 'csv', 'doc', 'docx', 'gif', 'jpeg', 'jpg', 'm4a', 'md', 'mp3', 'mp4',
            'ogg', 'opus', 'pdf', 'png', 'ppt', 'pptx', 'txt', 'wav', 'webm', 'webp', 'xls', 'xlsx',
        ], $accepted);
        self::assertFalse(FileTypes::acceptsWhatsApp('odt'));
        self::assertFalse(FileTypes::acceptsWhatsApp('jar'));
        self::assertTrue(FileTypes::acceptsWhatsApp('3gp'));
    }

    public function testEachExtensionHasOneExtractionAndOneRoutingCategory(): void
    {
        $routed = [];
        foreach (FileTypes::extensions() as $extension) {
            $extraction = FileTypes::extraction($extension);
            self::assertInstanceOf(FileExtraction::class, $extraction, $extension);
            $category = FileTypes::routingCategory($extension);
            if (null === $category) {
                continue;
            }
            self::assertArrayNotHasKey($extension, $routed, $extension.' is routed twice');
            $routed[$extension] = $category;
        }

        self::assertSame(FileCategory::Audio, $routed['webm']);
        self::assertSame(FileCategory::Video, FileTypes::conversationCategory('webm'));
        self::assertSame(FileCategory::Audio, FileTypes::conversationCategory('aac'));
        self::assertNull(FileTypes::routingCategory('aac'));
    }

    public function testStoredExtensionsAreVectorizableMediaOrStoreOnly(): void
    {
        foreach (FileTypes::storedExtensions() as $extension) {
            $fromExtraction = FileExtraction::Native === FileTypes::extraction($extension)
                || FileExtraction::Office === FileTypes::extraction($extension);
            self::assertSame($fromExtraction, FileTypes::isVectorizable($extension), $extension);
            $kinds = (int) $fromExtraction + (int) FileTypes::isRagMedia($extension) + (int) FileTypes::isStoreOnly($extension);
            self::assertSame(1, $kinds, $extension.' must be exactly one of vectorizable, media or store-only');
        }
        self::assertTrue(FileTypes::isStoreOnly('jar'));
        self::assertSame(['jar'], FileTypes::storeOnlyExtensions());
        self::assertSame(['eml', 'msg'], FileTypes::mailExtensions());
    }

    public function testUnknownExtensionIsNotACategory(): void
    {
        self::assertNull(FileTypes::routingCategory('xyz'));
        self::assertNull(FileTypes::extraction('xyz'));
        self::assertFalse(FileTypes::isRagMedia('xyz'));
        self::assertNull(FileTypes::mime('xyz'));
    }

    public function testCapabilityGroupsCoverEveryStoredExtensionOnce(): void
    {
        $grouped = [];
        foreach (FileTypes::capabilityGroups() as $extensions) {
            foreach ($extensions as $extension) {
                $grouped[] = $extension;
            }
        }
        self::assertSame($this->sorted(FileTypes::storedExtensions()), $this->sorted($grouped));
        self::assertContains('rtf', FileTypes::capabilityGroups()['other']);
        self::assertContains('jar', FileTypes::capabilityGroups()['archives']);
        self::assertContains('webm', FileTypes::capabilityGroups()['video']);
        self::assertNotContains('webm', FileTypes::capabilityGroups()['audio']);
    }

    public function testWatchAndPreviewKeepTheirOldMembership(): void
    {
        self::assertSame('document', FileTypes::watchKind('markdown'));
        self::assertSame('document', FileTypes::watchKind('rtf'));
        self::assertNull(FileTypes::watchKind('pages'));
        self::assertSame('image', FileTypes::watchKind('webp'));
        self::assertNull(FileTypes::watchKind('heic'));
        self::assertSame('image', FileTypes::previewKind('gif'));
        self::assertSame('video', FileTypes::previewKind('webm'));
        self::assertNull(FileTypes::previewKind('mov'));
        self::assertTrue(FileTypes::isResearchDocument('pptx'));
        self::assertFalse(FileTypes::isResearchDocument('odt'));
        self::assertTrue(FileTypes::transcribes('wma'));
        self::assertTrue(FileTypes::transcribes('webm'));
        self::assertFalse(FileTypes::is('webm', FileCategory::Video));
    }

    public function testAServersContentTypeNamesTheDocumentToRead(): void
    {
        self::assertSame('pdf', FileTypes::researchExtensionForMime('application/pdf'));
        self::assertSame('pdf', FileTypes::researchExtensionForMime('Application/PDF; charset=binary'));
        self::assertSame('docx', FileTypes::researchExtensionForMime('application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
        self::assertSame('xls', FileTypes::researchExtensionForMime('application/vnd.ms-excel'));
        self::assertNull(FileTypes::researchExtensionForMime('image/png'));
        self::assertNull(FileTypes::researchExtensionForMime('application/zip'));
        self::assertNull(FileTypes::researchExtensionForMime(''));
        self::assertNull(FileTypes::researchExtensionForMime(null));
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
