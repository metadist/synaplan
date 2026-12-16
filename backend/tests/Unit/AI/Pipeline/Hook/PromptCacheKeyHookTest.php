<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Pipeline\Hook;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Pipeline\Hook\PromptCacheKeyHook;
use App\AI\Provider\PromptCacheKey;
use PHPUnit\Framework\TestCase;

/**
 * The provider receives a stable opaque key, never the chat id.
 */
final class PromptCacheKeyHookTest extends TestCase
{
    private const SECRET = 'test-secret-not-real';

    public function testAReadableKeyLeavesAsAnOpaqueOne(): void
    {
        $sent = (new PromptCacheKeyHook(self::SECRET))->before($this->call([PromptCacheKey::OPTION => 'chat-42', 'temperature' => 0.1]));

        $key = PromptCacheKey::from($sent->options->providerOptions);
        self::assertNotNull($key);
        self::assertTrue(PromptCacheKey::isOpaque($key));
        self::assertStringNotContainsString('chat', $key);
        self::assertSame(PromptCacheKey::opaque('chat-42', self::SECRET), $key);
        self::assertSame(0.1, $sent->options->providerOptions['temperature'], 'every other option stays');
    }

    public function testEveryCallOfOneChatGetsTheSameValueAndEachStepItsOwn(): void
    {
        $hook = new PromptCacheKeyHook(self::SECRET);
        $key = fn (string $plain): ?string => PromptCacheKey::from($hook->before($this->call([PromptCacheKey::OPTION => $plain]))->options->providerOptions);

        self::assertSame($key('chat-42'), $key('chat-42'));
        self::assertNotSame($key('chat-42'), $key('chat-43'));
        self::assertNotSame($key('chat-42'), $key('chat-42-plan'));
        self::assertNotSame($key('chat-42-sort'), $key('chat-42-plan'));
    }

    public function testTheValueDependsOnTheInstallationSecret(): void
    {
        self::assertNotSame(PromptCacheKey::opaque('chat-42', 'one-fake-secret'), PromptCacheKey::opaque('chat-42', 'another-fake-secret'));
    }

    public function testACallWithoutAKeyIsLeftAlone(): void
    {
        $call = $this->call(['temperature' => 0.1]);

        self::assertSame($call, (new PromptCacheKeyHook(self::SECRET))->before($call));
    }

    public function testAnOpaqueKeyIsNotHashedTwice(): void
    {
        $opaque = PromptCacheKey::opaque('chat-42', self::SECRET);
        $call = $this->call([PromptCacheKey::OPTION => $opaque]);

        self::assertSame($call, (new PromptCacheKeyHook(self::SECRET))->before($call));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function call(array $options): AiCall
    {
        return new AiCall(
            capability: AiCapability::Chat,
            provider: 'openai',
            model: 'gpt-test',
            context: new AiCallContext(userId: 7, source: AiCallSource::ChatWeb),
            payload: AiCallPayload::chat([['role' => 'user', 'content' => 'Hello']]),
            options: AiCallOptions::fromArray($options),
        );
    }
}
