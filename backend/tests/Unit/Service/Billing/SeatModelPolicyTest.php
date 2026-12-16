<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\AccountLevel;
use App\Model\ModelCatalog;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelPolicy;
use App\Service\Billing\SeatModelRules;
use App\Tests\Support\CatalogTags;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The seat rule: the lowest plan of each model of a frontier service, and
 * which plans a seat reaches. EDU reaches the EDU models, CORE the EDU and
 * CORE models, PRO every model a plan is offered for. The models of every
 * other service are open to every plan, and every level that is no seat
 * reaches every model.
 *
 * Money rule M9: without Stripe billing there is no model rule. Money rule
 * M10: with `BILLING/SEAT_MODEL_RULES` off there is none either.
 *
 * Every row is built here. The live catalog is not asked: it changes every
 * week.
 */
final class SeatModelPolicyTest extends TestCase
{
    use SeatModelDoubles;

    public function testTheSettingGivesTheLowestPlanOfAModelOfAFrontierService(): void
    {
        $policy = $this->seatModelPolicy();

        self::assertSame('EDU', $policy->planOf(self::modelRow(self::EDU_MODEL)));
        self::assertSame('CORE', $policy->planOf(self::modelRow(self::CORE_MODEL)));
        self::assertSame('PRO', $policy->planOf(self::modelRow(self::PRO_MODEL)), 'a model the setting does not name');
        self::assertSame(SeatModelRules::NOT_OFFERED, $policy->planOf(self::modelRow(self::NO_PLAN_MODEL)));
        self::assertSame('EDU', $policy->planOf(self::modelRow(self::EDU_MODEL, 'pic2text')), 'the vision row of a model has the plan of its chat row');
        self::assertSame('CORE', $policy->planOf(self::modelRow(self::CORE_MODEL, 'PIC2TEXT')), 'a tag in any case');
    }

    public function testAModelOfAnOpenServiceHasNoPlanEvenWhenTheSettingNamesIt(): void
    {
        $policy = $this->seatModelPolicy(stored: [BillingSetting::PLAN_MODELS->value => '{"open:named":"NONE"}'], levels: [7 => 'EDU']);
        $named = self::modelRow('named', 'chat', self::OPEN_SERVICE);

        self::assertNull($policy->planOf($named));
        self::assertNull($policy->planOf(self::modelRow('named', 'pic2text', self::OPEN_SERVICE)));
        self::assertTrue($policy->allowsAccount(7, $named, 'CHAT'), 'the setting gives a plan to the models of the frontier services only');
    }

    public function testAKeyWithATagNamesTheModelInEveryTag(): void
    {
        $policy = $this->seatModelPolicy(stored: [BillingSetting::PLAN_MODELS->value => '{"lab:vision-one:pic2text":"EDU","lab:chat-one:chat":"CORE"}']);

        self::assertSame('EDU', $policy->planOf(self::modelRow('vision-one', 'pic2text')));
        self::assertSame('EDU', $policy->planOf(self::modelRow('vision-one')), 'one model has one plan, so its chat row goes with its vision row');
        self::assertSame('CORE', $policy->planOf(self::modelRow('chat-one', 'pic2text')));
    }

    public function testAPlanKeyIsTheCatalogKeyOfTheAllowList(): void
    {
        $row = self::modelRow('Org/Model:Free');
        $key = ModelCatalog::keyOf($row->getService(), $row->getProviderId(), $row->getTag());
        $short = ModelCatalog::shortKeyOf($row->getService(), $row->getProviderId());

        foreach ([$key, $short] as $planKey) {
            $policy = $this->seatModelPolicy(stored: [
                BillingSetting::PLAN_MODELS->value => (string) json_encode([$planKey => 'EDU']),
            ]);

            self::assertSame('EDU', $policy->planOf($row), $planKey);
        }
    }

