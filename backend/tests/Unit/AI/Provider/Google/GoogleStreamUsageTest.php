<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Google;

use App\AI\Provider\Google\GoogleStreamUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one rule a Gemini stream is counted by (#4147, item 7).
 */
final class GoogleStreamUsageTest extends TestCase
{
    use RecordedGeminiStreams;

    /**
     * Google names its own sum with every chunk: `totalTokenCount`. Wherever
     * a recorded stream ends, input plus output is that sum.
     */
    #[DataProvider('recordedStreamsCutAfterEachChunk')]
    public function testARecordedStreamCountsWhatGoogleCounted(string $name, int $chunks): void
    {
        $usage = new GoogleStreamUsage();
        $read = \array_slice(self::recorded($name)['chunks'], 0, $chunks);
        foreach ($read as $chunk) {
            $usage->read($chunk['usageMetadata']);
        }
        $last = $read[$chunks - 1]['usageMetadata'];

        self::assertSame($last['promptTokenCount'], $usage->promptTokens());
        self::assertSame($last['totalTokenCount'] - $last['promptTokenCount'], $usage->completionTokens());
        self::assertSame($last['totalTokenCount'], $usage->counts()['total_tokens']);
    }

    /** The recorded streams hold what the rule is for: chunks of thinking that name no candidates. */
    public function testTheRecordedStreamsThinkForSeveralChunksBeforeTheyAnswer(): void
    {
        foreach (self::RECORDED_STREAMS as $name) {
            $thinking = array_filter(
                self::recorded($name)['chunks'],
                static fn (array $chunk): bool => !\array_key_exists('candidatesTokenCount', $chunk['usageMetadata']),
            );

            self::assertGreaterThan(1, \count($thinking), $name);
        }
    }

    public function testThinkingIsARunningTotalAndIsNotAddedUp(): void
    {
        $usage = new GoogleStreamUsage();
        $usage->read(['promptTokenCount' => 67, 'thoughtsTokenCount' => 240]);
        $usage->read(['promptTokenCount' => 67, 'thoughtsTokenCount' => 734]);

        self::assertSame(734, $usage->completionTokens());
    }

    public function testACountAChunkLeavesOutStaysWhatItWas(): void
    {
        $usage = new GoogleStreamUsage();
        $usage->read(['promptTokenCount' => 10, 'candidatesTokenCount' => 4, 'thoughtsTokenCount' => 5, 'cachedContentTokenCount' => 2]);

        $usage->read(['candidatesTokenCount' => 6]);
        self::assertSame([10, 11, 2], [$usage->promptTokens(), $usage->completionTokens(), $usage->cachedTokens()]);

        $usage->read(['thoughtsTokenCount' => 7]);
        self::assertSame([10, 13, 2], [$usage->promptTokens(), $usage->completionTokens(), $usage->cachedTokens()]);

        $usage->read([]);
        self::assertSame([10, 13, 2], [$usage->promptTokens(), $usage->completionTokens(), $usage->cachedTokens()]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function chunksWithoutUsage(): iterable
    {
        yield 'none' => [null];
        yield 'text' => ['12'];
        yield 'a number' => [12];
    }

    #[DataProvider('chunksWithoutUsage')]
    public function testAChunkWithoutUsageLeavesEveryCount(mixed $usageMetadata): void
    {
        $usage = new GoogleStreamUsage();
        $usage->read(['promptTokenCount' => 10, 'candidatesTokenCount' => 4, 'cachedContentTokenCount' => 2]);

        $usage->read($usageMetadata);

        self::assertSame([10, 4, 2], [$usage->promptTokens(), $usage->completionTokens(), $usage->cachedTokens()]);
    }

    public function testAStreamThatNamedNothingCountsNothing(): void
    {
        self::assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cached_tokens' => 0, 'cache_creation_tokens' => 0],
            (new GoogleStreamUsage())->counts('gemini-4-neon'),
        );
    }

    /** The counts have the shape of an answer that was not streamed, written tokens included. */
    public function testTheCountsNameWhatGemini4WroteToItsCache(): void
    {
        $usage = new GoogleStreamUsage();
        $usage->read(['promptTokenCount' => 9_000, 'cachedContentTokenCount' => 5_000, 'thoughtsTokenCount' => 80]);
        $usage->read(['promptTokenCount' => 9_000, 'cachedContentTokenCount' => 5_000, 'candidatesTokenCount' => 20, 'thoughtsTokenCount' => 90]);

        self::assertSame(
            ['prompt_tokens' => 9_000, 'completion_tokens' => 110, 'total_tokens' => 9_110, 'cached_tokens' => 5_000, 'cache_creation_tokens' => 4_000],
            $usage->counts('gemini-4-neon'),
        );
        self::assertSame(0, $usage->counts('gemini-3.5-flash')['cache_creation_tokens']);
    }
}
