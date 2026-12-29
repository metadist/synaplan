<?php

namespace App\Tests\AI\Contract;

use App\AI\Interface\ChatProviderInterface;
use App\AI\Interface\ToolCallingChatProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Abstract Contract Test für ChatProviderInterface.
 *
 * Alle Provider-Implementierungen müssen diese Tests bestehen.
 */
abstract class ChatProviderContractTest extends TestCase
{
    /**
     * Zu testender Provider (von Subklasse implementiert).
     */
    abstract protected function getProvider(): ChatProviderInterface;

    /**
     * Test: chat returns array with content and usage.
     */
    public function testChatReturnsArrayWithContentAndUsage(): void
    {
        $provider = $this->getProvider();

        $result = $provider->chat(
            [['role' => 'user', 'content' => 'Hello, how are you?']],
            ['model' => 'test-model']
        );

        $this->assertArrayHasKey('content', $result);
        $this->assertArrayHasKey('usage', $result);
        $this->assertIsString($result['content']);
        $this->assertNotEmpty($result['content']);
    }

    /**
     * Test: Provider Metadata.
     */
    public function testProviderMetadata(): void
    {
        $provider = $this->getProvider();

        // getName
        $name = $provider->getName();
        $this->assertIsString($name);
        $this->assertNotEmpty($name);

        // getCapabilities
        $capabilities = $provider->getCapabilities();
        $this->assertIsArray($capabilities);
        $this->assertContains('chat', $capabilities);

        // getDefaultModels
        $models = $provider->getDefaultModels();
        $this->assertIsArray($models);
        $this->assertArrayHasKey('chat', $models);

        // isAvailable
        $available = $provider->isAvailable();
        $this->assertIsBool($available);

        // getStatus
        $status = $provider->getStatus();
        $this->assertIsArray($status);
        $this->assertArrayHasKey('healthy', $status);
    }

    /**
     * Test: Streaming callback is invoked.
     */
    public function testChatStreamInvokesCallback(): void
    {
        $provider = $this->getProvider();
        $chunks = [];

        $provider->chatStream(
            [['role' => 'user', 'content' => 'Count to 3']],
            function ($chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
            ['model' => 'test-model']
        );

        $this->assertNotEmpty($chunks);
        $this->assertIsArray($chunks);
    }

    /**
     * Tools are additive. Non-tool providers must ignore the option and still
     * answer with text. Tool-calling providers must not throw.
     */
    public function testToolsOptionIsIgnoredGracefullyByNonToolProviders(): void
    {
        $provider = $this->getProvider();
        $result = $provider->chat(
            [['role' => 'user', 'content' => 'Hello, how are you?']],
            [
                'model' => 'test-model',
                'tools' => [[
                    'type' => 'function',
                    'function' => [
                        'name' => 'noop',
                        'description' => 'do nothing',
                        'parameters' => ['type' => 'object', 'properties' => []],
                    ],
                ]],
            ]
        );

        $this->assertArrayHasKey('content', $result);
        $this->assertIsString($result['content']);
        if (!$provider instanceof ToolCallingChatProviderInterface) {
            $this->assertArrayNotHasKey('tool_calls', $result);
            $this->assertNotEmpty($result['content']);
        }
    }
}
