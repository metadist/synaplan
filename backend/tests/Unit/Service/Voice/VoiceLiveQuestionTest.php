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

    public function testFilesAloneAreAMessageAndNothingAtAllIsNot(): void
    {
        self::assertFalse(VoiceLiveQuestion::fromBody(['question' => '', 'typed' => true, 'fileIds' => [3]])->isEmpty());
        self::assertTrue(VoiceLiveQuestion::fromBody(['question' => '   ', 'typed' => true, 'fileIds' => 'all'])->isEmpty());
        self::assertTrue(VoiceLiveQuestion::fromBody(['question' => ['x'], 'typed' => 'yes'])->isEmpty());
        self::assertTrue(VoiceLiveQuestion::spoken('  ')->isEmpty());
    }
}
