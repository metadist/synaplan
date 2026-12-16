<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Model;

use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Embedding\VectorizeModelChangePolicy;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Iam\Policy\ModelAllowListGuard;
use App\Service\Model\ModelDefaultsService;
use App\Service\ModelConfigService;
use App\Tests\Support\SeatModelDoubles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * "Apply the recommended models" stores the recommended model of each
 * capability as a setting of the person. For an account on a seat (EDU,
 * CORE or PRO) the answer names the model each capability will answer
 * with, which is what the page shows next. Any other account reads back
 * what was stored, as before.
 */
final class ModelDefaultsResetSeatTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const PRO = 9;
    private const TEAM = 10;

    /** What the reset stored: capability → the recommended model. */
    private const STORED = ['CHAT' => 30, 'SORT' => 31, 'PIC2TEXT' => 32, 'TEXT2PIC' => 33];

    /** What answers for the account on a seat: its own chat model, no picture reader at all, the stored picture model. */
    private const ANSWERS = ['CHAT' => 10, 'SORT' => 10, 'PIC2TEXT' => null, 'TEXT2PIC' => 33];

    /** @return iterable<string, array{int}> */
    public static function seats(): iterable
    {
        yield 'EDU' => [self::EDU];
        yield 'PRO, which does not reach a model no seat is offered' => [self::PRO];
    }

    #[DataProvider('seats')]
    public function testTheAnswerNamesTheModelEachCapabilityWillAnswerWithForASeat(int $userId): void
    {
        $models = $this->modelConfig();
        $models->method('getDefaultModel')->willReturnCallback(static fn (string $capability): ?int => self::ANSWERS[$capability]);

        $answer = $this->service($models)->resetToRecommended($userId);

        self::assertSame(['CHAT' => 10, 'SORT' => 10, 'TEXT2PIC' => 33], $answer['defaults'], 'a capability without a usable model in the seat is left out');
        self::assertSame('Applied 4 recommended default(s) (removed 1 previous override(s))', $answer['message']);
    }

    /** @return iterable<string, array{array<string, string>, bool, int}> */
    public static function whereTheRuleDoesNotAct(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true, self::EDU];
        yield 'no Stripe billing' => [[], false, self::EDU];
        yield 'a plan without a limit' => [[], true, self::TEAM];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('whereTheRuleDoesNotAct')]
    public function testWhereTheRuleDoesNotActTheAnswerIsWhatWasStoredAndNoDefaultIsResolved(array $stored, bool $billing, int $userId): void
    {
        $models = $this->modelConfig();
        $models->expects(self::never())->method('getDefaultModel');

        self::assertSame(self::STORED, $this->service($models, $stored, $billing)->resetToRecommended($userId)['defaults']);
    }

    /** A model config that stores the recommended models once; the test says what it resolves. */
    private function modelConfig(): MockObject
    {
        $models = $this->createMock(ModelConfigService::class);
        $models->expects(self::once())->method('resetUserDefaults')->willReturn(['removed' => 1, 'written' => 4, 'defaults' => self::STORED]);

        return $models;
    }

    /**
     * @param array<string, string> $stored the stored settings of the seat rule
     */
    private function service(MockObject $models, array $stored = [], bool $billing = true): ModelDefaultsService
    {
        self::assertInstanceOf(ModelConfigService::class, $models);

        return new ModelDefaultsService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ConfigRepository::class),
            $this->createStub(ModelRepository::class),
            $models,
            $this->createStub(IamConfig::class),
            $this->createStub(VectorizeModelChangePolicy::class),
            modelGuard: new ModelAllowListGuard(
                $this->createStub(GroupPolicyService::class),
                $this->createStub(ModelConfigService::class),
                $this->seatModelPolicy(stored: $stored, billing: $billing, levels: [self::EDU => 'EDU', self::PRO => 'PRO', self::TEAM => 'TEAM']),
            ),
        );
    }
}
