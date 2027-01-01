<?php

declare(strict_types=1);

namespace App\Service\Office\Assistant;

use App\Service\Api\OpenAiChatCaller;

/**
 * One more sentence for the AI in the office editor.
 *
 * Collabora tells the model to read the document with a tool before it
 * answers a question about it. A small model skips that at times and makes
 * the answer up: 21 of 96 questions in a test with gpt-oss-120b, and none of
 * 96 with this sentence. Requests for something new stay as they were.
 */
final class EditorInstruction
{
    /** Without it the editor has nothing to read the document with. */
    private const READER = 'extract_document_structure';
    private const READ_FIRST = 'The text of the open document is not in this conversation until you have read it with a tool. Never answer a question about what it says, also not a short one, before you have read it: you would be guessing.';

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools    as the client declares them
     *
     * @return list<array<string, mixed>>
     */
    public static function addTo(array $messages, array $tools, OpenAiChatCaller $caller): array
    {
        if (!$caller->isOfficeEditor() || !\in_array(self::READER, array_column(array_column($tools, 'function'), 'name'), true)) {
            return $messages;
        }
        // Behind what the editor says itself: not every model takes a second system message.
        $own = $messages[0] ?? [];
        if ('system' === ($own['role'] ?? null) && \is_string($own['content'] ?? null)) {
            $messages[0]['content'] = $own['content']."\n\n".self::READ_FIRST;

            return $messages;
        }

        return [['role' => 'system', 'content' => self::READ_FIRST], ...$messages];
    }
}
