<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PlanFrontierModels;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\TestCase;

/**
 * The frontier models each plan includes, as the plans answer names them
 * ({@see PlanFrontierModels}): the chat models of the frontier services a
 * person can pick, this installation can run and the level reaches, most
 * capable first. The models of an open service are in every plan, so no
 * plan names them.
 *
 * The lab is the frontier service of these rows: `edu-model` is for EDU,
 * `core-model` for CORE, `offered-to-none` for no plan, and every other lab
 * model for PRO only. The catalog orders its rows by output price, highest
 * first, so the rows here carry one.
 */
final class PlanFrontierModelsTest extends TestCase
{
    use SeatModelDoubles;

    public function testWhileTheRuleDoesNotActAPlanNamesNoModels(): void
    {
        $models = $this->createMock(ModelRepository::class);
        $models->expects(self::never())->method('findActiveByTag');
        $off = new PlanFrontierModels($this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false']), $models, $this->readiness());
        $notBilling = new PlanFrontierModels($this->seatModelPolicy(billing: false), $models, $this->readiness());

        foreach (['EDU', 'CORE', 'PRO', 'TEAM'] as $level) {
            self::assertNull($off->namesFor($level), $level);
            self::assertNull($notBilling->namesFor($level), $level);
        }
    }

    public function testEachSeatNamesTheFrontierModelsItReachesDearestFamilyFirst(): void
    {
        $plans = $this->planFrontierModels(self::labRows());

        self::assertSame(['Seat rule edu-model'], $plans->namesFor('EDU'));
        self::assertSame(['Seat rule core-model', 'Seat rule edu-model'], $plans->namesFor('CORE'));
        self::assertSame(
            ['Seat rule pro-model', 'Seat rule house-model', 'Seat rule core-model', 'Seat rule edu-model'],
            $plans->namesFor('PRO'),
            'a model of a frontier service the setting does not name is in PRO',
        );
        self::assertSame(['Seat rule core-model', 'Seat rule edu-model'], $plans->namesFor('core'), 'a level in any case');
    }

    public function testNoSeatNamesAModelOfAnOpenServiceOrAModelOfferedToNoPlan(): void
    {
        $plans = $this->planFrontierModels(self::labRows());

        foreach (['EDU', 'CORE', 'PRO'] as $seat) {
            self::assertNotContains('Seat rule open-model', $plans->namesFor($seat), $seat.': every plan has it, so it tells no plan apart');
            self::assertNotContains('Seat rule offered-to-none', $plans->namesFor($seat), $seat);
        }
    }

    public function testALevelThatIsNoSeatNamesEveryFrontierModelIncludingTheOnesOfferedToNoPlan(): void
    {
        $plans = $this->planFrontierModels(self::labRows());
        $every = ['Seat rule offered-to-none', 'Seat rule pro-model', 'Seat rule house-model', 'Seat rule core-model', 'Seat rule edu-model'];

        self::assertSame($every, $plans->namesFor('TEAM'));
        self::assertSame($every, $plans->namesFor('BUSINESS'));
        self::assertNotContains('Seat rule open-model', $plans->namesFor('TEAM'));
    }

    public function testModelsOfTheSameOutputPriceComeInTheOrderOfTheirNames(): void
    {
        $plans = $this->planFrontierModels([
            self::modelRow('pro-b')->setName('Beta'),
            self::modelRow('pro-c')->setName('Gamma'),
            self::modelRow('pro-a')->setName('Alpha'),
            self::modelRow('pro-top', priceOut: 2.0)->setName('Zeta'),
        ]);

        self::assertSame(['Zeta', 'Alpha', 'Beta', 'Gamma'], $plans->namesFor('PRO'));
    }

    public function testTheNewestVersionOfAFamilyComesFirstAndItsOlderVersionsAfterEveryFamily(): void
    {
        $plans = $this->planFrontierModels([
            self::modelRow('fable-5', priceOut: 50.0)->setName('Claude Fable 5'),
            self::modelRow('fable-5-2', priceOut: 40.0)->setName('Claude Fable 5.2'),
            self::modelRow('fable-5-1', priceOut: 50.0)->setName('Claude Fable 5.1'),
            self::modelRow('astra-6-3', priceOut: 40.0)->setName('GPT-6.3 Astra'),
            self::modelRow('astra-6', priceOut: 50.0)->setName('GPT-6 Astra'),
            self::modelRow('opus-4-8', priceOut: 25.0)->setName('Claude Opus 4.8'),
            self::modelRow('opus-5-5', priceOut: 20.0)->setName('Claude Opus 5.5'),
            self::modelRow('flash-3-10', priceOut: 3.0)->setName('Gemini 3.10 Flash'),
            self::modelRow('flash-3-9', priceOut: 3.0)->setName('Gemini 3.9 Flash'),
        ]);

        self::assertSame([
            'Claude Fable 5.2',
            'GPT-6.3 Astra',
            'Claude Opus 5.5',
            'Gemini 3.10 Flash',
            'Claude Fable 5.1',
            'Claude Fable 5',
            'GPT-6 Astra',
            'Claude Opus 4.8',
            'Gemini 3.9 Flash',
        ], $plans->namesFor('PRO'), 'families by their dearest row, the newest version by natural order, 3.10 after 3.9');
    }

    public function testASeatThatDoesNotReachTheNewestVersionLeadsWithTheNewestItReaches(): void
    {
        $plans = $this->planFrontierModels([
            self::modelRow('sonnet-5-5', priceOut: 10.0)->setName('Claude Sonnet 5.5'),
            self::modelRow(self::CORE_MODEL, priceOut: 10.0)->setName('Claude Sonnet 5'),
            self::modelRow(self::EDU_MODEL, priceOut: 0.5)->setName('Claude Haiku 5.5'),
        ]);

        self::assertSame(['Claude Sonnet 5', 'Claude Haiku 5.5'], $plans->namesFor('CORE'));
        self::assertSame(['Claude Sonnet 5.5', 'Claude Haiku 5.5', 'Claude Sonnet 5'], $plans->namesFor('PRO'));
    }

    public function testOnlyAModelAPersonCanPickIsNamed(): void
    {
        $plans = $this->planFrontierModels([
            self::modelRow(self::EDU_MODEL),
            self::modelRow('hidden-edu-model')->setSelectable(0),
        ]);

        self::assertSame(['Seat rule edu-model'], $plans->namesFor('PRO'));
    }

    public function testAFrontierModelThisInstallationCannotRunIsNamedInNoPlan(): void
    {
        $plans = $this->planFrontierModels(self::labRows(), unavailable: [self::CORE_MODEL, 'house-model']);

        self::assertSame(['Seat rule edu-model'], $plans->namesFor('CORE'), 'its provider is not configured here, so no plan offers it');
        self::assertSame(['Seat rule pro-model', 'Seat rule edu-model'], $plans->namesFor('PRO'));
        self::assertSame(['Seat rule offered-to-none', 'Seat rule pro-model', 'Seat rule edu-model'], $plans->namesFor('TEAM'));
    }

    public function testAFrontierServiceNoProviderAnswersForIsNamedInNoPlan(): void
    {
        // The installation has no provider called `house`. Its rows still say they run, as
        // the readiness check says of any service it does not know.
        $plans = $this->planFrontierModels(self::labRows(), providers: [self::LAB, self::OPEN_SERVICE]);

        self::assertNotContains('Seat rule house-model', $plans->namesFor('PRO'));
        self::assertNotContains('Seat rule house-model', $plans->namesFor('TEAM'));
        self::assertContains('Seat rule pro-model', $plans->namesFor('PRO'));
    }

    public function testAFrontierServiceWhoseProviderIsNotSetUpIsNamedInNoPlan(): void
    {
        $readiness = $this->createStub(ChatReadinessService::class);
        $readiness->method('providerAvailability')->willReturn([self::LAB => true, 'house' => false]);
        $readiness->method('modelAvailability')->willReturn(['available' => true, 'reason' => null]);
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTag')->willReturn(self::labRows());

        $plans = new PlanFrontierModels($this->seatModelPolicy(), $models, $readiness);

        self::assertNotContains('Seat rule house-model', $plans->namesFor('PRO'));
        self::assertContains('Seat rule pro-model', $plans->namesFor('PRO'));
    }

    public function testAPulledOllamaModelIsNamedWhileTheDefaultOllamaModelIsNotPulled(): void
    {
        // Ollama is marked unavailable because its default chat model is not pulled;
        // the check of each model still finds the one that is.
        $readiness = $this->createStub(ChatReadinessService::class);
        $readiness->method('providerAvailability')->willReturn([self::LAB => true, 'ollama' => false]);
        $readiness->method('modelAvailability')->willReturnCallback(
            static fn (string $service, string $providerId): array => 'gpt-oss:120b' === $providerId
                ? ['available' => true, 'reason' => null]
                : ['available' => false, 'reason' => 'not_pulled']
        );
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTag')->willReturn([
            self::modelRow('gpt-oss:120b', service: 'Ollama'),
            self::modelRow('llama-default', service: 'Ollama'),
        ]);
        $policy = $this->seatModelPolicy(stored: [BillingSetting::FRONTIER_SERVICES->value => self::LAB.',ollama']);

