<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Model;

use App\Entity\Config;
use App\Repository\ConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Embedding\VectorizeModelChangePolicy;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\Model\ModelDefaultsService;
use App\Service\Model\PickerCapabilities;
use App\Service\ModelConfigService;
use App\Service\SelfAware\CapabilityInventory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * What the AI Models page reads and resets for an account whose plan
 * starts on models of its own: the plan is named, a default that is the
 * model of the plan says so, and the reset removes the person's own
 * choices instead of storing new ones.
 */
final class ModelDefaultsPlanTest extends TestCase
{
    private const ACCOUNT = 7;

    /** The model of the plan per capability; a capability that is not named has none. */
    private const OF_THE_PLAN = ['CHAT' => 76, 'ANALYZE' => 76, 'PIC2TEXT' => 5, 'TEXT2PIC' => 7, 'TEXT2VID' => 9, 'SOUND2TEXT' => 3, 'IMG2VID' => 11, 'PIC2PIC' => 13];

    /** A model of the plan that was retired, and the successor that answers in its place. */
    private const RETIRED = 11;
    private const SUCCESSOR = 12;

    /** A model of the plan the group of the person does not allow. */
    private const NOT_ALLOWED = 13;

    /** What answers per capability, who the settings say it comes from, and whether an admin locked it. */
    private const REPORTED = [
        'CHAT' => ['id' => 76, 'source' => null, 'locked' => false],
        'ANALYZE' => ['id' => 76, 'source' => 'admin', 'locked' => true],
        'PIC2TEXT' => ['id' => 5, 'source' => 'user', 'locked' => false],
        'TEXT2PIC' => ['id' => 7, 'source' => 'group', 'locked' => false],
        'TEXT2VID' => ['id' => 9, 'source' => 'admin', 'locked' => false],
        'SOUND2TEXT' => ['id' => 4, 'source' => 'admin', 'locked' => false],
        'TEXT2SOUND' => ['id' => null, 'source' => null, 'locked' => false],
        'IMG2VID' => ['id' => self::SUCCESSOR, 'source' => null, 'locked' => false],
        'PIC2PIC' => ['id' => self::NOT_ALLOWED, 'source' => 'admin', 'locked' => false],
    ];

    public function testADefaultThatIsTheModelOfThePlanSaysSoUnlessSomebodyDecidedIt(): void
    {
        $answer = $this->service($this->reporting($this->createStub(ModelConfigService::class)), 'EDU')->userDefaults(self::ACCOUNT);

        self::assertSame(['level' => 'EDU', 'name' => 'EDU'], $answer['plan']);
        self::assertSame('plan', $answer['sources']['CHAT'], 'no stored row names it');
        self::assertSame('plan', $answer['sources']['TEXT2VID'], 'the default of the installation is the same model: the plan comes before it');
        self::assertSame('admin', $answer['sources']['ANALYZE'], 'an admin locked it');
        self::assertSame('user', $answer['sources']['PIC2TEXT'], 'the person chose it, though it is the model of the plan too');
        self::assertSame('group', $answer['sources']['TEXT2PIC'], 'the default of the group of the person');
        self::assertSame('admin', $answer['sources']['SOUND2TEXT'], 'another model than the one of the plan answers');
        self::assertNull($answer['sources']['TEXT2SOUND'], 'nothing answers');
        self::assertSame('plan', $answer['sources']['IMG2VID'], 'the successor of the model of the plan answers for it');
        self::assertSame('admin', $answer['sources']['PIC2PIC'], 'the group of the person does not allow the model of the plan, so it is not what the plan gives');
        self::assertSame(76, $answer['defaults']['CHAT']);
    }

    public function testAPlanWhoseModelsCannotAnswerHereIsNoPlanToGoBackTo(): void
    {
        $configs = $this->createMock(ConfigRepository::class);
        $configs->expects(self::never())->method('removeAll');
        $models = $this->createMock(ModelConfigService::class);
        $this->reporting($models, answering: false);
        $models->expects(self::once())->method('resetUserDefaults')->with(self::ACCOUNT)->willReturn(['removed' => 0, 'written' => 1, 'defaults' => ['CHAT' => 30]]);
        $service = $this->service($models, 'PRO', $configs);

        $read = $service->userDefaults(self::ACCOUNT);
        $reset = $service->resetToRecommended(self::ACCOUNT);

        self::assertNull($read['plan'], 'no provider of the models of the plan has a key here');
        self::assertNotContains('plan', $read['sources']);
        self::assertArrayNotHasKey('plan', $reset, 'the person gets the suggested models, as on an installation without plan defaults');
        self::assertSame(['CHAT' => 30], $reset['defaults']);
    }

