<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * The plan of the dev planner ({@see TestProvider}) for
 * `researchstep: <question>` in a message: a research step, and a reply step
 * after it that hands on the report. A Saved Task without steps of its own
 * gets such a plan from the planner when it asks for research; the research
 * step waits for the report, the reply step runs once it is there.
 */
final class TestResearchStepPlan
{
    private const MARKER = '/\bresearchstep:\s*([^\n]+)/i';

    public static function matches(string $text): bool
    {
        return null !== self::question($text);
    }

    /** The plan as JSON for a planner request whose message carries the marker; null without it. */
    public static function answer(string $userContent): ?string
    {
        $data = json_decode($userContent, true);
        $question = self::question(is_array($data) ? (string) ($data['BTEXT'] ?? '') : $userContent);
        if (null === $question) {
            return null;
        }

        return json_encode([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'research', 'params' => ['question' => $question, 'depth' => 'quick']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private static function question(string $text): ?string
    {
        if (1 !== preg_match(self::MARKER, $text, $match)) {
            return null;
        }
        $question = trim(strtolower($match[1]), " \t.");

        return '' !== $question ? $question : null;
    }
}