        $plans = new PlanFrontierModels($policy, $models, $readiness);

        self::assertSame(['Seat rule gpt-oss:120b'], $plans->namesFor('PRO'));
    }

    public function testAModelWithTwoChatRowsIsNamedOnce(): void
    {
        $plans = $this->planFrontierModels([
            self::modelRow(self::PRO_MODEL, priceOut: 25.0)->setName('Twin'),
            self::modelRow('pro-model-routed', priceOut: 20.0)->setName('Twin'),
            self::modelRow(self::CORE_MODEL, priceOut: 5.0),
        ]);

        self::assertSame(['Twin', 'Seat rule core-model'], $plans->namesFor('PRO'));
    }

    public function testTheChatRowsAreReadOnceUntilReset(): void
    {
        $models = $this->createMock(ModelRepository::class);
        $models->expects(self::exactly(2))
            ->method('findActiveByTag')
            ->with('chat')
            ->willReturnOnConsecutiveCalls(
                [self::modelRow(self::EDU_MODEL)],
                [self::modelRow(self::EDU_MODEL), self::modelRow(self::CORE_MODEL, priceOut: 5.0)],
            );
        $readiness = $this->createMock(ChatReadinessService::class);
        // The providers are asked once each time the rows are read.
        $readiness->expects(self::exactly(2))->method('providerAvailability')->willReturn([self::LAB => true]);
        $readiness->method('modelAvailability')->willReturn(['available' => true, 'reason' => null]);
        $plans = new PlanFrontierModels($this->seatModelPolicy(), $models, $readiness);

        // One plans answer asks for every plan.
        self::assertSame(['Seat rule edu-model'], $plans->namesFor('EDU'));
        self::assertSame(['Seat rule edu-model'], $plans->namesFor('CORE'));
        self::assertSame(['Seat rule edu-model'], $plans->namesFor('PRO'));
        // The container does this between two requests.
        $plans->reset();
        self::assertSame(['Seat rule core-model', 'Seat rule edu-model'], $plans->namesFor('CORE'), 'a row added since is read at the next request');
    }

    /**
     * Chat rows of the lab, of the other frontier service and of an open
     * service.
     *
     * @return list<Model>
     */
    private static function labRows(): array
    {
        return [
            self::modelRow(self::EDU_MODEL, priceOut: 0.5),
            self::modelRow('open-model', service: self::OPEN_SERVICE, priceOut: 8.0),
            self::modelRow(self::NO_PLAN_MODEL, priceOut: 60.0),
            self::modelRow(self::CORE_MODEL, priceOut: 5.0),
            self::modelRow('house-model', service: 'house', priceOut: 10.0),
            self::modelRow(self::PRO_MODEL, priceOut: 25.0),
        ];
    }

    /**
     * @param list<Model>  $chatRows    what the repository holds as active chat rows
     * @param list<string> $unavailable the provider ids of the models this installation cannot run
     * @param list<string> $providers   the providers this installation has, each set up
     */
    private function planFrontierModels(array $chatRows, array $unavailable = [], array $providers = [self::LAB, 'house', self::OPEN_SERVICE]): PlanFrontierModels
    {
        $models = $this->createStub(ModelRepository::class);
        $models->method('findActiveByTag')->willReturnCallback(
            static fn (string $tag): array => 'chat' === $tag ? $chatRows : []
        );

        return new PlanFrontierModels($this->seatModelPolicy(), $models, $this->readiness($unavailable, $providers));
    }

    /**
     * The providers of this installation, as far as a test needs them:
     * every model runs but the ones named here.
     *
     * @param list<string> $unavailable provider ids
     * @param list<string> $providers   the providers this installation has, each set up
     */
    private function readiness(array $unavailable = [], array $providers = [self::LAB, 'house', self::OPEN_SERVICE]): ChatReadinessService
    {
        $readiness = $this->createStub(ChatReadinessService::class);
        $readiness->method('providerAvailability')->willReturn(array_fill_keys($providers, true));
        $readiness->method('modelAvailability')->willReturnCallback(
            static fn (string $service, string $providerId): array => in_array($providerId, $unavailable, true)
                ? ['available' => false, 'reason' => 'provider_unavailable']
                : ['available' => true, 'reason' => null]
        );

        return $readiness;
    }
}
