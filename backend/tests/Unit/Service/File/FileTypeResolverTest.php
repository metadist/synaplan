<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Model\FileCategory;
use App\Model\FileExtraction;
use App\Model\FileTypes;
use App\Service\File\FileStorageService;
use App\Service\File\FileTypeResolver;
use PHPUnit\Framework\TestCase;

/**
 * #1300: one canonical "generic kind → concrete extension / category" resolver
 * shared by MessageClassifier and FileAnalysisHandler so generated files (which
 * store a generic BFILETYPE like 'audio') can never bypass file_analysis again.
 */
final class FileTypeResolverTest extends TestCase
{
    public function testConcreteExtensionInTypeIsTrusted(): void
    {
        self::assertSame('pdf', FileTypeResolver::resolveExtension('pdf', 'report.docx'));
    }

    public function testGenericKindRecoversExtensionFromFilename(): void
    {
        // Generated TTS audio: BFILETYPE='audio', filename carries the real ext.
        self::assertSame('mp3', FileTypeResolver::resolveExtension('audio', 'tts_123.mp3'));
        self::assertSame('mp4', FileTypeResolver::resolveExtension('video', 'clip.mp4'));
    }

    public function testGenericKindRecoversExtensionFromPathWhenNameHasNone(): void
    {
        self::assertSame('wav', FileTypeResolver::resolveExtension('audio', 'voice', '13/sess/voice.wav'));
    }

    public function testGenericKindWithoutAnyExtensionMapsToRepresentative(): void
    {
        self::assertSame('mp3', FileTypeResolver::resolveExtension('audio', 'voice'));
        self::assertSame('png', FileTypeResolver::resolveExtension('image', ''));
        self::assertSame('mp4', FileTypeResolver::resolveExtension('video', ''));
        self::assertSame('txt', FileTypeResolver::resolveExtension('document', ''));
    }

    public function testIsGenericFileKind(): void
    {
        self::assertTrue(FileTypeResolver::isGenericFileKind('audio'));
        self::assertTrue(FileTypeResolver::isGenericFileKind('IMAGE'));
        self::assertFalse(FileTypeResolver::isGenericFileKind('mp3'));
        self::assertFalse(FileTypeResolver::isGenericFileKind(''));
    }

    /**
     * The regression at the heart of #1300: a generated file stored with a
     * generic kind must resolve to the correct analyzable category so the
     * classifier routes it to file_analysis instead of the AI sorter + RAG.
     */
    public function testResolveCategoryForGeneratedGenericKinds(): void
    {
        self::assertSame(FileCategory::Audio, FileTypeResolver::resolveCategory('audio', 'tts_1.mp3'));
        self::assertSame(FileCategory::Audio, FileTypeResolver::resolveCategory('audio', 'voice')); // → mp3
        self::assertSame(FileCategory::Video, FileTypeResolver::resolveCategory('video', 'render.mp4'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('document', 'out.pdf'));
        self::assertSame(FileCategory::Image, FileTypeResolver::resolveCategory('image', 'gen.png'));
    }

    public function testResolveCategoryForConcreteExtensions(): void
    {
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('pdf', 'a.pdf'));
        self::assertSame(FileCategory::Image, FileTypeResolver::resolveCategory('png', 'a.png'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('ics', 'invite.ics'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('odt', 'notes.odt'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('ods', 'sheet.ods'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('odp', 'deck.odp'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('odg', 'draw.odg'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('odf', 'formula.odf'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('rtf', 'letter.rtf'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('pages', 'essay.pages'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('numbers', 'budget.numbers'));
        self::assertSame(FileCategory::Document, FileTypeResolver::resolveCategory('key', 'talk.key'));
        self::assertNull(FileTypeResolver::resolveCategory('xyz', 'a.xyz'));
        self::assertNull(FileTypeResolver::resolveCategory('heic', 'photo.heic'));
        self::assertNull(FileTypeResolver::resolveCategory('jar', 'mod.jar'));
    }

    /**
     * Issue #1907: every accepted upload that is not an image, audio, video,
     * HEIC (transcoded to JPEG on store), or a store-only archive must be a
     * document so the chat path extracts it and FileTypeResolver can route it.
     */
    public function testEveryAllowedNonMediaExtensionIsADocument(): void
    {
        foreach (FileStorageService::getAllowedExtensions() as $ext) {
            if (FileTypes::isStoreOnly($ext) || FileTypes::isHeic($ext) || FileTypes::isRagMedia($ext)) {
                continue;
            }
            if (FileTypes::is($ext, FileCategory::Audio) || FileTypes::is($ext, FileCategory::Video)) {
                continue;
            }

            self::assertSame(
                FileCategory::Document,
                FileTypeResolver::resolveCategory($ext, 'file.'.$ext),
                $ext.' is allowed to upload but is never extracted on the chat path',
            );
            self::assertTrue(FileTypes::extraction($ext) === FileExtraction::Native || FileTypes::extraction($ext) === FileExtraction::Office);
        }
    }
}
