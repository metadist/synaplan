<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\Service\Voice\VoiceLiveQuestion;
use PHPUnit\Framework\TestCase;

final class VoiceLiveQuestionTest extends TestCase
{
    public function testASpokenQuestionNeverCarriesFiles(): void
    {
        $question = VoiceLiveQuestion::fromBody(['question' => '  When do the shops close? ', 'fileIds' => [3, 4]]);

        self::assertSame('When do the shops close?', $question->text);
        self::assertFalse($question->typed);
        self::assertSame([], $question->fileIds);
        self::assertFalse($question->isEmpty());
    }

    public function testATypedMessageKeepsOnlyUsableFileIds(): void
    {
        $question = VoiceLiveQuestion::fromBody([
            'question' => 'What is in this file?',
            'typed' => true,
            'fileIds' => [12, '13', 0, -4, 1.5, null, 12, ['7'], 15],
        ]);

        self::assertTrue($question->typed);
        self::assertSame([12, 15], $question->fileIds);
    }

    public function testATypedMessageIsCutToTheLimits(): void
    {
        $question = VoiceLiveQuestion::fromBody([
            'question' => str_repeat('ä', VoiceLiveQuestion::MAX_TEXT_LENGTH + 50),
            'typed' => true,
            'fileIds' => range(1, VoiceLiveQuestion::MAX_FILES + 5),
        ]);

        self::assertSame(VoiceLiveQuestion::MAX_TEXT_LENGTH, mb_strlen($question->text));
        self::assertCount(VoiceLiveQuestion::MAX_FILES, $question->fileIds);
    }

    public function testATypedMessageCarriesTheQuoteAndTheFolderOfTheComposer(): void
    {
        $question = VoiceLiveQuestion::fromBody([
            'question' => 'What does this mean?',
            'typed' => true,
            'quote' => ['text' => '  '.str_repeat('q', VoiceLiveQuestion::MAX_QUOTE_LENGTH + 20), 'messageId' => 41],
            'folder' => 'Contracts 2026',
        ]);

        self::assertSame(VoiceLiveQuestion::MAX_QUOTE_LENGTH, mb_strlen((string) $question->quotedText));
        self::assertSame(41, $question->quotedMessageId);
        self::assertSame('Contracts 2026', $question->ragGroupKey);
    }

    public function testAQuoteOrFolderThatCannotBeUsedIsLeftOut(): void
    {
        $noText = VoiceLiveQuestion::fromBody(['question' => 'Hi', 'typed' => true, 'quote' => ['text' => '  ', 'messageId' => 41]]);
        self::assertNull($noText->quotedText);
        self::assertNull($noText->quotedMessageId);

        $badSource = VoiceLiveQuestion::fromBody(['question' => 'Hi', 'typed' => true, 'quote' => ['text' => 'a passage', 'messageId' => '41']]);
        self::assertSame('a passage', $badSource->quotedText);
        self::assertNull($badSource->quotedMessageId);

        foreach ([7, ['x'], '', "two\nlines", str_repeat('f', VoiceLiveQuestion::MAX_FOLDER_LENGTH + 1)] as $folder) {
            self::assertNull(VoiceLiveQuestion::fromBody(['question' => 'Hi', 'typed' => true, 'folder' => $folder])->ragGroupKey);
        }
    }

    public function testASpokenQuestionTakesNeitherQuoteNorFolder(): void
    {
        $question = VoiceLiveQuestion::fromBody(['question' => 'Hi', 'quote' => ['text' => 'a passage'], 'folder' => 'Contracts']);

        self::assertNull($question->quotedText);
        self::assertNull($question->ragGroupKey);
    }

    public function testFilesAloneAreAMessageAndNothingAtAllIsNot(): void
    {
        self::assertFalse(VoiceLiveQuestion::fromBody(['question' => '', 'typed' => true, 'fileIds' => [3]])->isEmpty());
        self::assertTrue(VoiceLiveQuestion::fromBody(['question' => '   ', 'typed' => true, 'fileIds' => 'all'])->isEmpty());
        self::assertTrue(VoiceLiveQuestion::fromBody(['question' => ['x'], 'typed' => 'yes'])->isEmpty());
        self::assertTrue(VoiceLiveQuestion::spoken('  ')->isEmpty());
    }
}
