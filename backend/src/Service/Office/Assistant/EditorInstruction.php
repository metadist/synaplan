<?php

declare(strict_types=1);

namespace App\Service\Office\Assistant;

use App\Service\Api\OpenAiChatCaller;

/**
 * One more sentence for the AI in the office editor.
 *
 * Collabora tells the model to read the document with a tool before it
 * answers a question about it. A small model skips that at times and makes
 * the answer up. The sentence is with the question, because that is where it
 * is followed: in a test with gpt-oss-120b the model called a tool that
 * reads before it answered in all of 94 tries, and only in 22 of 30 when the
 * same sentence was at the end of what the editor says itself. Requests for
 * something new stay as they were.
 */
final class EditorInstruction
{
    /** Without it the editor has nothing to read the document with. */
    private const READER = 'extract_document_structure';
    private const READ_FIRST = '[The text of the open document is not in this conversation until you have read it with a tool. Never answer a question about what it says, also not a short one, before you have read it: you would be guessing.]';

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
        $last = array_key_last($messages);
        // What comes after a tool is no question any more.
        if (null === $last || 'user' !== ($messages[$last]['role'] ?? null)) {
            return $messages;
        }
        $question = $messages[$last]['content'] ?? '';
        if (\is_string($question)) {
            $messages[$last]['content'] = self::READ_FIRST."\n\n".$question;
        } elseif (\is_array($question)) {
            $messages[$last]['content'] = [['type' => 'text', 'text' => self::READ_FIRST], ...$question];
        }

        return $messages;
    }
}
