<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\AI\StructuredOutput\StructuredOutputSchema;

/**
 * Test-provider answers for the steps of a research run (the
 * `tools:research_*` prompts), so a run with the test model goes from the
 * question to a checked report without a real model:
 *
 * - brief: the goal is the question. A question written as
 *   `<instruction>: <topic>` has the topic as its goal, so
 *   "Research this: EU artificial intelligence act" researches
 *   "EU artificial intelligence act". English, a report, no question back.
 * - plan: one point, titled and searched with the goal. The search fixture
 *   `tests/Fixtures/research/search/eu-ai-act.json` answers
 *   "eu artificial intelligence act"; any other goal finds nothing.
 * - triage: every result is read.
 * - read: one finding for the first point, from the first passage of the
 *   page, quoted word for word.
 * - next step (rounds): every point is answered, the run finishes.
 * - write: one sentence per finding, cited with its id.
 * - check: every statement is supported.
 *
 * Any other call is not a research step and gets null.
 */
final class TestResearchStages
{
    private const WRITER = '# Research writer';
    private const MAX_QUOTE_WORDS = 25;

    /**
     * @param list<array<string, mixed>> $messages
     */
    public static function answer(array $messages, ?StructuredOutputSchema $schema): ?string
    {
        $system = self::content($messages, 'system');
        $user = self::content($messages, 'user');
        if (null === $schema) {
            return str_starts_with($system, self::WRITER) ? self::report($system) : null;
        }

        $data = match ($schema->name) {
            'research_brief' => self::brief($user),
            'research_plan' => self::plan($system),
            'research_triage' => self::triage($system),
            'research_evidence' => self::evidence($system),
            'research_decision' => self::decision($system),
            'research_check' => self::verdicts($user),
            default => null,
        };
        if (null === $data) {
            return null;
        }
        $missing = array_diff($schema->schema['required'] ?? [], array_keys($data));
        if ([] !== $missing) {
            throw new \LogicException(sprintf('TestProvider: mock output for schema "%s" is missing required key(s): %s', $schema->name, implode(', ', $missing)));
        }

        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, mixed>
     */
    private static function brief(string $question): array
    {
        $goal = trim($question);
        if (1 === preg_match('/^[^:\n]{1,60}:\s*(\S.*)$/su', $goal, $topic)) {
            $goal = trim($topic[1]);
        }

        return [
            'goal' => $goal,
            'output' => 'report',
            'audience' => 'the person asking',
            'language' => 'en',
            'news' => false,
            'time_frame' => null,
            'region' => null,
            'must_use' => [],
            'must_avoid' => [],
            'ambiguity' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function plan(string $system): array
    {
        $goal = self::block($system, 'brief');

        return [
            'points' => [[
                'id' => 'p1',
                'title' => $goal,
                'why' => 'The question asks for it.',
                'queries' => [['q' => $goal, 'language' => 'en']],
                'scope' => 'web',
            ]],
            'outline' => ['Summary'],
            'estimate' => ['minutes' => 1, 'cost' => 0],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function triage(string $system): array
    {
        $point = self::firstPoint($system);
        preg_match_all('/^(r\d+)$/m', self::block($system, 'results'), $ids);

        return ['results' => array_map(static fn (string $id): array => [
            'id' => $id,
            'point' => $point,
            'kind' => 'official',
            'fresh' => null,
            'read' => true,
            'reason' => 'The test model reads every result.',
        ], $ids[1])];
    }

    /**
     * @return array<string, mixed>
     */
    private static function evidence(string $system): array
    {
        preg_match('/<source id="([^"]*)"/', $system, $source);
        $findings = [];
        if (1 === preg_match('/^\[(§\d+)\] (.+)$/mu', $system, $passage)) {
            $words = preg_split('/\s+/u', trim($passage[2])) ?: [];
            $quote = implode(' ', array_slice($words, 0, self::MAX_QUOTE_WORDS));
            $findings[] = [
                'point' => self::firstPoint($system),
                'fact' => $quote,
                'passages' => [$passage[1]],
                'quote' => ['text' => $quote, 'passage' => $passage[1]],
                'confidence' => 'high',
            ];
        }

        return [
            'source_id' => $source[1] ?? '',
            'useful' => [] !== $findings,
            'published' => null,
            'kind' => 'official',
            'findings' => $findings,
            'leads' => [],
            'flags' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decision(string $system): array
    {
        preg_match_all('/^(p\d+) /m', self::block($system, 'plan'), $ids);

        return [
            'points' => array_map(static fn (string $id): array => [
                'id' => $id,
                'status' => 'answered',
                'note' => 'The test model found enough.',
            ], $ids[1]),
            'actions' => [],
            'finish' => 'covered',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function verdicts(string $user): array
    {
        preg_match_all('/<statement id="([^"]+)">/', $user, $ids);

        return ['verdicts' => array_map(static fn (string $id): array => [
            'statement' => $id,
            'note' => 'The cited passage states it.',
            'verdict' => 'supported',
            'unsupported_part' => null,
        ], $ids[1])];
    }

    /** One sentence per evidence line `- e1 <fact> quote: <quote>`, ending in its id. */
    private static function report(string $system): string
    {
        preg_match_all('/^- (e\d+) (.+?)(?: quote: .*)?$/m', self::block($system, 'evidence'), $cards, PREG_SET_ORDER);
        $sentences = array_map(
            static fn (array $card): string => rtrim(trim($card[2]), '.').' ['.$card[1].'].',
            $cards,
        );

        return [] === $sentences ? '' : "## Summary\n\n".implode(' ', $sentences);
    }

    private static function firstPoint(string $system): string
    {
        return 1 === preg_match('/^(p\d+) /m', self::block($system, 'points'), $point) ? $point[1] : 'p1';
    }

    private static function block(string $text, string $tag): string
    {
        return 1 === preg_match('/<'.$tag.'>(.*?)<\/'.$tag.'>/s', $text, $match) ? trim($match[1]) : '';
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    private static function content(array $messages, string $role): string
    {
        foreach ($messages as $message) {
            if ($role === ($message['role'] ?? null) && is_string($message['content'] ?? null)) {
                return $message['content'];
            }
        }

        return '';
    }
}
