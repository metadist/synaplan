<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesRequestRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessagesRequestRulesTest extends TestCase
{
    private const BASE = ['messages' => [['role' => 'user', 'content' => 'hi']], 'max_tokens' => 4096];

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refused(): iterable
    {
        yield 'no messages' => [['messages' => []], 'messages is required'];
        yield 'max_tokens missing' => [['max_tokens' => null], 'max_tokens is required'];
        yield 'max_tokens as text' => [['max_tokens' => '4096'], 'max_tokens'];
        yield 'max_tokens zero' => [['max_tokens' => 0], 'max_tokens'];
        yield 'temperature above 1' => [['temperature' => 1.5], 'temperature'];
        yield 'top_p negative' => [['top_p' => -1], 'top_p'];
        yield 'stream as the string false' => [['stream' => 'false'], 'stream'];
        yield 'thinking not an object' => [['thinking' => 'on'], 'thinking'];
        yield 'thinking budget at max_tokens' => [['thinking' => ['type' => 'enabled', 'budget_tokens' => 4096]], 'thinking.budget_tokens'];
        yield 'thinking budget below the floor' => [['thinking' => ['type' => 'enabled', 'budget_tokens' => 100]], 'thinking.budget_tokens must be'];
        yield 'thinking budget above max_tokens' => [['thinking' => ['type' => 'enabled', 'budget_tokens' => 8000]], 'thinking.budget_tokens must be less than max_tokens'];
        yield 'thinking budget as text' => [['thinking' => ['type' => 'enabled', 'budget_tokens' => '2000']], 'thinking.budget_tokens'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('refused')]
    public function testABadFieldIsNamed(array $fields, string $mentions): void
    {
        $body = $fields + self::BASE;
        if (\array_key_exists('max_tokens', $fields) && null === $fields['max_tokens']) {
            unset($body['max_tokens']);
        }

        self::assertStringContainsString($mentions, (string) MessagesRequestRules::refusal($body));
    }

    public function testAClaudeCodeShapedBodyPasses(): void
    {
        self::assertNull(MessagesRequestRules::refusal(self::BASE + [
            'stream' => true,
            'temperature' => 1,
            'thinking' => ['type' => 'enabled', 'budget_tokens' => 2048],
            'metadata' => ['user_id' => 'abc'],
            'context_management' => ['edits' => []],
        ]));
    }

    public function testInterleavedThinkingLetsTheBudgetExceedMaxTokens(): void
    {
        $body = self::BASE + ['thinking' => ['type' => 'enabled', 'budget_tokens' => 16000]];

        self::assertNotNull(MessagesRequestRules::refusal($body));
        self::assertNull(MessagesRequestRules::refusal($body, 'fine-grained-tool-streaming-2025-05-14, interleaved-thinking-2025-05-14'));
        self::assertNotNull(MessagesRequestRules::refusal(
            self::BASE + ['thinking' => ['type' => 'enabled', 'budget_tokens' => 100]],
            'interleaved-thinking-2025-05-14',
        ));
    }

    public function testAdaptiveThinkingWithoutABudgetPasses(): void
    {
        self::assertNull(MessagesRequestRules::refusal(self::BASE + ['thinking' => ['type' => 'adaptive']]));
        self::assertNull(MessagesRequestRules::refusal(self::BASE + ['thinking' => ['type' => 'disabled']]));
    }
}
