<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\AI\Exception\ProviderException;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Interface\ToolCallingChatProviderInterface;
use App\AI\Service\ProviderRegistry;
use App\AI\ToolCalling\ToolCallingCapability;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Chat\Loop\ChatLoopModels;
use PHPUnit\Framework\TestCase;

final class ChatLoopModelsTest extends TestCase
{
    public function testEveryModelOfAnAvailableProviderRunsOnTheLoop(): void
    {
        $models = $this->models();

        foreach (['Anthropic', 'OpenAI', 'Mistral', 'Ollama', 'Perplexity', 'Refuses'] as $service) {
            self::assertTrue($models->loops((new Model())->setService($service)->setProviderId('m')), $service);
        }
        self::assertFalse($models->loops((new Model())->setService('Missing')->setProviderId('m')), 'a provider without a key');
        self::assertFalse($models->loops(null));
    }

    public function testTheProvidersThatFoldTheirCallsSendToolsWithEveryModel(): void
    {
        foreach (['anthropic', 'groq', 'openai', 'google'] as $provider) {
            self::assertTrue($this->models()->sendsTools($provider, 'any-model'), $provider);
        }
    }

    public function testAnotherProviderSendsToolsOnlyForAModelItHonoursThemFor(): void
    {
        $models = $this->models();

        self::assertTrue($models->sendsTools('mistral', 'mistral-medium-latest'));
        self::assertTrue($models->sendsTools('Mistral', 'mistral-medium-latest'));
        self::assertFalse($models->sendsTools('refuses', 'some-model'), 'the provider says no for this model');
        self::assertFalse($models->sendsTools('ollama', 'llama'), 'the provider sends no tools at all');
        self::assertFalse($models->sendsTools('perplexity', 'sonar'));
        self::assertFalse($models->sendsTools('missing', 'm'));
        self::assertFalse($models->sendsTools('mistral', null));
        self::assertFalse($models->sendsTools('mistral', ''));
    }

    public function testTheStoredRowDecidesForAModelTheProviderOnlyVouchesFor(): void
    {
        self::assertFalse($this->models(['custom-model' => []])->sendsTools('mistral', 'custom-model'), 'registered without tool_use');
        self::assertTrue($this->models(['custom-model' => ['tool_use']])->sendsTools('mistral', 'custom-model'));
    }

    /**
     * @param array<string, list<string>> $stored the features of stored rows, by model name
     */
    private function models(array $stored = []): ChatLoopModels
    {
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getChatProvider')->willReturnCallback(function (string $name): ChatProviderInterface {
            if ('missing' === $name) {
                throw new ProviderException('not available', $name);
            }
            if (\in_array($name, ['ollama', 'perplexity'], true)) {
                return $this->createStub(ChatProviderInterface::class);
            }
            $chat = $this->createStub(ToolCallingChatProviderInterface::class);
            $chat->method('supportsToolCalling')->willReturn('refuses' !== $name);

            return $chat;
        });
        $rows = $this->createStub(ModelRepository::class);
        $rows->method('findChatIdByProvider')->willReturnCallback(static fn (string $provider, string $model): ?int => isset($stored[$model]) ? 9 : null);
        $rows->method('find')->willReturnCallback(static fn (): Model => (new Model())->setService('Mistral')->setProviderId('custom-model')->setJson(['features' => $stored['custom-model'] ?? []]));

        return new ChatLoopModels(new ToolCallingCapability(), $registry, $rows);
    }
}
