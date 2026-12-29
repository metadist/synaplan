<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Service\Context\ContextWindowSpec;
use App\Service\Context\ModelContextWindow;
use App\Service\ModelConfigService;
use App\Service\Project\ProjectSideModel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProjectSideModelTest extends TestCase
{
    public function testASideCallRunsOnTheMemoryModelOfThePerson(): void
    {
        $memory = ['model' => 'small', 'provider' => 'groq', 'model_id' => 220];
        $models = $this->createMock(ModelConfigService::class);
        $models->expects(self::once())->method('getMemoryModelConfig')->with(7)->willReturn($memory);
        $models->expects(self::never())->method('getDefaultModel');

        self::assertSame($memory, (new ProjectSideModel($models, $this->createStub(ModelContextWindow::class)))->for(7));
    }

    public function testWithoutAnyModelThereIsNoModel(): void
    {
        $none = ['model' => null, 'provider' => null, 'model_id' => null];
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getMemoryModelConfig')->willReturn($none);

        self::assertSame($none, (new ProjectSideModel($models, $this->createStub(ModelContextWindow::class)))->for(7));
    }

    #[TestWith([131072, 65536, 8000], 'a reasoning model has room to think')]
    #[TestWith([131072, 4096, 4096], 'never more than the model writes')]
    #[TestWith([8192, 8192, 2048], 'a small window keeps room for the question')]
    public function testHowLongAnAnswerMayBe(int $window, int $output, int $expected): void
    {
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getMemoryModelConfig')->willReturn(['model' => 'small', 'provider' => 'groq', 'model_id' => 220]);
        $windows = $this->createMock(ModelContextWindow::class);
        $windows->expects(self::once())->method('forModel')->with(220)->willReturn(new ContextWindowSpec(contextTokens: $window, maxOutputTokens: $output, source: 'catalog'));

        self::assertSame($expected, (new ProjectSideModel($models, $windows))->answerTokens(7));
    }
}
