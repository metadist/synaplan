<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\AI\Exception\ProviderException;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Provider\PromptCacheKey;
use App\AI\Stream\StreamTextCapture;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Exception\StreamCancelledException;
use App\Service\RateLimitService;
use App\Service\Usage\AiChatUsageMeter;
use App\Service\Usage\PromptSoFar;
use App\Service\Usage\RecordedUsage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AiChatUsageMeterTest extends TestCase
{
    public function testACallerThatMetersIsLeftAlone(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');

        $meter = $this->meter($limits, $this->createStub(UserRepository::class), $this->createStub(ModelRepository::class));

        $this->assertNull($meter->record(4, ['provider' => 'anthropic', 'model' => 'claude-fable-5-1'], [], [
            AiChatUsageMeter::CALLER_METERS => true,
        ]));
    }

    public function testAChatWithNoUserIsNotARow(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $meter = new AiChatUsageMeter(
            $limits,
            $this->createStub(UserRepository::class),
            $this->createStub(ModelRepository::class),
            $logger,
        );

        $this->assertNull($meter->record(null, ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'], [], []));
    }

    public function testProviderTokensAreWrittenAgainstTheCatalogRow(): void
    {
        $user = $this->createStub(User::class);
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->once())->method('find')->with(7)->willReturn($user);

        $models = $this->createMock(ModelRepository::class);
        $models->expects($this->once())->method('findChatIdByProvider')->with('anthropic', 'claude-fable-5-1')->willReturn(338);

        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->with(
            $user,
            AiChatUsageMeter::ACTION,
            $this->callback(static function (array $metadata): bool {
                return 338 === $metadata['model_id']
                    && 'claude-fable-5-1' === $metadata['model']
                    && 120 === ($metadata['usage']['prompt_tokens'] ?? null)
                    && 40 === ($metadata['usage']['completion_tokens'] ?? null);
            }),
        )->willReturn(new RecordedUsage('0.010000', '0.009000', 120, 40, 160));

        $meter = $this->meter($limits, $users, $models);
        $recorded = $meter->record(7, [
            'provider' => 'anthropic',
            'model' => 'claude-fable-5-1',
            'content' => 'done',
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 40, 'total_tokens' => 160],
        ], [['role' => 'user', 'content' => 'hello']], []);

        $this->assertNotNull($recorded);
        $this->assertSame('0.010000', $recorded->chargedCost);
    }

    public function testAttributionIsOnTheRowAndOffTheProviderOptions(): void
    {
        $options = [
            'model' => 'claude-fable-5-1',
            AiChatUsageMeter::USAGE_SOURCE => 'whatsapp',
            AiChatUsageMeter::USAGE_CHAT_ID => '15',
            AiChatUsageMeter::USAGE_AGENT_ID => 4,
            AiChatUsageMeter::USAGE_AGENT_VERSION_ID => 8,
            AiChatUsageMeter::CALLER_METERS => true,
        ];
        $context = AiChatUsageMeter::claim($options);
        $this->assertSame(['model' => 'claude-fable-5-1'], $options);
        $this->assertTrue($context[AiChatUsageMeter::CALLER_METERS]);

        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');
        $meter = $this->meter($limits, $this->createStub(UserRepository::class), $this->createStub(ModelRepository::class));
        $this->assertNull($meter->record(7, ['provider' => 'anthropic', 'model' => 'claude-fable-5-1'], [], $options, $context));

        unset($context[AiChatUsageMeter::CALLER_METERS]);
        $user = $this->createStub(User::class);
        $users = $this->createMock(UserRepository::class);
        $users->expects($this->once())->method('find')->with(7)->willReturn($user);
        $models = $this->createMock(ModelRepository::class);
        $models->expects($this->never())->method('findChatIdByProvider');
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->with(
            $user,
            AiChatUsageMeter::ACTION,
            $this->callback(static function (array $metadata): bool {
                return 'whatsapp' === $metadata['source']
                    && 15 === $metadata['chat_id']
                    && 4 === $metadata['agentId']
                    && 8 === $metadata['agentVersionId']
                    && 338 === $metadata['model_id'];
            }),
        )->willReturn(new RecordedUsage('0.010000', '0.009000', 1, 1, 2, false));

        $recorded = $this->meter($limits, $users, $models)->record(7, [
            'provider' => 'anthropic',
            'model' => 'claude-fable-5-1',
            'content' => 'done',
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ], [], ['model_id' => 338], $context);

        $this->assertNotNull($recorded);
        $this->assertFalse($recorded->priceKnown);
    }

    public function testMissingProviderTokensFallThroughToTheText(): void
    {
        $user = $this->createStub(User::class);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $models = $this->createStub(ModelRepository::class);
        $models->method('findChatIdByProvider')->willReturn(249);

        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->with(
            $user,
            AiChatUsageMeter::ACTION,
            $this->callback(static function (array $metadata): bool {
                return [] === $metadata['usage']
                    && 'plan the week' === $metadata['input_text']
                    && 'here is the plan' === $metadata['response_text'];
            }),
        )->willReturn(new RecordedUsage('0.000100', '0.000090', 4, 4, 8));

        $meter = $this->meter($limits, $users, $models);
        $meter->record(3, [
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-5',
            'content' => 'here is the plan',
            'usage' => [],
        ], [['role' => 'user', 'content' => 'plan the week']], []);
    }

    public function testAStoppedStreamIsWrittenAtTheModelIdItWasCalledWith(): void
    {
        $user = $this->createStub(User::class);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $models = $this->createMock(ModelRepository::class);
        $models->expects($this->never())->method('findChatIdByProvider');

        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->with(
            $user,
            AiChatUsageMeter::ACTION,
            $this->callback(static function (array $metadata): bool {
                return 465 === $metadata['model_id']
                    && [] === $metadata['usage']
                    && 'cancelled' === $metadata['status']
                    && 15 === $metadata['chat_id']
                    && str_starts_with($metadata['input_text'], "system rules\n\n---\n\nplan the week\n")
                    && str_contains($metadata['input_text'], '"name":"search_files"')
                    && 'Here is' === $metadata['response_text'];
            }),
        )->willReturn(new RecordedUsage('0.000100', '0.000090', 4, 2, 6));

        $streamed = StreamTextCapture::wrap(static function (): void {});
        $streamed->hearing($streamed)('Here is');

        $stop = new StreamCancelledException('Stream cancelled by user');
        $recorded = $this->meter($limits, $users, $models)->recordStopped(
            $stop,
            $this->streamCall(['model_id' => 465, 'tools' => [
                ['type' => 'function', 'function' => ['name' => 'search_files', 'parameters' => ['type' => 'object']]],
            ]]),
            $streamed,
            ['chat_id' => 15],
        );

        $this->assertNotNull($recorded);
        $this->assertSame($recorded, $stop->carriedBill(), 'whoever stopped the call learns what it cost');
    }

    public function testAStoppedGemini4StreamHoldsItsPromptAsWrittenToTheCache(): void
    {
        $usage = $this->usageOfAStoppedStream('google', 'gemini-4-carbon', [], [
            // 16,384 bytes: the 4,096 tokens from which Gemini 4 writes a prompt.
            ['role' => 'user', 'content' => str_repeat('p', 16_384)],
        ], '');

        $this->assertSame(4_096, $usage['prompt_tokens']);
        $this->assertSame(4_096, $usage['cache_creation_tokens']);
        $this->assertTrue($usage['estimated']);
    }

    /** A step of a run that repeats its prompt says so with the call; the provider never sees it. */
    public function testAStoppedStepOfARunIsBilledFromWhatTheStepBeforeSent(): void
    {
        $options = [PromptCacheKey::OPTION => 'chat-15', AiChatUsageMeter::PROMPT_SO_FAR => PromptSoFar::since(9_072, 320)];
        $context = AiChatUsageMeter::claim($options);
        self::assertSame([PromptCacheKey::OPTION => 'chat-15'], $options);

        $usage = $this->usageOfAStoppedStream('openai', 'gpt-6-luna', $options, [['role' => 'user', 'content' => str_repeat('p', 43_552)]], 'Two.', context: $context);

        self::assertSame([9_152, 1, 9_072], [$usage['prompt_tokens'], $usage['completion_tokens'], $usage['cached_tokens']]);
    }

    public function testAStoppedClaudeStreamHoldsTheThreadBeforeTheCurrentMessageAsWritten(): void
    {
        $usage = $this->usageOfAStoppedStream('anthropic', 'claude-sonnet-5', [PromptCacheKey::OPTION => 'chat:15'], [
            ['role' => 'system', 'content' => str_repeat('s', 9_999)],
            ['role' => 'user', 'content' => str_repeat('e', 9_999)],
            ['role' => 'assistant', 'content' => str_repeat('r', 10_000)],
            ['role' => 'user', 'content' => str_repeat('n', 9_999)],
        ], str_repeat('a', 10_000));

        // 40,000 bytes of prompt with the line breaks between its messages, 10,000 of answer.
        $this->assertSame(10_000, $usage['prompt_tokens']);
        $this->assertSame(2_500, $usage['completion_tokens']);
        // The system prompt, the earlier question and its answer, with their line breaks: 30,000 of the 40,000 bytes.
        $this->assertSame(7_500, $usage['cache_creation_tokens']);
    }

    /**
     * Two messages of one role in a row reach Claude as one message. The
     * current turn is both of them, so only what came before both is
     * written.
     */
    public function testMessagesOfOneRoleInARowAreOneTurnOfAStoppedClaudeStream(): void
    {
        $usage = $this->usageOfAStoppedStream('anthropic', 'claude-sonnet-5', [PromptCacheKey::OPTION => 'chat:15'], [
            ['role' => 'system', 'content' => str_repeat('s', 9_999)],
            ['role' => 'user', 'content' => str_repeat('e', 20_000)],
            ['role' => 'user', 'content' => str_repeat('n', 9_999)],
        ], str_repeat('a', 10_000));

        $this->assertSame(10_000, $usage['prompt_tokens']);
        // The system prompt alone: 9,999 of the 40,000 bytes.
        $this->assertSame(2_499, $usage['cache_creation_tokens']);

        // Without anything before the turn nothing is written, and the row is estimated from its bytes as before.
        $this->assertSame([], $this->usageOfAStoppedStream('anthropic', 'claude-sonnet-5', [PromptCacheKey::OPTION => 'chat:15'], [
            ['role' => 'user', 'content' => str_repeat('e', 20_000)],
            ['role' => 'user', 'content' => str_repeat('n', 9_999)],
        ], str_repeat('a', 10_000)));
    }

    public function testTheCountsAStopCarriesWinOverTheEstimate(): void
    {
        $call = [[PromptCacheKey::OPTION => 'chat:15'], [
            ['role' => 'system', 'content' => str_repeat('s', 9_999)],
            ['role' => 'user', 'content' => str_repeat('n', 9_999)],
        ], str_repeat('a', 400)];
        $named = $this->usageOfAStoppedStream('anthropic', 'claude-opus-5-6', ...$call, carried: [
            'prompt_tokens' => 17_418, 'completion_tokens' => 0, 'total_tokens' => 17_418, 'cached_tokens' => 13_973, 'cache_creation_tokens' => 3_441,
        ]);
        $this->assertSame([17_418, 100, 17_518], [$named['prompt_tokens'], $named['completion_tokens'], $named['total_tokens']]);
        $this->assertSame([13_973, 3_441, true], [$named['cached_tokens'], $named['cache_creation_tokens'], $named['estimated']]);

        // Stopped before `message_start`: every count is still zero, and the row is the estimate.
        $unnamed = $this->usageOfAStoppedStream('anthropic', 'claude-opus-5-6', ...$call, carried: ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cached_tokens' => 0]);
        $this->assertSame($this->usageOfAStoppedStream('anthropic', 'claude-opus-5-6', ...$call), $unnamed);
        $this->assertSame(5_000, $unnamed['prompt_tokens']);
    }

    public function testAStoppedClaudeStreamThatDeclaresToolsHoldsTheWholePromptAsWritten(): void
    {
        $usage = $this->usageOfAStoppedStream('anthropic', 'claude-sonnet-5', [
            PromptCacheKey::OPTION => 'chat:15',
            'tools' => [['type' => 'function', 'function' => ['name' => 'search_files', 'parameters' => ['type' => 'object']]]],
        ], [
            ['role' => 'user', 'content' => str_repeat('e', 20_000)],
            ['role' => 'user', 'content' => str_repeat('n', 20_000)],
        ], '');

        // The tool definitions are part of the prompt and of what was written.
        $this->assertGreaterThan(10_000, $usage['prompt_tokens']);
        $this->assertSame($usage['prompt_tokens'], $usage['cache_creation_tokens']);
    }

    public function testAFailingWriteDoesNotTurnTheStopIntoAnError(): void
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willThrowException(new \RuntimeException('connection lost'));
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');

        $this->assertNull($this->meter($limits, $users, $this->createStub(ModelRepository::class))->recordStopped(
            new StreamCancelledException('Stream cancelled by user'),
            $this->streamCall([]),
            StreamTextCapture::wrap(static function (): void {}),
            [],
        ));
    }

    public function testAProviderFailureIsNotBilledAsAStop(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');

        $meter = $this->meter($limits, $this->createStub(UserRepository::class), $this->createStub(ModelRepository::class));

        $this->assertNull($meter->recordStopped(
            new ProviderException('upstream 500', 'deepseek'),
            $this->streamCall([]),
            StreamTextCapture::wrap(static function (): void {}),
            [],
        ));
    }

    /**
     * The usage a stopped stream hands to the row.
     *
     * @param array<string, mixed>       $options
     * @param list<array<string, mixed>> $messages
     * @param array<string, int>         $carried  what the provider had named by then
     *
     * @return array<string, mixed>
     */
    private function usageOfAStoppedStream(string $provider, string $model, array $options, array $messages, string $answer, array $carried = [], array $context = []): array
    {
        $stop = new StreamCancelledException('Stream cancelled by user');
        $stop->carryUsage($carried);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->createStub(User::class));
        $handed = null;
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->willReturnCallback(static function (User $user, string $action, array $metadata) use (&$handed): RecordedUsage {
            $handed = $metadata;

            return new RecordedUsage('0.000100', '0.000090', 4, 2, 6);
        });

        $streamed = StreamTextCapture::wrap(static function (): void {});
        if ('' !== $answer) {
            $streamed->hearing($streamed)($answer);
        }

        $this->meter($limits, $users, $this->createStub(ModelRepository::class))->recordStopped(
            $stop,
            new AiCall(
                capability: AiCapability::ChatStream,
                provider: $provider,
                model: $model,
                context: new AiCallContext(userId: 3, source: AiCallSource::ChatStream),
                payload: AiCallPayload::chat($messages),
                options: AiCallOptions::fromArray(['model_id' => 465] + $options, stream: true),
            ),
            $streamed,
            $context,
        );

        $this->assertIsArray($handed);
        $this->assertSame('cancelled', $handed['status']);
        $this->assertSame($answer, $handed['response_text']);

        return $handed['usage'];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function streamCall(array $options): AiCall
    {
        return new AiCall(
            capability: AiCapability::ChatStream,
            provider: 'deepseek',
            model: 'deepseek-chat',
            context: new AiCallContext(userId: 3, source: AiCallSource::ChatStream),
            payload: AiCallPayload::chat([
                ['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => "system rules\n\n---\n\nplan the week"],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AAAA']],
                ]],
            ]),
            options: AiCallOptions::fromArray($options, stream: true),
        );
    }

    private function meter(RateLimitService $limits, UserRepository $users, ModelRepository $models): AiChatUsageMeter
    {
        return new AiChatUsageMeter($limits, $users, $models, $this->createStub(LoggerInterface::class));
    }
}
