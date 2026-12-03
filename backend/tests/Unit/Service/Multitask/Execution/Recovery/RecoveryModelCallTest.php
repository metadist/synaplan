<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Recovery;

use App\AI\Service\AiFacade;
use App\Entity\Prompt;
use App\Repository\PromptRepository;
use App\Repository\UserRepository;
use App\Service\Exception\StreamCancelledException;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\Recovery\RecoveryModelCall;
use App\Service\RateLimitService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RecoveryModelCallTest extends TestCase
{
    public function testTheFirstConfiguredPurposeAnswersWithTheCatalogPrompt(): void
    {
        $models = $this->createMock(ModelConfigService::class);
        $models->method('getConfiguredDefaultModel')->willReturnCallback(static fn (string $purpose): ?int => 'PLAN' === $purpose ? 76 : null);
        $models->method('isConfiguredModelUsable')->willReturn(true);
        $models->expects(self::never())->method('getDefaultModel');
        $models->expects(self::once())->method('getProviderForModel')->with(76)->willReturn('groq');
        $models->expects(self::once())->method('getModelName')->with(76)->willReturn('openai/gpt-oss-120b');
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::once())->method('chat')->willReturnCallback(static function (array $messages, ?int $userId, array $options): array {
            self::assertStringContainsString('You correct the arguments', $messages[0]['content']);
            self::assertSame('{"x":1}', $messages[1]['content']);
            self::assertSame(['provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'temperature' => 0, 'max_tokens' => 300, 'disable_thinking' => true], $options);

            return ['content' => "```json\n{\"arguments\":{\"query\":\"x\"}}\n```"];
        });

        $answer = $this->call($ai, $models)->json('tools:mcp_argument_repair', ['TOOLS', 'PLAN', 'SORT'], '{"x":1}', 7, 300);

        self::assertSame(['arguments' => ['query' => 'x']], $answer);
    }

    public function testAnUnusableBindingIsPassedOverAndTheEmergencyPickComesLast(): void
    {
        $models = $this->createMock(ModelConfigService::class);
        $models->method('getConfiguredDefaultModel')->willReturnCallback(static fn (string $purpose): ?int => match ($purpose) {
            'TOOLS' => 12,
            'PLAN' => 76,
            default => null,
        });
        $models->method('isConfiguredModelUsable')->willReturnCallback(static fn (int $modelId): bool => 76 === $modelId);
        $models->expects(self::never())->method('getDefaultModel');
        $models->expects(self::once())->method('getProviderForModel')->with(76)->willReturn('groq');
        $models->method('getModelName')->willReturn('openai/gpt-oss-120b');
        $ai = $this->createStub(AiFacade::class);
        $ai->method('chat')->willReturn(['content' => '{"give_up": true}']);
        self::assertSame(['give_up' => true], $this->call($ai, $models)->json('tools:mcp_argument_repair', ['TOOLS', 'PLAN', 'SORT'], '{}', 7, 100));

        $unbound = $this->createMock(ModelConfigService::class);
        $unbound->method('getConfiguredDefaultModel')->willReturn(null);
        $unbound->expects(self::once())->method('getDefaultModel')->with('TOOLS', 7)->willReturn(249);
        $unbound->expects(self::once())->method('getProviderForModel')->with(249)->willReturn('anthropic');
        $unbound->method('getModelName')->willReturn('claude-sonnet-5');
        self::assertSame(['give_up' => true], $this->call($ai, $unbound)->json('tools:mcp_argument_repair', ['TOOLS', 'PLAN', 'SORT'], '{}', 7, 100));
    }

    public function testTheDatabaseRowOfTheTopicWinsOverTheCatalog(): void
    {
        $row = $this->createMock(Prompt::class);
        $row->method('getPrompt')->willReturn('Edited instructions.');
        $prompts = $this->createMock(PromptRepository::class);
        $prompts->expects(self::once())->method('findByTopic')->with('tools:mcp_argument_repair', 0)->willReturn($row);
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::once())->method('chat')->willReturnCallback(static function (array $messages): array {
            self::assertSame('Edited instructions.', $messages[0]['content']);

            return ['content' => '{"give_up": true}'];
        });

        self::assertSame(['give_up' => true], $this->call($ai, $this->models(), $prompts)->json('tools:mcp_argument_repair', ['TOOLS'], '{}', 7, 100));
    }

    public function testNoModelNoPromptOrAListIsNoAnswer(): void
    {
        $ai = $this->createMock(AiFacade::class);
        $ai->expects(self::never())->method('chat');
        $none = $this->createMock(ModelConfigService::class);
        $none->method('getConfiguredDefaultModel')->willReturn(null);
        $none->method('getDefaultModel')->willReturn(null);
        self::assertSame([], $this->call($ai, $none)->json('tools:mcp_argument_repair', ['TOOLS'], '{}', 7, 100));
        self::assertSame([], $this->call($ai, $this->models())->json('tools:no_such_prompt', ['TOOLS'], '{}', 7, 100));

        $list = $this->createMock(AiFacade::class);
        $list->method('chat')->willReturn(['content' => '[1, 2]']);
        self::assertSame([], $this->call($list, $this->models())->json('tools:mcp_argument_repair', ['TOOLS'], '{}', 7, 100));
    }

    public function testAProviderFailureIsNoAnswerButStopEndsTheTurn(): void
    {
        $failed = $this->createMock(AiFacade::class);
        $failed->method('chat')->willThrowException(new \RuntimeException('provider down'));
        self::assertSame([], $this->call($failed, $this->models())->json('tools:mcp_argument_repair', ['TOOLS'], '{}', 7, 100));

        $stopped = $this->createMock(AiFacade::class);
        $stopped->method('chat')->willThrowException(new StreamCancelledException('stopped'));
        $this->expectException(StreamCancelledException::class);
        $this->call($stopped, $this->models())->json('tools:mcp_argument_repair', ['TOOLS'], '{}', 7, 100);
    }

    private function models(): ModelConfigService
    {
        $models = $this->createMock(ModelConfigService::class);
        $models->method('getConfiguredDefaultModel')->willReturn(249);
        $models->method('isConfiguredModelUsable')->willReturn(true);
        $models->method('getProviderForModel')->willReturn('anthropic');
        $models->method('getModelName')->willReturn('claude-sonnet-5');

        return $models;
    }

    private function call(AiFacade $ai, ModelConfigService $models, ?PromptRepository $prompts = null): RecoveryModelCall
    {
        return new RecoveryModelCall(
            $ai,
            $prompts ?? $this->createMock(PromptRepository::class),
            $models,
            $this->createMock(UserRepository::class),
            $this->createMock(RateLimitService::class),
            new NullLogger(),
        );
    }
}
