<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Knowledge;

use App\Service\Knowledge\KnowledgeContextFormatter;
use PHPUnit\Framework\TestCase;

/**
 * The model is told which source is a whole file and which is a piece of
 * one, so it counts from the first and does not count from the second.
 */
final class KnowledgeContextFormatterWholeFileTest extends TestCase
{
    public function testAWholeFileSaysSo(): void
    {
        $context = (new KnowledgeContextFormatter())->formatRagContext([
            ['chunk_id' => 'c-1', 'file_name' => 'guests.csv', 'chunk_text' => "Name,Status\nAnna,yes", KnowledgeContextFormatter::WHOLE_FILE => true],
        ]);

        self::assertStringContainsString("[Source 1] guests.csv (the whole file)\nName,Status\nAnna,yes\n", $context);
        self::assertStringContainsString(KnowledgeContextFormatter::WHOLE_FILE_RULE, $context);
        self::assertStringNotContainsString(KnowledgeContextFormatter::FILE_PART_RULE, $context);
    }

    public function testAPieceOfALongFileSaysSo(): void
    {
        $context = (new KnowledgeContextFormatter())->formatRagContext([
            ['chunk_id' => 'c-1', 'file_name' => 'report.pdf', 'chunk_text' => 'Clause 4.', KnowledgeContextFormatter::FILE_PART => true],
        ]);

        self::assertStringContainsString("[Source 1] report.pdf (a part of the file)\nClause 4.\n", $context);
        self::assertStringContainsString(KnowledgeContextFormatter::FILE_PART_RULE, $context);
        self::assertStringNotContainsString(KnowledgeContextFormatter::WHOLE_FILE_RULE, $context);
    }

    public function testAFileWithoutANameStillSaysWhatItIs(): void
    {
        $context = (new KnowledgeContextFormatter())->formatRagContext([
            ['chunk_id' => 'c-1', 'chunk_text' => 'Anna,yes', KnowledgeContextFormatter::WHOLE_FILE => true],
        ]);

        self::assertStringContainsString("[Source 1] (the whole file)\nAnna,yes\n", $context);
    }

    public function testASourceWithoutAMarkReadsAsBefore(): void
    {
        $context = (new KnowledgeContextFormatter())->formatRagContext([
            ['chunk_id' => 'c-1', 'file_name' => 'q3.pdf', 'chunk_text' => 'playbook'],
        ]);

        self::assertSame(
            "\n\n## Knowledge Base Context (relevant to your task):\n[Source 1] q3.pdf\nplaybook\n\nUse this context to provide accurate and specific answers.\nCite a source as [1], [2], matching the Source numbers above. Only cite numbers from this list.\n",
            $context,
        );
    }
}