    public function testAPlanKeyMayBeWrittenWithTheColonOfTheProviderId(): void
    {
        $frontier = [BillingSetting::FRONTIER_SERVICES->value => 'ollama,huggingface'];
        $local = self::modelRow('gpt-oss:120b', 'chat', 'Ollama');
        $routed = self::modelRow('moonshotai/Kimi-K2.6:deepinfra', 'chat', 'HuggingFace');

        foreach (['ollama:gpt-oss:120b', 'ollama:gpt-oss-120b', 'ollama:gpt-oss-120b:chat', 'Ollama:gpt-oss:120b:chat'] as $key) {
            $policy = $this->seatModelPolicy(stored: $frontier + [BillingSetting::PLAN_MODELS->value => (string) json_encode([$key => 'EDU'])]);

            self::assertSame('EDU', $policy->planOf($local), $key);
            self::assertTrue($policy->allows(self::accountOn('EDU'), $local, 'CHAT'), $key);
        }
        foreach (['huggingface:moonshotai/Kimi-K2.6:deepinfra', 'huggingface:moonshotai/kimi-k2.6-deepinfra', 'huggingface:moonshotai/Kimi-K2.6:deepinfra:chat'] as $key) {
            $policy = $this->seatModelPolicy(stored: $frontier + [BillingSetting::PLAN_MODELS->value => (string) json_encode([$key => 'EDU'])]);

            self::assertSame('EDU', $policy->planOf($routed), $key);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function tagsWithoutAPlan(): iterable
    {
        foreach (CatalogTags::ofTheCatalogWithoutAPlan() as $tag) {
            yield $tag => [$tag];
        }
    }

    #[DataProvider('tagsWithoutAPlan')]
    public function testARowOfAnotherTagHasNoPlanAndIsReachedForWhatItIs(string $tag): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU']);
        $row = self::modelRow('other-'.$tag, $tag);
        // A setting that names the row would keep it from every seat if it gave the row a plan.
        $named = $this->seatModelPolicy(
            stored: [BillingSetting::PLAN_MODELS->value => '{"lab:other-'.$tag.'":"NONE"}'],
            levels: [7 => 'EDU'],
        );
        $own = CatalogTags::ownCapability($tag);

        self::assertNull($policy->planOf($row));
        self::assertTrue($policy->allows(self::accountOn('EDU'), $row, $own), 'asked for as '.$own);
        self::assertTrue($policy->allowsAccount(7, $row, $own));
        self::assertTrue($policy->allowsAccount(7, $row), 'a caller that does not say what it asks for');
        self::assertNull($named->planOf($row), 'the setting gives no plan to a tag the rule leaves alone');
        self::assertTrue($named->allowsAccount(7, $row, $own));
    }

    #[DataProvider('tagsWithoutAPlan')]
    public function testARowOfAnotherTagIsNotReachedAsAChatOrVisionModel(string $tag): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU', 8 => 'CORE', 9 => 'PRO', 10 => 'TEAM']);
        // Of a frontier service or of an open one: without a plan, the row stands in for none.
        foreach ([self::LAB, self::OPEN_SERVICE] as $service) {
            $row = self::modelRow('other-'.$tag, $tag, $service);

            foreach (CatalogTags::chatAndVisionCapabilities() as $capability) {
                self::assertFalse($policy->allowsAccount(7, $row, $capability), 'EDU, as '.$capability);
                self::assertFalse($policy->allowsAccount(7, $row, strtolower($capability)), 'in any case');
                self::assertFalse($policy->allows(self::accountOn('CORE'), $row, $capability), 'CORE, as '.$capability);
                self::assertFalse($policy->allowsAccount(9, $row, $capability), 'PRO, as '.$capability);
                self::assertTrue($policy->allowsAccount(10, $row, $capability), 'a level without a limit is not asked');
            }
        }
    }

    public function testARowOfAnotherTagIsReachedForEverythingWhileTheRuleDoesNotAct(): void
    {
        $row = self::modelRow('other-mem', 'mem');
        $off = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [7 => 'EDU']);
        $notBilling = $this->seatModelPolicy(billing: false, levels: [7 => 'EDU']);

