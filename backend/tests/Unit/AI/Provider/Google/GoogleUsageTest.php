<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Google;

use App\AI\Provider\Google\GoogleUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoogleUsageTest extends TestCase
{
    public function testThinkingTokensAreBilledAsOutputAndCacheStaysSeparate(): void
    {
        $usage = GoogleUsage::fromMetadata([
            'promptTokenCount' => 1000,
            'candidatesTokenCount' => 20,
            'thoughtsTokenCount' => 80,
            'cachedContentTokenCount' => 200,
        ]);

        self::assertSame(1000, $usage['prompt_tokens']);
        self::assertSame(100, $usage['completion_tokens']);
        self::assertSame(1100, $usage['total_tokens']);
        self::assertSame(200, $usage['cached_tokens']);
        self::assertSame(0, $usage['cache_creation_tokens']);
    }

    /** @return iterable<string, array{0: string, 1: int, 2: int, 3: int}> */
    public static function promptsOfAGemini4Model(): iterable
    {
        yield 'at the minimum, nothing read: all of it is written' => ['gemini-4-neon', 4096, 0, 4096];
        yield 'one token below the minimum: not cached' => ['gemini-4-neon', 4095, 0, 0];
        yield 'partly read: the rest is written' => ['gemini-4-carbon', 10_000, 6_000, 4_000];
        yield 'all of it read' => ['gemini-4-hydrogen', 10_000, 10_000, 0];
        yield 'more read than the prompt holds' => ['gemini-4-neon', 5_000, 6_000, 0];
        yield 'the retired id that Google serves as Carbon' => ['gemini-4-argon', 5_000, 1_000, 4_000];
        yield 'the id as a resource name' => ['models/gemini-4-neon', 5_000, 0, 5_000];
    }

    #[DataProvider('promptsOfAGemini4Model')]
    public function testAGemini4RequestWritesWhatItDidNotRead(string $model, int $prompt, int $cached, int $written): void
    {
        $usage = GoogleUsage::fromMetadata(['promptTokenCount' => $prompt, 'candidatesTokenCount' => 1, 'cachedContentTokenCount' => $cached], $model);

        self::assertSame($written, $usage['cache_creation_tokens']);
        self::assertSame($prompt, $usage['prompt_tokens'], 'Written tokens are part of the prompt, not added to it.');
        self::assertSame($cached, $usage['cached_tokens']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function modelsWhoseWritesAreFree(): iterable
    {
        yield 'Gemini 3.8 Flash' => ['gemini-3.8-flash'];
        yield 'Gemini 2.5 Pro' => ['gemini-2.5-pro'];
        yield 'a variant that is not a public Gemini 4 id' => ['gemini-4-neon-preview'];
        yield 'no model named' => [''];
    }

    #[DataProvider('modelsWhoseWritesAreFree')]
    public function testOnlyGemini4CountsWrittenTokens(string $model): void
    {
        $usage = GoogleUsage::fromMetadata(['promptTokenCount' => 50_000, 'candidatesTokenCount' => 1, 'cachedContentTokenCount' => 10_000], $model);

        self::assertSame(0, $usage['cache_creation_tokens']);
    }

    public function testAChunkWithoutUsageKeepsTheRunningTotals(): void
    {
        self::assertSame(
            [10, 4, 2],
            GoogleUsage::running(null, 10, 4, 2),
        );
    }

    public function testThoughtsWithoutAFreshCandidateCountAddToThePreviousOutput(): void
    {
        self::assertSame(
            [10, 9, 2],
            GoogleUsage::running(['thoughtsTokenCount' => 5], 10, 4, 2),
        );
    }
}
