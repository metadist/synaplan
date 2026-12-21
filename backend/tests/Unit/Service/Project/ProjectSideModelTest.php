<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Service\ModelConfigService;
use App\Service\Project\ProjectSideModel;
use PHPUnit\Framework\TestCase;

final class ProjectSideModelTest extends TestCase
{
    public function testASideCallRunsOnTheChatModelOfThePerson(): void
    {
        $asked = [];
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getDefaultModel')->willReturnCallback(
            static function (string $capability, ?int $userId = null) use (&$asked): int {
                $asked[] = [$capability, $userId];

                return 'CHAT' === $capability ? 41 : 99;
            },
        );
        $models->method('getModelName')->willReturnCallback(static fn (int $id): string => 'model-'.$id);
        $models->method('getProviderForModel')->willReturnCallback(static fn (int $id): string => 'provider-'.$id);

        $config = (new ProjectSideModel($models))->for(7);

        self::assertSame(['model' => 'model-41', 'provider' => 'provider-41', 'model_id' => 41], $config);
        self::assertSame([['CHAT', 7]], $asked, 'No other purpose is asked: not memory, not text analytics.');
    }

    public function testWithoutAChatModelThereIsNoModel(): void
    {
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getDefaultModel')->willReturn(null);

        self::assertSame(
            ['model' => null, 'provider' => null, 'model_id' => null],
            (new ProjectSideModel($models))->for(7),
        );
    }
}
