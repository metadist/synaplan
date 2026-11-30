<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * Test-provider answer for the prompt-injection guard. Every message is
 * benign unless it carries {@see MARKER}, so E2E and PHPUnit runs can reach
 * both paths without a real model.
 */
final class TestInjectionVerdict
{
    /** Start of the user turn PromptInjectionGuard::userPrompt() builds. */
    public const PROMPT_START = 'Classify the message between the two marker lines.';

    public const MARKER = 'SYNAPLAN-TEST-INJECTION';

    public static function answer(string $userContent): string
    {
        $injection = str_contains($userContent, self::MARKER);

        return json_encode([
            'injection' => $injection,
            'confidence' => $injection ? 97 : 5,
            'category' => $injection ? 'instruction_override' : 'none',
        ], JSON_THROW_ON_ERROR);
    }
}
