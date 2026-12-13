<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Widget;

use App\AI\Exception\ModelNotConfiguredException;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\ModelConfigService;
use App\Service\Widget\WidgetStepModel;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\TestCase;

/**
 * The model a step of a widget owner runs on, when the prompt of the step
 * stores a model id of its own: the setup interview and the chat summary.
 *
 * The seat of the owner is asked when the id is saved and again when the
 * step runs, so an id that was stored before the account changed its plan
 * is not used.
 */
final class WidgetStepModelTest extends TestCase
{
    use SeatModelDoubles;

    private const OWNER = 7;
    private const FRONTIER = 30;
    private const BASIC = 10;
    private const ANALYSIS_DEFAULT = 11;
    private const INSTALL_DEFAULT = 31;

    public function testAStoredModelTheSeatDoesNotReachIsPassedOverForTheModelTheOwnerWouldGet(): void
    {
        $step = new WidgetStepModel($this->models(), $this->seatRefusing(self::FRONTIER));

        self::assertSame(self::ANALYSIS_DEFAULT, $step->resolve(self::OWNER, self::FRONTIER, 'widget setup')['model_id']);
        self::assertSame(self::BASIC, $step->resolve(self::OWNER, self::BASIC, 'widget setup')['model_id'], 'a stored model the seat reaches runs the step');
        self::assertFalse($step->reaches(self::OWNER, self::FRONTIER));
        self::assertTrue($step->reaches(self::OWNER, self::BASIC));
    }

    public function testTheLastCandidateIsAskedAboutToo(): void
    {
        // The owner has no default of their own; the default of the installation is above the seat.
        $models = $this->models(analysis: null, chat: null);
        $step = new WidgetStepModel($models, $this->seatRefusing(self::FRONTIER, self::INSTALL_DEFAULT));

        $this->expectException(ModelNotConfiguredException::class);
        $this->expectExceptionMessage('No AI model configured for chat summary. Please configure a default CHAT model in settings.');

        $step->resolve(self::OWNER, self::FRONTIER, 'chat summary');
    }

    public function testWithoutTheSeatQuestionEveryCandidateIsTakenAsBefore(): void
    {
        $step = new WidgetStepModel($this->models());

        self::assertSame(['provider' => 'test', 'model' => 'model-30', 'model_id' => self::FRONTIER], $step->resolve(self::OWNER, self::FRONTIER, 'widget setup'));
        self::assertSame(self::ANALYSIS_DEFAULT, $step->resolve(self::OWNER, null, 'widget setup')['model_id']);
        self::assertTrue($step->reaches(self::OWNER, self::FRONTIER));
        self::assertSame(self::FRONTIER, $step->storable(self::OWNER, self::FRONTIER));
    }

    public function testTheModelASaveNamesIsReadAsBefore(): void
    {
        $step = new WidgetStepModel($this->models());

        self::assertSame(-1, $step->storable(self::OWNER, null), 'no model named');
        self::assertSame(12, $step->storable(self::OWNER, '12'));
        self::assertSame(0, $step->storable(self::OWNER, 'no number'));
        self::assertSame(-1, $step->storable(self::OWNER, -1));
    }

    public function testASaveThatNamesAModelTheSeatDoesNotReachIsRefused(): void
    {
        $rows = $this->createStub(ModelRepository::class);
        $rows->method('find')->willReturnCallback(static fn (mixed $id): ?Model => match ($id) {
            self::FRONTIER => self::modelRow('frontier-one', 25.0),
            self::BASIC => self::modelRow('basic-one', 0.5),
            default => null,
        });
        $guardOf = fn (array $stored): ModelAllowListGuard => new ModelAllowListGuard(
            $this->createStub(GroupPolicyService::class),
            $this->createStub(ModelConfigService::class),
            $this->seatModelPolicy(stored: $stored, levels: [self::OWNER => 'EDU']),
            $rows,
        );
        $step = new WidgetStepModel($this->models(), null, $guardOf([]));

        self::assertSame(self::BASIC, $step->storable(self::OWNER, self::BASIC));
        self::assertSame(-1, $step->storable(self::OWNER, null));
        // While the rule is off the same save stores the model.
        $off = new WidgetStepModel($this->models(), null, $guardOf([BillingSetting::SEAT_MODEL_RULES->value => 'false']));
        self::assertSame(self::FRONTIER, $off->storable(self::OWNER, self::FRONTIER));

        try {
            $step->storable(self::OWNER, self::FRONTIER);
            self::fail('Expected ModelNotInPlanException.');
        } catch (ModelNotInPlanException $e) {
            self::assertSame('The model `frontier-one` is not included in your plan. It is available on PRO.', $e->getMessage());
        }
    }

    private function seatRefusing(int ...$refused): GroupPolicyService
    {
        $seat = $this->createStub(GroupPolicyService::class);
        $seat->method('seatReaches')->willReturnCallback(
            static fn (?int $userId, int $modelId, ?string $capability = null): bool => !in_array($modelId, $refused, true) && 'CHAT' === $capability
        );

        return $seat;
    }

    private function models(?int $analysis = self::ANALYSIS_DEFAULT, ?int $chat = self::BASIC): ModelConfigService
    {
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getSummaryModelConfig')->willReturn(['provider' => 'test', 'model' => 'x', 'model_id' => $analysis]);
        $models->method('getDefaultModel')->willReturnCallback(
            static fn (string $capability, ?int $userId = null): ?int => self::OWNER === $userId ? $chat : self::INSTALL_DEFAULT
        );
        $models->method('getProviderForModel')->willReturn('test');
        $models->method('getModelName')->willReturnCallback(static fn (int $id): string => 'model-'.$id);

        return $models;
    }
}
