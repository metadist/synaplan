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
 * account reaches. A model with a class above the seat is refused when
 * the prompt is saved; a model without a class is stored, because what
 * the prompt is used for decides whether it is reached.
 */
final class PromptModelSeatTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;

    private const BASIC = 1;
    private const REGULAR = 2;
    private const FRONTIER = 3;
    private const EMBEDDING = 4;
    private const PICTURES = 5;

    /** @return iterable<string, array{int, int, bool}> */
    public static function saves(): iterable
    {
        yield 'EDU stores a basic model' => [self::EDU, self::BASIC, true];
        yield 'EDU does not store a regular model' => [self::EDU, self::REGULAR, false];
        yield 'EDU does not store a frontier model' => [self::EDU, self::FRONTIER, false];
        yield 'EDU stores a picture model, which has no class' => [self::EDU, self::PICTURES, true];
        yield 'CORE stores a regular model' => [self::CORE, self::REGULAR, true];
        yield 'CORE does not store a frontier model' => [self::CORE, self::FRONTIER, false];
        yield 'a plan without a limit stores a frontier model' => [self::PRO, self::FRONTIER, true];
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

        foreach ([self::BASIC, self::REGULAR, self::FRONTIER, self::PICTURES] as $modelId) {
            $validator->assertMetadataAllowed($this->account(self::EDU), ['aiModel' => $modelId]);
        }
        $this->addToAssertionCount(4);
    }

    public function testAValidatorBuiltWithoutTheGuardChecksAsBefore(): void
    {
        $validator = new PromptModelEligibilityValidator($this->catalog(), $this->createStub(EmbeddingModelChangeGuard::class));

        $validator->assertMetadataAllowed($this->account(self::EDU), ['aiModel' => self::FRONTIER]);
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
            self::BASIC => self::modelRow('small-model', 0.5),
            self::REGULAR => self::modelRow('middle-model', 5.0),
            self::FRONTIER => self::modelRow('big-model', 25.0),
            self::EMBEDDING => self::modelRow('embedding-model', 60.0, 'vectorize'),
            self::PICTURES => self::modelRow('picture-model', 60.0, 'text2pic', 'perpic'),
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
