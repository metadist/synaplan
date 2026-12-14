<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\AccountLevel;
use App\Model\ModelClass;
use App\Service\Billing\BillingSetting;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Tests\Support\CatalogTags;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The seat rule: which class a model has by what its output costs, and
 * which classes a level reaches. EDU reaches basic, CORE basic and regular,
 * every other level everything.
 *
 * Money rule M9: without Stripe billing there is no model rule. Money rule
 * M10: with `BILLING/SEAT_MODEL_RULES` off there is none either.
 *
 * Every row is built here. The live catalog is not asked: its prices change
 * every week.
 */
final class SeatModelPolicyTest extends TestCase
{
    use SeatModelDoubles;

    /** @return iterable<string, array{float, ModelClass}> */
    public static function prices(): iterable
    {
        yield 'under the basic limit' => [0.99, ModelClass::Basic];
        yield 'at the basic limit' => [1.00, ModelClass::Basic];
        yield 'over the basic limit' => [1.01, ModelClass::Regular];
        yield 'under the frontier limit' => [19.99, ModelClass::Regular];
        yield 'at the frontier limit' => [20.00, ModelClass::Frontier];
        yield 'far over the frontier limit' => [60.00, ModelClass::Frontier];
    }

    #[DataProvider('prices')]
    public function testTheOutputPriceGivesTheClassAndBothLimitsAreInclusive(float $priceOut, ModelClass $expected): void
    {
        $policy = $this->seatModelPolicy();

        self::assertSame($expected, $policy->classOf(self::modelRow('priced', $priceOut)));
        self::assertSame($expected, $policy->classOf(self::modelRow('priced-vision', $priceOut, 'pic2text')), 'a vision row is classified the same way');
    }

    public function testARowWithoutAUsablePriceIsRegular(): void
    {
        $policy = $this->seatModelPolicy();
        $unknown = self::modelRow('no-price', 0.5)->setJson(['meta' => ['import' => ['priceKnown' => false]]]);

        self::assertSame(ModelClass::Regular, $policy->classOf($unknown), 'the gateway published no price');
        self::assertSame(ModelClass::Regular, $policy->classOf(self::modelRow('free', 0.0)), 'a price of 0');
        self::assertSame(ModelClass::Regular, $policy->classOf(self::modelRow('cheap-per-request', 0.5, 'chat', 'perRequest')), 'a cheap price in a foreign unit');
        self::assertSame(ModelClass::Regular, $policy->classOf(self::modelRow('dear-per-request', 60.0, 'chat', 'perRequest')), 'a high price in a foreign unit');
    }

    public function testAnOverrideWinsOverThePrice(): void
    {
        $policy = $this->seatModelPolicy(stored: [
            BillingSetting::MODEL_CLASS_OVERRIDES->value => '{"test:dear-but-basic":"basic","test:cheap-but-frontier:chat":"frontier","Test:Local-One":"basic"}',
        ]);

        self::assertSame(ModelClass::Basic, $policy->classOf(self::modelRow('dear-but-basic', 60.0)), 'a key without a tag names the model in every tag');
        self::assertSame(ModelClass::Basic, $policy->classOf(self::modelRow('dear-but-basic', 60.0, 'pic2text')));
        self::assertSame(ModelClass::Frontier, $policy->classOf(self::modelRow('cheap-but-frontier', 0.1)));
        self::assertSame(ModelClass::Basic, $policy->classOf(self::modelRow('cheap-but-frontier', 0.1, 'pic2text')), 'a key with a tag names that tag only');
        self::assertSame(ModelClass::Basic, $policy->classOf(self::modelRow('local-one', 0.0)), 'a local model without a price is basic through an override, whatever the case of the key');
    }

