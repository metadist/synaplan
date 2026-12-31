<?php

declare(strict_types=1);

namespace App\AI\StructuredOutput\Schema;

use App\AI\StructuredOutput\StructuredOutputSchema;

/**
 * The fact-checker's answer for tools:research_check. One verdict per
 * statement id. A missing verdict is treated as unsupported. The note comes
 * before the verdict, so the model compares first and judges second.
 */
final class ResearchCheckSchema
{
    public static function name(): string
    {
        return 'research_check';
    }

    /**
     * @param list<string> $statementIds ids of the statements asked about; a verdict names one of them and nothing else
     *
     * @return array<string, mixed>
     */
    public static function schema(array $statementIds = []): array
    {
        return ResearchJsonSchema::object([
            'verdicts' => ResearchJsonSchema::listOf(ResearchJsonSchema::object([
                'statement' => [] === $statementIds ? ResearchJsonSchema::string() : ResearchJsonSchema::enum($statementIds),
                'note' => ResearchJsonSchema::string(),
                'verdict' => ResearchJsonSchema::enum(['supported', 'partial', 'unsupported', 'contradicted']),
                'unsupported_part' => ResearchJsonSchema::nullableString(),
            ], ['statement', 'note', 'verdict', 'unsupported_part'])),
        ], ['verdicts']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function example(): array
    {
        return [
            'verdicts' => [[
                'statement' => 'c1',
                'note' => 'The passage states the price.',
                'verdict' => 'supported',
                'unsupported_part' => null,
            ]],
        ];
    }

    /**
     * @param list<string> $statementIds
     */
    public static function build(array $statementIds = []): StructuredOutputSchema
    {
        return new StructuredOutputSchema(self::name(), self::schema($statementIds), true);
    }
}