        foreach ([$off, $notBilling] as $policy) {
            self::assertTrue($policy->allowsAccount(7, $row, 'CHAT'));
            self::assertTrue($policy->allows(self::accountOn('EDU'), $row, 'CHAT'));
        }
    }

    public function testATagOnlyAnAdminOrAnImportGivesIsPassedOverForAStepThatAsksForAChatModel(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU']);

        self::assertNotSame([], CatalogTags::givenByHandOnly());
        foreach (CatalogTags::givenByHandOnly() as $tag) {
            $row = self::modelRow('by-hand-'.$tag, $tag);

            self::assertNull($policy->planOf($row), $tag);
            self::assertFalse($policy->allowsAccount(7, $row, CatalogTags::ownCapability($tag)), $tag.': a chat row answers that step for a seat');
        }
    }

    public function testTheRefusalOfARowOfAnotherTagNamesAPlanWithoutALimit(): void
    {
        $policy = $this->seatModelPolicy();

        self::assertSame('Team', $policy->availableOn(self::modelRow('other-mem', 'mem'), 'CHAT'), 'no seat reaches it as a chat model');
        self::assertSame('EDU', $policy->availableOn(self::modelRow('other-mem', 'mem'), 'MEM'));
    }

    public function testEduReachesEduModelsCoreReachesEduAndCoreModelsAndProEveryModelThatIsOffered(): void
    {
        $policy = $this->seatModelPolicy();
        $edu = self::modelRow(self::EDU_MODEL);
        $core = self::modelRow(self::CORE_MODEL);
        $pro = self::modelRow(self::PRO_MODEL);
        $none = self::modelRow(self::NO_PLAN_MODEL);

        self::assertTrue($policy->allows(self::accountOn('EDU'), $edu));
        self::assertFalse($policy->allows(self::accountOn('EDU'), $core));
        self::assertFalse($policy->allows(self::accountOn('EDU'), $pro));
        self::assertFalse($policy->allows(self::accountOn('EDU'), $none));

        self::assertTrue($policy->allows(self::accountOn('CORE'), $edu));
        self::assertTrue($policy->allows(self::accountOn('CORE'), $core));
        self::assertFalse($policy->allows(self::accountOn('CORE'), $pro));
        self::assertFalse($policy->allows(self::accountOn('CORE'), $none));

        self::assertTrue($policy->allows(self::accountOn('PRO'), $edu));
        self::assertTrue($policy->allows(self::accountOn('PRO'), $core));
        self::assertTrue($policy->allows(self::accountOn('PRO'), $pro));
        self::assertFalse($policy->allows(self::accountOn('PRO'), $none), 'no seat reaches a model that is offered to no plan');
    }

    public function testAVisionRowIsReachedLikeTheChatRowOfItsModel(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU']);

        self::assertTrue($policy->allowsAccount(7, self::modelRow(self::EDU_MODEL, 'pic2text'), 'PIC2TEXT'));
        self::assertFalse($policy->allowsAccount(7, self::modelRow(self::CORE_MODEL, 'pic2text'), 'PIC2TEXT'));
    }

    public function testEverySeatReachesTheModelsOfAnOpenService(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU']);
        $open = self::modelRow('any-model', 'chat', self::OPEN_SERVICE);

        foreach (AccountLevel::SEATS as $seat) {
            self::assertTrue($policy->allows(self::accountOn($seat), $open, 'CHAT'), $seat);
        }
        self::assertTrue($policy->allowsAccount(7, self::modelRow('any-model', 'pic2text', self::OPEN_SERVICE), 'PIC2TEXT'));
        self::assertSame('EDU', $policy->availableOn($open));
    }

    /** @return iterable<string, array{string}> */
    public static function levelsWithoutALimit(): iterable
    {
        // NEW keeps the rules it has today; ANONYMOUS is a visitor on a channel.
        foreach ([AccountLevel::FREE, AccountLevel::LEGACY_PRO, 'TEAM', 'BUSINESS', AccountLevel::ADMIN, AccountLevel::ANONYMOUS] as $level) {
            yield $level => [$level];
        }
    }

    #[DataProvider('levelsWithoutALimit')]
    public function testEveryLevelThatIsNoSeatReachesEveryModel(string $level): void
    {
        $policy = $this->seatModelPolicy();

        self::assertFalse(SeatModelPolicy::limitsLevel($level));
        foreach ([self::EDU_MODEL, self::CORE_MODEL, self::PRO_MODEL, self::NO_PLAN_MODEL] as $providerId) {
            self::assertTrue($policy->allows(self::accountOn($level), self::modelRow($providerId), 'CHAT'), $level.' and '.$providerId);
            self::assertTrue($policy->levelReaches($level, self::modelRow($providerId)), $level.' and '.$providerId);
        }
    }

    public function testOnlyTheSeatsAreLimited(): void
    {
        foreach (AccountLevel::SEATS as $seat) {
            self::assertTrue(SeatModelPolicy::limitsLevel($seat), $seat);
            self::assertTrue(SeatModelPolicy::limitsLevel(strtolower($seat)), 'in any case');
        }
    }

    public function testWithTheSwitchOffEveryModelIsAllowed(): void
    {
        $policy = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [7 => 'EDU']);
        $pro = self::modelRow(self::PRO_MODEL);

        self::assertFalse($policy->isActive());
        self::assertTrue($policy->allows(self::accountOn('EDU'), $pro));
        self::assertTrue($policy->allowsAccount(7, $pro));
        self::assertTrue($policy->allowsAccount(7, self::modelRow(self::NO_PLAN_MODEL)));
        self::assertTrue($policy->allowsUnlisted(7, self::LAB, 'brand-new'));
        self::assertNull($policy->seatOf(7), 'no account is looked up while the rule does not act');
    }

    public function testTheSwitchIsOffUntilSomebodyTurnsItOn(): void
    {
        self::assertSame('false', BillingSetting::SEAT_MODEL_RULES->default());
    }

    public function testWithoutStripeBillingEveryModelIsAllowedEvenWithTheSwitchOn(): void
    {
        $policy = $this->seatModelPolicy(env: [BillingSetting::SEAT_MODEL_RULES->envVar() => 'true'], billing: false, levels: [7 => 'EDU']);
        $pro = self::modelRow(self::PRO_MODEL);

        self::assertFalse($policy->isActive());
        self::assertTrue($policy->allows(self::accountOn('EDU'), $pro));
        self::assertTrue($policy->allowsAccount(7, $pro));
        self::assertNull($policy->limitedSeatOf(7));
    }

    public function testACallerWithoutAnAccountIsNotLimited(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU']);
        $pro = self::modelRow(self::PRO_MODEL);

        self::assertFalse($policy->allowsAccount(7, $pro));
        self::assertTrue($policy->allowsAccount(null, $pro));
        self::assertTrue($policy->allowsAccount(0, $pro));
        self::assertTrue($policy->allowsAccount(8, $pro), 'an id without an account has no seat');
    }

    public function testTheLevelOfAnAccountIsLimitedOnlyWhenItIsASeat(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU', 8 => 'TEAM']);

        self::assertSame('EDU', $policy->seatOf(7));
        self::assertSame('TEAM', $policy->seatOf(8));
        self::assertSame('EDU', $policy->limitedSeatOf(7));
        self::assertNull($policy->limitedSeatOf(8), 'a team reaches every model, so the callers that walk a list skip it');
        self::assertNull($policy->seatOf(9), 'an id without an account');
        self::assertNull($policy->limitedSeatOf(null));
    }

    public function testAModelWithoutARowHasThePlanTheSettingNamesForIt(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU', 8 => 'CORE', 9 => 'PRO', 10 => 'TEAM']);

        self::assertFalse($policy->allowsUnlisted(7, self::LAB, 'brand-new'), 'a model of a frontier service that the setting does not name is for PRO only');
        self::assertFalse($policy->allowsUnlisted(8, self::LAB, 'brand-new'));
        self::assertTrue($policy->allowsUnlisted(9, self::LAB, 'brand-new'));
        self::assertTrue($policy->allowsUnlisted(10, self::LAB, 'brand-new'), 'a level that is no seat');
        self::assertTrue($policy->allowsUnlisted(7, self::LAB, self::EDU_MODEL), 'the setting names it for EDU');
        self::assertTrue($policy->allowsUnlisted(8, 'Lab', 'Core-Model'), 'service and model id in any case');
        self::assertFalse($policy->allowsUnlisted(9, self::LAB, self::NO_PLAN_MODEL), 'no seat reaches a model that is offered to no plan');
        self::assertTrue($policy->allowsUnlisted(7, self::OPEN_SERVICE, 'brand-new'), 'every plan reaches the models of an open service');
        self::assertTrue($policy->allowsUnlisted(null, self::LAB, 'brand-new'), 'a caller without an account');
    }

    public function testTheRefusalNamesTheLowestPlanOnSaleThatReachesTheModel(): void
    {
        $policy = $this->seatModelPolicy();

        self::assertSame('EDU', $policy->availableOn(self::modelRow(self::EDU_MODEL)));
        self::assertSame('CORE', $policy->availableOn(self::modelRow(self::CORE_MODEL)));
        self::assertSame('PRO', $policy->availableOn(self::modelRow(self::PRO_MODEL)));
        self::assertSame('Team', $policy->availableOn(self::modelRow(self::NO_PLAN_MODEL)), 'no seat reaches it, a team does');
    }

    public function testTheRefusalNamesNoPlanThatIsNotForSale(): void
    {
        $core = self::modelRow(self::CORE_MODEL);

        self::assertSame('PRO', $this->seatModelPolicy(forSale: ['PRO', 'TEAM'])->availableOn($core), 'CORE reaches it and is not sold here');
        self::assertSame('Team', $this->seatModelPolicy(forSale: ['TEAM'])->availableOn($core));
        self::assertNull($this->seatModelPolicy(forSale: ['EDU'])->availableOn($core), 'no plan on sale reaches it');
    }

    public function testWhatALevelReachesIsAnsweredForThePlansListWhetherOrNotTheRuleActs(): void
    {
        $off = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false']);

        self::assertFalse($off->levelReaches('EDU', self::modelRow(self::CORE_MODEL)));
        self::assertTrue($off->levelReaches('core', self::modelRow(self::CORE_MODEL)), 'a level in any case');
        self::assertFalse($off->levelReaches('PRO', self::modelRow(self::NO_PLAN_MODEL)));
        self::assertTrue($off->levelReaches('EDU', self::modelRow('any-model', 'chat', self::OPEN_SERVICE)));
        self::assertTrue($off->levelReaches('EDU', self::modelRow('other-mem', 'mem')), 'a row of another tag, for what it is');
    }

    public function testThePinnedFrontierServicesWinOverTheStoredOnes(): void
    {
        $policy = $this->seatModelPolicy(
            env: [BillingSetting::FRONTIER_SERVICES->envVar() => self::OPEN_SERVICE],
            stored: [BillingSetting::FRONTIER_SERVICES->value => self::LAB],
            levels: [7 => 'EDU'],
        );

        self::assertTrue($policy->allowsAccount(7, self::modelRow(self::PRO_MODEL)), 'the lab is no frontier service under the pin');
        self::assertFalse($policy->allowsAccount(7, self::modelRow('any-model', 'chat', self::OPEN_SERVICE)), 'and a model of the pinned service the setting does not name is for PRO only');
    }
}