    public function testAnAccountWithoutAPlanOfItsOwnReadsNoPlanAndTheSourcesAsTheyAre(): void
    {
        $policy = $this->createMock(GroupPolicyService::class);
        $policy->method('packageOf')->willReturn(null);
        $policy->expects(self::never())->method('packageModel');

        $answer = $this->service($this->reporting($this->createStub(ModelConfigService::class)), policy: $policy)->userDefaults(self::ACCOUNT);

        self::assertNull($answer['plan']);
        self::assertNull($answer['sources']['CHAT']);
        self::assertSame('admin', $answer['sources']['TEXT2VID']);
    }

    public function testTheResetRemovesThePersonsOwnChoicesAndStoresNothing(): void
    {
        $own = [new Config(), new Config()];
        $configs = $this->createMock(ConfigRepository::class);
        $configs->expects(self::once())->method('findBy')->with(['ownerId' => self::ACCOUNT, 'group' => 'DEFAULTMODEL'])->willReturn($own);
        $configs->expects(self::once())->method('removeAll')->with($own);
        $configs->expects(self::never())->method('setValue');
        $models = $this->createMock(ModelConfigService::class);
        $this->reporting($models);
        $models->expects(self::never())->method('resetUserDefaults');
        $layers = $this->createMock(LayeredConfigResolver::class);
        // The defaults of the person were read before their rows went: they are read again.
        $layers->expects(self::atLeastOnce())->method('reset');
        $inventory = $this->createMock(CapabilityInventory::class);
        $inventory->expects(self::once())->method('forget')->with(self::ACCOUNT);

        $answer = $this->service($models, 'CORE', $configs, layers: $layers, inventory: $inventory)->resetToRecommended(self::ACCOUNT);

        self::assertSame(['level' => 'CORE', 'name' => 'CORE'], $answer['plan']);
        self::assertSame('Reset to the CORE defaults (removed 2 own choice(s))', $answer['message']);
        self::assertSame(76, $answer['defaults']['CHAT']);
        self::assertArrayNotHasKey('TEXT2SOUND', $answer['defaults'], 'a capability nothing answers for is left out');
        self::assertNotContains(null, $answer['defaults']);
    }

    public function testAnAccountWithoutAPlanOfItsOwnIsResetToTheRecommendedModelsAsBefore(): void
    {
        $configs = $this->createMock(ConfigRepository::class);
        $configs->expects(self::never())->method('removeAll');
        $models = $this->createMock(ModelConfigService::class);
        $this->reporting($models);
        $models->expects(self::once())->method('resetUserDefaults')->with(self::ACCOUNT)->willReturn(['removed' => 1, 'written' => 2, 'defaults' => ['CHAT' => 30, 'SORT' => 31]]);

        $answer = $this->service($models, null, $configs)->resetToRecommended(self::ACCOUNT);

        self::assertSame(['CHAT' => 30, 'SORT' => 31], $answer['defaults']);
        self::assertSame('Applied 2 recommended default(s) (removed 1 previous override(s))', $answer['message']);
        self::assertArrayNotHasKey('plan', $answer);
    }

    /**
     * Lets a model config report {@see REPORTED}, and nothing for every
     * other capability. Every model answers for itself and the retired one
     * through its successor, or none answers at all.
     */
    private function reporting(Stub $models, bool $answering = true): Stub
    {
        $models->method('reportedDefault')->willReturnCallback(
            static fn (string $capability): array => self::REPORTED[$capability] ?? ['id' => null, 'source' => null, 'locked' => false]
        );
        $models->method('answeringModel')->willReturnCallback(
            static fn (int $modelId): ?int => $answering ? (self::RETIRED === $modelId ? self::SUCCESSOR : $modelId) : null
        );

        return $models;
    }

    private function service(
        Stub $models,
        ?string $package = null,
        ?ConfigRepository $configs = null,
        ?GroupPolicyService $policy = null,
        ?LayeredConfigResolver $layers = null,
        ?CapabilityInventory $inventory = null,
    ): ModelDefaultsService {
        self::assertInstanceOf(ModelConfigService::class, $models);
        if (null === $policy) {
            $policy = $this->createStub(GroupPolicyService::class);
            $policy->method('packageOf')->willReturn($package);
            $policy->method('packageModel')->willReturnCallback(static fn (?int $userId, string $capability): ?int => self::OF_THE_PLAN[$capability] ?? null);
            $policy->method('isModelAllowed')->willReturnCallback(static fn (?int $userId, int $modelId): bool => self::NOT_ALLOWED !== $modelId);
        }
        // Group policies are on, so the embedding model is reported like every other capability.
        $iam = $this->createStub(IamConfig::class);
        $iam->method('isGroupPoliciesEnabled')->willReturn(true);
        self::assertContains('VECTORIZE', PickerCapabilities::ALL);

        return new ModelDefaultsService(
            $this->createStub(EntityManagerInterface::class),
            $configs ?? $this->createStub(ConfigRepository::class),
            $this->createStub(ModelRepository::class),
            $models,
            $iam,
            $this->createStub(VectorizeModelChangePolicy::class),
            $layers ?? $this->createStub(LayeredConfigResolver::class),
            $policy,
            $inventory,
        );
    }
}
