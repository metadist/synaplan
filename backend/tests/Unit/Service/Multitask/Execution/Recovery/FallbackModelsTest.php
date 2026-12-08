<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Recovery;

use App\AI\Health\ModelAlternatives;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\ModelConfigService;
use App\Service\Multitask\Execution\Recovery\FallbackModels;
use PHPUnit\Framework\TestCase;

final class FallbackModelsTest extends TestCase
{
    private const OWN = 31;
    private const OWN_PRICE = 2.5;

    public function testAnotherProviderComesBeforeTheOneThatStalled(): void
    {
        $models = $this->models('Google', [
            $this->model(32, 'Google'),
            $this->model(40, 'OpenAI'),
            $this->model(50, 'Anthropic'),
        ]);

        self::assertSame([40, 50], $models->after(7, 'google', null));
    }

    public function testThePersonsOwnModelIsFirstWhenAnotherModelFailed(): void
    {
        $models = $this->models('OpenAI', [
            $this->model(50, 'Anthropic'),
            $this->model(32, 'Google'),
        ]);

        self::assertSame([self::OWN, 50], $models->after(7, 'google', 32));
    }

    public function testTheModelThatFailedIsLeftOut(): void
    {
        $models = $this->models('Google', [$this->model(32, 'Google')]);

        self::assertSame([32], $models->after(7, 'google', self::OWN));
    }

    public function testTheModelThatFailedIsTriedAgainOnlyWhenNothingElseIsThere(): void
    {
        self::assertSame([self::OWN], $this->models('Google', [])->after(7, 'google', self::OWN));
    }

    public function testAProviderThatStalledIsStillUsedWhenNoOtherProviderIsThere(): void
    {
        $models = $this->models('Google', [
            $this->model(32, 'Google'),
            $this->model(33, 'Google'),
        ]);

        self::assertSame([32, 33], $models->after(7, 'google', null));
    }

    public function testAnOwnModelOfTheStalledProviderGoesLastWhenTheFailedModelIsNotKnown(): void
    {
        $models = $this->models('Google', [$this->model(40, 'OpenAI')]);

        self::assertSame([40, self::OWN], $models->after(7, 'google', null));
    }

    public function testTheOnlyModelIsTriedAgainWhenTheFailedModelIsNotKnown(): void
    {
        self::assertSame([self::OWN], $this->models('Google', [])->after(7, 'google', null));
    }

    public function testAnAnswerWithoutAFileDoesNotRuleOutAProvider(): void
    {
        $models = $this->models('Google', [
            $this->model(32, 'Google'),
            $this->model(40, 'OpenAI'),
        ]);

        self::assertSame([32, 40], $models->after(7, null, self::OWN));
    }

    public function testAModelThatCostsNoMoreComesBeforeADearerOne(): void
    {
        $models = $this->models('Google', [
            $this->model(40, 'OpenAI', 50.0),
            $this->model(50, 'Anthropic', 25.0),
            $this->model(60, 'Groq', 0.6),
            $this->model(70, 'Mistral', self::OWN_PRICE),
        ]);

        self::assertSame([60, 70], $models->after(7, 'google', null));
    }

    public function testDearerModelsGoCheapestFirst(): void
    {
        $models = $this->models('Google', [
            $this->model(40, 'OpenAI', 50.0),
            $this->model(50, 'Anthropic', 25.0),
            $this->model(60, 'Groq', 0.6),
        ]);

        self::assertSame([60, 50], $models->after(7, 'google', null));
    }

    public function testADearerModelElsewhereComesBeforeTheProviderThatStalled(): void
    {
        $models = $this->models('Google', [
            $this->model(32, 'Google', 0.4),
            $this->model(40, 'OpenAI', 50.0),
        ]);

        self::assertSame([40, 32], $models->after(7, 'google', null));
    }

    public function testADocumentWithAnImageFallsBackOnlyToModelsThatCanSee(): void
    {
        $models = $this->models('Google', [
            $this->model(32, 'Google'),
            $this->model(40, 'OpenAI', features: ['vision']),
            $this->model(50, 'Anthropic', features: ['vision']),
            $this->model(60, 'Mistral'),
        ]);

        self::assertSame([40, 50], $models->after(7, 'google', null, ['vision']));
    }

    public function testAnotherModelThatCanSeeComesBeforeOneOfTheProviderThatStalled(): void
    {
        $models = $this->models('Google', [
            $this->model(32, 'Google', features: ['vision']),
            $this->model(40, 'OpenAI', features: ['vision']),
            $this->model(60, 'Mistral'),
        ], features: ['vision']);

        self::assertSame([40, 32], $models->after(7, 'google', self::OWN, ['vision']));
    }

    public function testAnOwnModelThatCannotServeIsNotOffered(): void
    {
        $models = $this->models('Google', [$this->model(40, 'OpenAI')], ownUsable: false);

        self::assertSame([40], $models->after(7, 'anthropic', 50));
    }

    public function testNoModelMeansNoFallback(): void
    {
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn(null);
        $alternatives = $this->createMock(ModelAlternatives::class);
        $alternatives->expects(self::never())->method('usableLike');

        $models = new FallbackModels($config, $this->createStub(ModelRepository::class), $alternatives);

        self::assertSame([], $models->after(7, 'google', null));
    }

    public function testAlternativesAreAskedForThePersonAndTheChatSlot(): void
    {
        $own = $this->model(self::OWN, 'Google');
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn(self::OWN);
        $config->method('isConfiguredModelUsable')->willReturn(true);
        $repository = $this->createStub(ModelRepository::class);
        $repository->method('find')->willReturn($own);
        $alternatives = $this->createMock(ModelAlternatives::class);
        $alternatives->expects(self::once())->method('usableLike')->with($own, 7, 'CHAT')->willReturn([]);

        (new FallbackModels($config, $repository, $alternatives))->after(7, 'google', null);
    }

    /**
     * @param list<Model> $others in catalog order
     */
    /**
     * @param list<string> $features features of the person's own model
     */
    private function models(string $ownService, array $others, bool $ownUsable = true, array $features = []): FallbackModels
    {
        $config = $this->createStub(ModelConfigService::class);
        $config->method('getDefaultModel')->willReturn(self::OWN);
        $config->method('isConfiguredModelUsable')->willReturn($ownUsable);
        $repository = $this->createStub(ModelRepository::class);
        $repository->method('find')->willReturn($this->model(self::OWN, $ownService, features: $features));
        $alternatives = $this->createStub(ModelAlternatives::class);
        $alternatives->method('usableLike')->willReturn($others);

        return new FallbackModels($config, $repository, $alternatives);
    }

    /**
     * @param list<string> $features
     */
    private function model(int $id, string $service, float $priceOut = self::OWN_PRICE, array $features = []): Model
    {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getService')->willReturn($service);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('hasFeature')->willReturnCallback(
            static fn (string $feature): bool => in_array($feature, $features, true),
        );

        return $model;
    }
}