    public function testTheStarterOverrideMakesGeminiFlashBasic(): void
    {
        $flash = self::modelRow('gemini-3.8-flash', 3.75, 'chat', 'per1M', 'Google');

        self::assertSame(ModelClass::Basic, $this->seatModelPolicy()->classOf($flash));
        self::assertSame(
            ModelClass::Regular,
            $this->seatModelPolicy(stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => '{}'])->classOf($flash),
            'without the override its price decides',
        );
    }

    public function testAnOverrideKeyIsTheCatalogKeyOfTheAllowList(): void
    {
        $row = self::modelRow('Org/Model:Free', 60.0);
        $key = GroupPolicyService::catalogKey($row->getService(), $row->getProviderId(), $row->getTag());
        $short = GroupPolicyService::shortCatalogKey($row->getService(), $row->getProviderId());

        foreach ([$key, $short] as $overrideKey) {
            $policy = $this->seatModelPolicy(stored: [
                BillingSetting::MODEL_CLASS_OVERRIDES->value => (string) json_encode([$overrideKey => 'basic']),
            ]);

            self::assertSame(ModelClass::Basic, $policy->classOf($row), $overrideKey);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function tagsWithoutAClass(): iterable
    {
        foreach (CatalogTags::ofTheCatalogWithoutAClass() as $tag) {
            yield $tag => [$tag];
        }
    }

    #[DataProvider('tagsWithoutAClass')]
    public function testARowOfAnotherTagHasNoClassAndIsReachedForWhatItIs(string $tag): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU']);
        // Priced like a frontier model, and named by an override that would make it one.
        $row = self::modelRow('dear-'.$tag, 60.0, $tag);
        $withOverride = $this->seatModelPolicy(
            stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => '{"test:dear-'.$tag.'":"frontier"}'],
            levels: [7 => 'EDU'],
        );
        $own = CatalogTags::ownCapability($tag);

        self::assertNull($policy->classOf($row));
        self::assertTrue($policy->allows(self::accountOn('EDU'), $row, $own), 'asked for as '.$own);
        self::assertTrue($policy->allowsAccount(7, $row, $own));
        self::assertTrue($policy->allowsAccount(7, $row), 'a caller that does not say what it asks for');
        self::assertNull($withOverride->classOf($row), 'an override does not classify a tag the rule leaves alone');
        self::assertTrue($withOverride->allowsAccount(7, $row, $own));
    }

    #[DataProvider('tagsWithoutAClass')]
    public function testARowOfAnotherTagIsNotReachedAsAChatOrVisionModel(string $tag): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU', 8 => 'CORE', 9 => 'PRO']);
        // Cheap or dear: without a class, the price says nothing.
        foreach ([0.1, 25.0] as $priceOut) {
            $row = self::modelRow('other-'.$tag, $priceOut, $tag);

            foreach (CatalogTags::chatAndVisionCapabilities() as $capability) {
                self::assertFalse($policy->allowsAccount(7, $row, $capability), 'EDU, as '.$capability);
                self::assertFalse($policy->allowsAccount(7, $row, strtolower($capability)), 'in any case');
                self::assertFalse($policy->allows(self::accountOn('CORE'), $row, $capability), 'CORE, as '.$capability);
                self::assertTrue($policy->allowsAccount(9, $row, $capability), 'a level without a limit is not asked');
            }
        }
    }

    public function testARowOfAnotherTagIsReachedForEverythingWhileTheRuleDoesNotAct(): void
    {
        $row = self::modelRow('other-mem', 25.0, 'mem');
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
            $row = self::modelRow('by-hand-'.$tag, 0.1, $tag);

            self::assertNull($policy->classOf($row), $tag);
            self::assertFalse($policy->allowsAccount(7, $row, CatalogTags::ownCapability($tag)), $tag.': a chat row answers that step for a seat with classes');
        }
    }

    public function testTheRefusalOfARowOfAnotherTagNamesAPlanWithoutALimit(): void
    {
        $policy = $this->seatModelPolicy();

        self::assertSame('PRO', $policy->availableOn(self::modelRow('other-mem', 0.1, 'mem'), 'CHAT'));
        self::assertSame('EDU', $policy->availableOn(self::modelRow('other-mem', 0.1, 'mem'), 'MEM'));
    }

    public function testAModelWithoutARowIsRegular(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU', 8 => 'CORE', 9 => 'PRO']);
        $eduWithRegular = $this->seatModelPolicy(
            stored: [BillingSetting::SEAT_MODEL_CLASSES->value => '{"EDU":["basic","regular"]}'],
            levels: [7 => 'EDU'],
        );
        $off = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [7 => 'EDU']);

        self::assertFalse($policy->allowsUnlisted(7), 'EDU reaches basic only');
        self::assertTrue($policy->allowsUnlisted(8));
        self::assertTrue($policy->allowsUnlisted(9));
        self::assertTrue($policy->allowsUnlisted(null), 'a caller without an account');
        self::assertTrue($eduWithRegular->allowsUnlisted(7));
        self::assertTrue($off->allowsUnlisted(7));
    }

    public function testAnOverrideMayBeWrittenWithTheColonOfTheProviderId(): void
    {
        $local = self::modelRow('gpt-oss:120b', 0.0, 'chat', 'per1M', 'Ollama');
        $routed = self::modelRow('moonshotai/Kimi-K2.6:deepinfra', 60.0, 'chat', 'per1M', 'HuggingFace');

        foreach (['ollama:gpt-oss:120b', 'ollama:gpt-oss-120b', 'ollama:gpt-oss-120b:chat', 'Ollama:gpt-oss:120b:chat'] as $key) {
            $policy = $this->seatModelPolicy(stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => (string) json_encode([$key => 'basic'])]);

            self::assertSame(ModelClass::Basic, $policy->classOf($local), $key);
            self::assertTrue($policy->allows(self::accountOn('EDU'), $local, 'CHAT'), $key);
        }
        foreach (['huggingface:moonshotai/Kimi-K2.6:deepinfra', 'huggingface:moonshotai/kimi-k2.6-deepinfra', 'huggingface:moonshotai/Kimi-K2.6:deepinfra:chat'] as $key) {
            $policy = $this->seatModelPolicy(stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => (string) json_encode([$key => 'basic'])]);

            self::assertSame(ModelClass::Basic, $policy->classOf($routed), $key);
        }
        // A key with a tag still names that tag only.
        $visionOnly = $this->seatModelPolicy(stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => '{"ollama:gpt-oss:120b:pic2text":"basic"}']);
        self::assertSame(ModelClass::Regular, $visionOnly->classOf($local));
    }

    public function testEduReachesBasicAndCoreReachesBasicAndRegular(): void
    {
        $policy = $this->seatModelPolicy();
        $basic = self::modelRow('basic-one', 0.5);
        $regular = self::modelRow('regular-one', 5.0);
        $frontier = self::modelRow('frontier-one', 25.0);

        self::assertTrue($policy->allows(self::accountOn('EDU'), $basic));
        self::assertFalse($policy->allows(self::accountOn('EDU'), $regular));
        self::assertFalse($policy->allows(self::accountOn('EDU'), $frontier));

        self::assertTrue($policy->allows(self::accountOn('CORE'), $basic));
        self::assertTrue($policy->allows(self::accountOn('CORE'), $regular));
        self::assertFalse($policy->allows(self::accountOn('CORE'), $frontier));
    }

    /** @return iterable<string, array{string}> */
    public static function levelsWithoutALimit(): iterable
    {
        // NEW keeps the rules it has today; ANONYMOUS is a visitor on a channel.
        foreach ([AccountLevel::FREE, 'PRO', AccountLevel::LEGACY_PRO, 'TEAM', 'BUSINESS', AccountLevel::ADMIN, AccountLevel::ANONYMOUS] as $level) {
            yield $level => [$level];
        }
    }

    #[DataProvider('levelsWithoutALimit')]
    public function testEveryOtherLevelReachesEveryClass(string $level): void
    {
        $policy = $this->seatModelPolicy();

        foreach ([0.5, 5.0, 25.0] as $priceOut) {
            self::assertTrue($policy->allows(self::accountOn($level), self::modelRow('row', $priceOut)), $level.' at '.$priceOut);
        }
    }

    public function testWithTheSwitchOffEveryModelIsAllowed(): void
    {
        $policy = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'], levels: [7 => 'EDU']);
        $frontier = self::modelRow('frontier-one', 25.0);

        self::assertFalse($policy->isActive());
        self::assertTrue($policy->allows(self::accountOn('EDU'), $frontier));
        self::assertTrue($policy->allowsAccount(7, $frontier));
        self::assertNull($policy->classesFor('EDU'), 'the plans answer names no class while the rule does not act');
    }

    public function testTheSwitchIsOffUntilSomebodyTurnsItOn(): void
    {
        self::assertSame('false', BillingSetting::SEAT_MODEL_RULES->default());
    }

    public function testWithoutStripeBillingEveryModelIsAllowedEvenWithTheSwitchOn(): void
    {
        $policy = $this->seatModelPolicy(env: [BillingSetting::SEAT_MODEL_RULES->envVar() => 'true'], billing: false, levels: [7 => 'EDU']);
        $frontier = self::modelRow('frontier-one', 25.0);

        self::assertFalse($policy->isActive());
        self::assertTrue($policy->allows(self::accountOn('EDU'), $frontier));
        self::assertTrue($policy->allowsAccount(7, $frontier));
        self::assertNull($policy->classesFor('EDU'));
    }

    public function testACallerWithoutAnAccountIsNotLimited(): void
    {
        $policy = $this->seatModelPolicy(levels: [7 => 'EDU']);
        $frontier = self::modelRow('frontier-one', 25.0);

        self::assertFalse($policy->allowsAccount(7, $frontier));
        self::assertTrue($policy->allowsAccount(null, $frontier));
        self::assertTrue($policy->allowsAccount(0, $frontier));
        self::assertTrue($policy->allowsAccount(8, $frontier), 'an id without an account has no seat');
    }

    public function testTheRefusalNamesTheLowestPlanOnSaleThatReachesTheModel(): void
    {
        $policy = $this->seatModelPolicy();

        self::assertSame('EDU', $policy->availableOn(self::modelRow('basic-one', 0.5)));
        self::assertSame('CORE', $policy->availableOn(self::modelRow('regular-one', 5.0)));
        self::assertSame('PRO', $policy->availableOn(self::modelRow('frontier-one', 25.0)));
    }

    public function testTheRefusalNamesNoPlanThatIsNotForSale(): void
    {
        $regular = self::modelRow('regular-one', 5.0);

        self::assertSame('PRO', $this->seatModelPolicy(forSale: ['PRO', 'TEAM'])->availableOn($regular), 'CORE reaches it and is not sold here');
        self::assertSame('Team', $this->seatModelPolicy(forSale: ['TEAM'])->availableOn($regular));
        self::assertNull($this->seatModelPolicy(forSale: ['EDU'])->availableOn($regular), 'no plan on sale reaches it');
    }

    public function testThePlansAnswerNamesTheClassesOfALevel(): void
    {
        $policy = $this->seatModelPolicy();

        self::assertSame([ModelClass::Basic], $policy->classesFor('EDU'));
        self::assertSame([ModelClass::Basic, ModelClass::Regular], $policy->classesFor('core'));
        self::assertSame(ModelClass::cases(), $policy->classesFor('PRO'), 'a level the setting does not name reaches every class');
    }
}
