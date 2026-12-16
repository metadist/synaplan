<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Model;

use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Embedding\EmbeddingModelChangeGuard;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\Model\PromptModelEligibilityValidator;
use App\Service\ModelConfigService;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The model a person stores with a task prompt is one the seat of the
 * account reaches. A chat model of a plan above the seat is refused when
 * the prompt is saved; a chat model of a service that is not a frontier
 * service is stored for every seat, and so is a model without a plan (a
 * picture or an embedding model), because what the prompt is used for
 * decides whether it is reached.
 */
final class PromptModelSeatTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;

    private const EDU_ROW = 1;
    private const CORE_ROW = 2;
    private const PRO_ROW = 3;
    private const EMBEDDING = 4;
    private const PICTURES = 5;
    private const OPEN_ROW = 6;
    private const NO_PLAN_ROW = 7;

    /** @return iterable<string, array{int, int, bool}> */
    public static function saves(): iterable
    {
        yield 'EDU stores an EDU model' => [self::EDU, self::EDU_ROW, true];
        yield 'EDU does not store a CORE model' => [self::EDU, self::CORE_ROW, false];
        yield 'EDU does not store a PRO model' => [self::EDU, self::PRO_ROW, false];
        yield 'EDU stores a chat model of a service that is not a frontier service' => [self::EDU, self::OPEN_ROW, true];
        yield 'EDU stores a picture model, which has no plan' => [self::EDU, self::PICTURES, true];
        yield 'CORE stores a CORE model' => [self::CORE, self::CORE_ROW, true];
        yield 'CORE does not store a PRO model' => [self::CORE, self::PRO_ROW, false];
        yield 'PRO stores a PRO model' => [self::PRO, self::PRO_ROW, true];
        yield 'PRO does not store a model no seat is offered' => [self::PRO, self::NO_PLAN_ROW, false];
    }

    #[DataProvider('saves')]
    public function testAModelAboveTheSeatIsRefusedWhenThePromptIsSaved(int $userId, int $modelId, bool $stored): void
    {
        $validator = $this->validator();

        try {
            $validator->assertMetadataAllowed($this->account($userId), ['aiModel' => $modelId]);
            self::assertTrue($stored, 'the model was accepted');
        } catch (ModelNotInPlanException $refused) {
            self::assertFalse($stored, $refused->getMessage());
            self::assertSame('model_not_in_plan', $refused->errorCode());
            self::assertStringContainsString('is not included in your plan', $refused->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function whereTheRuleDoesNotAct(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true];
        yield 'no Stripe billing' => [[], false];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('whereTheRuleDoesNotAct')]
    public function testWhileTheRuleDoesNotActAnEduAccountStoresAnyModel(array $stored, bool $billing): void
    {
        $validator = $this->validator($stored, $billing);

        foreach ([self::EDU_ROW, self::CORE_ROW, self::PRO_ROW, self::NO_PLAN_ROW, self::PICTURES] as $modelId) {
            $validator->assertMetadataAllowed($this->account(self::EDU), ['aiModel' => $modelId]);
        }
        $this->addToAssertionCount(5);
    }

    public function testAValidatorBuiltWithoutTheGuardChecksAsBefore(): void
    {
        $validator = new PromptModelEligibilityValidator($this->catalog(), $this->createStub(EmbeddingModelChangeGuard::class));

        $validator->assertMetadataAllowed($this->account(self::EDU), ['aiModel' => self::PRO_ROW]);
        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, string> $stored the stored settings of the seat rule
     */
    private function validator(array $stored = [], bool $billing = true): PromptModelEligibilityValidator
    {
        $catalog = $this->catalog();

        return new PromptModelEligibilityValidator($catalog, $this->createStub(EmbeddingModelChangeGuard::class), new ModelAllowListGuard(
            $this->createStub(GroupPolicyService::class),
            $this->createStub(ModelConfigService::class),
            $this->seatModelPolicy(stored: $stored, billing: $billing, levels: [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO']),
            $catalog,
        ));
    }

    private function catalog(): ModelRepository
    {
        $rows = [
            self::EDU_ROW => self::modelRow(self::EDU_MODEL),
            self::CORE_ROW => self::modelRow(self::CORE_MODEL),
            self::PRO_ROW => self::modelRow(self::PRO_MODEL),
            self::EMBEDDING => self::modelRow('embedding-model', 'vectorize'),
            self::PICTURES => self::modelRow('picture-model', 'text2pic'),
            self::OPEN_ROW => self::modelRow('open-chat', 'chat', self::OPEN_SERVICE),
            self::NO_PLAN_ROW => self::modelRow(self::NO_PLAN_MODEL),
        ];
        $catalog = $this->createStub(ModelRepository::class);
        $catalog->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $rows[(int) $id] ?? null);

        return $catalog;
    }

    private function account(int $id): User
    {
        $user = (new User())->setUserLevel([self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO'][$id]);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }
}
