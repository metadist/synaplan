<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\Service\Agent\Describe\AgentDescriptionPrompt;

/**
 * Test-provider answer for "describe your agent": a set-up made of the words
 * of the description, so E2E and PHPUnit runs get a draft without a model.
 */
final class TestDescribedAgent
{
    /** A description that carries it gets an answer that is no set-up. */
    public const MARKER = 'SYNAPLAN-TEST-UNREADABLE';

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    public static function answer(array $messages): ?string
    {
        $asked = end($messages)['content'] ?? null;
        if (!is_string($asked) || !str_starts_with($asked, AgentDescriptionPrompt::PROMPT_START)) {
            return null;
        }
        $sentence = trim(substr($asked, strlen(AgentDescriptionPrompt::PROMPT_START)));
        if (str_contains($sentence, self::MARKER)) {
            return 'I would be glad to help with that.';
        }
        $time = 1 === preg_match('/\bat (\d{1,2})\b/i', $sentence, $hour) ? sprintf('%02d:00', (int) $hour[1]) : null;
        $when = match (true) {
            null !== $time => 'schedule',
            str_contains($sentence, 'mail arrives') => 'mail',
            default => 'chat',
        };

        return json_encode([
            'name' => 'Test news agent',
            'description' => 'Collects what was asked for.',
            'instructions' => "You collect news.\n".$sentence,
            'greeting' => 'Hi, I collect your news.',
            'starters' => ['What is new today?'],
            'when' => $when,
            'schedules' => null !== $time ? [['unit' => 'day', 'on' => null, 'at' => $time]] : [],
            'exact' => true,
            'task' => 'chat' === $when ? null : 'Collect the news of the last 24 hours.',
            'delivery' => str_contains(strtolower($sentence), 'mail me') ? 'email' : 'chat',
            'internet' => true,
            'mail_from' => 'mail' === $when ? ['Ada'] : [],
            'mail_contains' => 'mail' === $when ? ['invoice'] : [],
        ], JSON_THROW_ON_ERROR);
    }
}
