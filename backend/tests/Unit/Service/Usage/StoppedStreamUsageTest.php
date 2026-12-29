<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Provider\PromptCacheKey;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Model\SpeechTokenUsage;
use App\Service\Usage\PromptSoFar;
use App\Service\Usage\StoppedStreamUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The row of a stream the person stopped holds what the provider had named by
 * then (#4209). Without that it is an estimate, which holds the written
 * tokens where the prompt was written to the provider's cache (#4142).
 */
final class StoppedStreamUsageTest extends TestCase
{
    /** 16,384 bytes are the 4,096 tokens from which Gemini 4 writes a prompt. */
    private const AT_THE_GEMINI_MINIMUM = 16_384;

    public function testTheNamedInputStandsAndTheOutputComesFromTheText(): void
    {
        $named = ['prompt_tokens' => 17_418, 'completion_tokens' => 0, 'total_tokens' => 17_418, 'cached_tokens' => 13_973, 'cache_creation_tokens' => 3_441, 'cache_creation_1h_tokens' => 0];

        self::assertEquals([
            'prompt_tokens' => 17_418,
            'completion_tokens' => 370,
            'total_tokens' => 17_788,
            'cached_tokens' => 13_973,
            'cache_creation_tokens' => 3_441,
            'cache_creation_1h_tokens' => 0,
            SpeechTokenUsage::ESTIMATED_KEY => true,
        ], StoppedStreamUsage::named($named, str_repeat('a', 1_480)));
    }

    public function testOutputTheProviderHadNamedWinsOverTheText(): void
    {
        $usage = StoppedStreamUsage::named(['prompt_tokens' => 11_681, 'completion_tokens' => 1_198, 'total_tokens' => 12_879, 'cached_tokens' => 9_624], 'Two.');

        self::assertSame([1_198, 12_879, 9_624, true], [$usage['completion_tokens'], $usage['total_tokens'], $usage['cached_tokens'], $usage[SpeechTokenUsage::ESTIMATED_KEY]]);
    }

    public function testNothingIsNamedBeforeTheProviderCountedThePrompt(): void
    {
        self::assertSame([], StoppedStreamUsage::named([], 'Here is'));
        self::assertSame([], StoppedStreamUsage::named(['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cached_tokens' => 0], 'Here is'));
    }

    /** Measured: the step before sent 9,072 tokens, and the finished step after it read 9,029 of its 9,108 from the cache. */
    public function testAStepOfARunRepeatsWhatTheProviderCountedForTheStepBefore(): void
    {
        // An incognito run sends no key; OpenAI caches without one.
        $step = $this->call('OpenAI', 'gpt-6-luna');

        self::assertSame([
            'prompt_tokens' => 9_152,
            'completion_tokens' => 660,
            'total_tokens' => 9_812,
            'cached_tokens' => 9_072,
            'cache_creation_tokens' => 0,
            SpeechTokenUsage::ESTIMATED_KEY => true,
        ], StoppedStreamUsage::of($step, str_repeat('p', 43_552), '', str_repeat('a', 2_640), PromptSoFar::since(9_072, 320)));
    }

    /** Stopped before Claude named its input: the step before was read, what joined it was written. */
    public function testAClaudeStepReadsWhatTheStepBeforeSentAndWritesTheRest(): void
    {
        $step = $this->call('anthropic', 'claude-haiku-5-5', [PromptCacheKey::OPTION => 'chat-15'], [['role' => 'tool', 'content' => 'The page.']]);

        $usage = StoppedStreamUsage::of($step, str_repeat('p', 60_000), '', '', PromptSoFar::since(14_824, 320));

        self::assertSame([14_904, 14_824, 80], [$usage['prompt_tokens'], $usage['cached_tokens'], $usage['cache_creation_tokens']]);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('stepsWithoutAKnownCacheRead')]
    public function testNothingCountsAsReadWhereThatIsNotKnown(string $provider, string $model, array $options, int $repeated): void
    {
        $usage = StoppedStreamUsage::of($this->call($provider, $model, $options), '', '', 'Two.', PromptSoFar::since($repeated, 40));

        self::assertSame([$repeated + 10, 1, 0], [$usage['prompt_tokens'], $usage['completion_tokens'], $usage['cached_tokens']]);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, int}>
     */
    public static function stepsWithoutAKnownCacheRead(): iterable
    {
        yield 'a prompt too short for the cache' => ['openai', 'gpt-6-luna', [PromptCacheKey::OPTION => 'chat-15'], 1_023];
        yield 'a Claude call without a key, which sets no breakpoint' => ['anthropic', 'claude-haiku-5-5', [], 9_072];
        yield 'a provider without a rule' => ['mistral', 'mistral-large-latest', [PromptCacheKey::OPTION => 'chat-15'], 9_072];
    }

    public function testNothingIsKnownWithoutACallBeforeOrAfterThePromptShrank(): void
    {
        self::assertNull(PromptSoFar::since(0, 320));
        self::assertNull(PromptSoFar::since(9_072, -1));
    }

    public function testAGemini4PromptAtTheMinimumIsWrittenWhole(): void
    {
        $usage = StoppedStreamUsage::of($this->call('google', 'gemini-4-carbon'), str_repeat('p', self::AT_THE_GEMINI_MINIMUM), '', '');

        self::assertSame([
            'prompt_tokens' => 4_096,
            'completion_tokens' => 0,
            'total_tokens' => 4_096,
            'cache_creation_tokens' => 4_096,
            SpeechTokenUsage::ESTIMATED_KEY => true,
        ], $usage);
    }

    public function testTheTextThatStreamedIsTheCompletionAndIsNotWritten(): void
    {
        $usage = StoppedStreamUsage::of($this->call('Google', 'gemini-4-neon'), str_repeat('p', 40_000), '', str_repeat('a', 10_000));

        // 50,000 bytes are 12,500 tokens, four fifths of them the prompt.
        self::assertSame(10_000, $usage['prompt_tokens']);
        self::assertSame(2_500, $usage['completion_tokens']);
        self::assertSame(12_500, $usage['total_tokens']);
        self::assertSame(10_000, $usage['cache_creation_tokens']);
    }

    public function testAGemini4PromptBelowTheMinimumHasNoUsageOfItsOwn(): void
    {
        self::assertSame([], StoppedStreamUsage::of($this->call('google', 'gemini-4-carbon'), str_repeat('p', self::AT_THE_GEMINI_MINIMUM - 4), '', 'text'));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function providersWithoutARule(): iterable
    {
        yield 'Gemini 3 writes for free' => ['google', 'gemini-3.8-flash'];
        yield 'OpenAI reports its writes itself' => ['openai', 'gpt-6.2-sol'];
        yield 'a provider without a cache' => ['deepseek', 'deepseek-chat'];
    }

    #[DataProvider('providersWithoutARule')]
    public function testAProviderWithoutARuleIsEstimatedFromTheBytesAsBefore(string $provider, string $model): void
    {
        $call = $this->call($provider, $model, [PromptCacheKey::OPTION => 'chat:15'], [
            ['role' => 'system', 'content' => 'rules'],
            ['role' => 'user', 'content' => 'plan the week'],
        ]);

        self::assertSame([], StoppedStreamUsage::of($call, str_repeat('p', 40_000), str_repeat('p', 30_000), 'Here is'));
    }

    public function testClaudeWritesTheThreadBeforeTheCurrentMessage(): void
    {
        $call = $this->call('anthropic', 'claude-sonnet-5', [PromptCacheKey::OPTION => 'chat:15'], [
            ['role' => 'system', 'content' => 'rules'],
            ['role' => 'user', 'content' => 'an earlier question'],
            ['role' => 'assistant', 'content' => 'an earlier answer'],
            ['role' => 'user', 'content' => 'plan the week'],
        ]);

        $usage = StoppedStreamUsage::of($call, str_repeat('p', 40_000), str_repeat('p', 30_000), str_repeat('a', 10_000));

        self::assertSame(10_000, $usage['prompt_tokens']);
        self::assertSame(2_500, $usage['completion_tokens']);
        self::assertSame(7_500, $usage['cache_creation_tokens'], 'three quarters of the prompt came before the last message');
        self::assertTrue($usage[SpeechTokenUsage::ESTIMATED_KEY]);
    }

    public function testClaudeWritesTheWholeRequestWhenItDeclaresTools(): void
    {
        $call = $this->call('Anthropic', 'claude-sonnet-5', [
            PromptCacheKey::OPTION => 'chat:15',
            'tools' => [['type' => 'function', 'function' => ['name' => 'search_files', 'parameters' => ['type' => 'object']]]],
        ]);

        $usage = StoppedStreamUsage::of($call, str_repeat('p', 40_000), str_repeat('p', 30_000), '');

        self::assertSame(10_000, $usage['prompt_tokens']);
        self::assertSame(10_000, $usage['cache_creation_tokens']);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function toolResults(): iterable
    {
        yield 'a tool message' => [['role' => 'tool', 'tool_call_id' => 'c1', 'content' => 'three files']];
        yield 'a tool result block' => [['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'c1', 'content' => 'three files']]]];
    }

    /** @param array<string, mixed> $last */
    #[DataProvider('toolResults')]
    public function testClaudeWritesTheWholeRequestWhenItEndsInAToolResult(array $last): void
    {
        $call = $this->call('anthropic', 'claude-sonnet-5', [PromptCacheKey::OPTION => 'chat:15'], [
            ['role' => 'user', 'content' => 'find my files'],
            $last,
        ]);

        $usage = StoppedStreamUsage::of($call, str_repeat('p', 40_000), str_repeat('p', 30_000), '');

        self::assertSame(10_000, $usage['cache_creation_tokens']);
    }

    /**
     * A model that refuses a forced tool keeps the tools next to a schema,
     * and the request ends in a breakpoint. Which model does is the
     * provider's knowledge, so the row takes the dearer reading.
     */
    public function testToolsNextToASchemaStillCountAsALoop(): void
    {
        $options = AiCallOptions::fromArray([
            PromptCacheKey::OPTION => 'chat:15',
            'tools' => [['type' => 'function', 'function' => ['name' => 'search_files', 'parameters' => ['type' => 'object']]]],
            'structured_output' => new StructuredOutputSchema('plan', ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]),
        ], stream: true);
        $call = new AiCall(AiCapability::ChatStream, 'anthropic', 'claude-sonnet-5', new AiCallContext(userId: 3, source: AiCallSource::ChatStream), AiCallPayload::chat([
            ['role' => 'user', 'content' => 'an earlier question'],
            ['role' => 'user', 'content' => 'plan the week'],
        ]), $options);

        $usage = StoppedStreamUsage::of($call, str_repeat('p', 40_000), str_repeat('p', 30_000), '');

        self::assertSame(10_000, $usage['cache_creation_tokens']);
    }

    public function testClaudeWritesNothingWithoutACacheKey(): void
    {
        $call = $this->call('anthropic', 'claude-sonnet-5', ['tools' => [['type' => 'function', 'function' => ['name' => 'search_files']]]]);

        self::assertSame([], StoppedStreamUsage::of($call, str_repeat('p', 40_000), str_repeat('p', 30_000), 'Here is'));
    }

    public function testClaudeWritesNothingWhenTheRequestIsOneMessage(): void
    {
        $call = $this->call('anthropic', 'claude-sonnet-5', [PromptCacheKey::OPTION => 'chat:15']);

        self::assertSame([], StoppedStreamUsage::of($call, str_repeat('p', 40_000), '', 'Here is'));
    }

    public function testTheWrittenTokensNeverPassThePrompt(): void
    {
        $call = $this->call('anthropic', 'claude-sonnet-5', [PromptCacheKey::OPTION => 'chat:15']);

        // A thread measured longer than the prompt it is part of.
        $usage = StoppedStreamUsage::of($call, str_repeat('p', 40_000), str_repeat('p', 90_000), '');

        self::assertSame(10_000, $usage['cache_creation_tokens']);
    }

    public function testAnEmptyPromptHasNoUsageOfItsOwn(): void
    {
        self::assertSame([], StoppedStreamUsage::of($this->call('google', 'gemini-4-carbon'), '', '', str_repeat('a', 40_000)));
        self::assertSame([], StoppedStreamUsage::of($this->call('google', 'gemini-4-carbon'), '', '', ''));
    }

    /**
     * @param array<string, mixed>       $options
     * @param list<array<string, mixed>> $messages
     */
    private function call(string $provider, string $model, array $options = [], array $messages = [['role' => 'user', 'content' => 'plan the week']]): AiCall
    {
        return new AiCall(
            capability: AiCapability::ChatStream,
            provider: $provider,
            model: $model,
            context: new AiCallContext(userId: 3, source: AiCallSource::ChatStream),
            payload: AiCallPayload::chat($messages),
            options: AiCallOptions::fromArray($options, stream: true),
        );
    }
}
