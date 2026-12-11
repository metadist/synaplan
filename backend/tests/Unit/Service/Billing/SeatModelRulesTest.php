<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\ModelClass;
use App\Service\Billing\BillingSetting;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * What a setting of the seat rule has to be to count, beyond being
 * readable ({@see \App\Service\Billing\SeatModelRules}). A value that
 * breaks a rule is ignored as a whole and the
 * default in code applies. So a typo in a values file never opens every
 * model to a seat and never closes every model.
 *
 * The defaults: EDU reaches basic, CORE basic and regular; basic ends at
 * 1.00 US dollars per million output tokens and frontier starts at 20.00;
 * `google:gemini-3.8-flash` is basic; EDU starts on
 * `groq:openai/gpt-oss-120b:chat`.
 */
final class SeatModelRulesTest extends TestCase
{
    use SeatModelDoubles;

    /** @return iterable<string, array{string}> */
    public static function classMapsThatDoNotCount(): iterable
    {
        yield 'a level that does not exist' => ['{"EDUU":["basic"]}'];
        yield 'a level that does not exist beside one that does' => ['{"EDU":["basic","regular","frontier"],"GOLD":["basic"]}'];
        yield 'ADMIN, which always reaches every model' => ['{"ADMIN":["basic"]}'];
        yield 'an empty list for a level' => ['{"EDU":[]}'];
        yield 'a class that does not exist' => ['{"EDU":["cheap"]}'];
        yield 'a class that is no text' => ['{"EDU":[1]}'];
        yield 'a class where a list belongs' => ['{"EDU":"basic"}'];
        yield 'a list where an object belongs' => ['["basic"]'];
        yield 'a list of objects' => ['[{"EDU":["basic","regular","frontier"]}]'];
        yield 'an empty object, which would open every model' => ['{}'];
        yield 'an empty list' => ['[]'];
    }

    #[DataProvider('classMapsThatDoNotCount')]
    public function testAClassMapThatBreaksARuleGivesTheDefaultMap(string $raw): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::SEAT_MODEL_CLASSES->envVar() => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame([ModelClass::Basic], $rules->classesOf('EDU'), 'not every model is open, and not every model is closed');
        self::assertSame([ModelClass::Basic, ModelClass::Regular], $rules->classesOf('CORE'));
        self::assertNull($rules->classesOf('PRO'));
    }

    public function testAClassMapThatBreaksARuleInTheVariableGivesTheDefaultNotTheStoredMap(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::SEAT_MODEL_CLASSES->envVar() => '{"EDU":[]}'],
            stored: [BillingSetting::SEAT_MODEL_CLASSES->value => '{"EDU":["basic","regular","frontier"]}'],
        );

        self::assertSame([ModelClass::Basic], $rules->classesOf('EDU'), 'the variable is readable JSON, so it is the value; it breaks a rule, so the default applies');
    }

    public function testAVariableThatIsNoJsonFallsBackToTheStoredMap(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::SEAT_MODEL_CLASSES->envVar() => '{broken'],
            stored: [BillingSetting::SEAT_MODEL_CLASSES->value => '{"EDU":["basic","regular"]}'],
        );

        self::assertSame([ModelClass::Basic, ModelClass::Regular], $rules->classesOf('EDU'), 'the next source that can be read applies');
    }

    public function testAClassMapNamesLevelsAndClassesInAnyCaseAndListsThemCheapestFirst(): void
    {
        $rules = $this->seatModelRules(stored: [
            BillingSetting::SEAT_MODEL_CLASSES->value => '{"edu":["Regular"," BASIC ","regular"],"New":["basic"]}',
        ]);

        self::assertSame([ModelClass::Basic, ModelClass::Regular], $rules->classesOf('EDU'));
        self::assertSame([ModelClass::Basic], $rules->classesOf('new'), 'NEW can be limited when an operator names it');
        self::assertNull($rules->classesOf('CORE'), 'the map is the whole map: a level it leaves out reaches every class');
    }

    /** @return iterable<string, array{string}> */
    public static function overrideMapsThatDoNotCount(): iterable
    {
        yield 'a class that does not exist' => ['{"test:some-model":"cheap"}'];
        yield 'a class that does not exist beside one that does' => ['{"test:one":"basic","test:two":"premium"}'];
        yield 'a class that is no text' => ['{"test:some-model":["basic"]}'];
        yield 'a key that is no catalog key' => ['{"some-model":"basic"}'];
        yield 'a list where an object belongs' => ['["basic"]'];
    }

    #[DataProvider('overrideMapsThatDoNotCount')]
    public function testAnOverrideMapThatBreaksARuleGivesTheDefaultMap(string $raw): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::MODEL_CLASS_OVERRIDES->envVar() => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame(ModelClass::Basic, $rules->overrideFor('google:gemini-3.8-flash'), 'the starter override of the default map');
        self::assertNull($rules->overrideFor('test:some-model'));
        self::assertNull($rules->overrideFor('test:one'), 'the readable half of a broken map is not used either');
    }

    public function testAnEmptyOverrideMapMeansNoOverride(): void
    {
        $rules = $this->seatModelRules(stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => '{}'], logger: $this->loggerNeverWarned());

        self::assertNull($rules->overrideFor('google:gemini-3.8-flash:chat', 'google:gemini-3.8-flash'));
    }

    public function testTheFirstKeyWithAnOverrideWins(): void
    {
        $rules = $this->seatModelRules(stored: [
            BillingSetting::MODEL_CLASS_OVERRIDES->value => '{"test:one":"basic","test:one:pic2text":"frontier"}',
        ]);

        self::assertSame(ModelClass::Frontier, $rules->overrideFor('test:one:pic2text', 'test:one'));
        self::assertSame(ModelClass::Basic, $rules->overrideFor('test:one:chat', 'test:one'));
    }

    /** @return iterable<string, array{array<string, string>, int}> */
    public static function limitsThatDoNotCount(): iterable
    {
        $basic = BillingSetting::BASIC_MAX_OUT_USD->envVar();
        $frontier = BillingSetting::FRONTIER_MIN_OUT_USD->envVar();

        yield 'a negative basic limit' => [[$basic => '-1'], 1];
        yield 'a basic limit of zero' => [[$basic => '0'], 1];
        yield 'a negative frontier limit' => [[$frontier => '-20'], 1];
        yield 'a frontier limit of zero' => [[$frontier => '0'], 1];
        yield 'a basic limit that is no number' => [[$basic => 'one'], 1];
        yield 'a frontier limit that is no number' => [[$frontier => 'twenty'], 1];
        yield 'a basic limit above the frontier limit' => [[$basic => '30', $frontier => '20'], 2];
        yield 'a basic limit above the default frontier limit' => [[$basic => '25'], 2];
        yield 'a frontier limit under the default basic limit' => [[$frontier => '0.5'], 2];
        yield 'a basic limit equal to the frontier limit' => [[$basic => '5', $frontier => '5'], 2];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('limitsThatDoNotCount')]
    public function testALimitThatBreaksARuleGivesTheDefaultLimits(array $env, int $warnings): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($warnings))->method('warning');
        $rules = $this->seatModelRules(env: $env, logger: $logger);

        self::assertSame(1.0, $rules->basicMaxOutUsd());
        self::assertSame(20.0, $rules->frontierMinOutUsd());
    }

    public function testLimitsThatFitEachOtherAreUsed(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::BASIC_MAX_OUT_USD->envVar() => '2.5'],
            stored: [BillingSetting::BASIC_MAX_OUT_USD->value => '0.5', BillingSetting::FRONTIER_MIN_OUT_USD->value => '15'],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame(2.5, $rules->basicMaxOutUsd(), 'the variable wins over the stored limit');
        self::assertSame(15.0, $rules->frontierMinOutUsd());
    }

    /** @return iterable<string, array{string}> */
    public static function startingModelsThatDoNotCount(): iterable
    {
        yield 'a level that does not exist' => ['{"GOLD":"test:some-model:chat"}'];
        yield 'a key that is no catalog key' => ['{"EDU":"some-model"}'];
        yield 'an empty key' => ['{"EDU":""}'];
        yield 'a key that is no text' => ['{"EDU":["test:some-model:chat"]}'];
        yield 'a list where an object belongs' => ['["test:some-model:chat"]'];
    }

    #[DataProvider('startingModelsThatDoNotCount')]
    public function testAMapOfStartingModelsThatBreaksARuleGivesTheDefaultMap(string $raw): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::SEAT_DEFAULT_CHAT->envVar() => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultChatKey('EDU'));
        self::assertNull($rules->defaultChatKey('CORE'));
    }

    public function testAMapOfStartingModelsNamesAnyLevelAndAnEmptyMapNamesNone(): void
    {
        $named = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"core":" Test:Some-Model:chat "}']);
        $none = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{}'], logger: $this->loggerNeverWarned());

        self::assertSame('test:some-model:chat', $named->defaultChatKey('CORE'));
        self::assertNull($named->defaultChatKey('EDU'), 'the map is the whole map');
        self::assertNull($none->defaultChatKey('EDU'));
    }

    public function testTheRuleActsOnlyWithStripeBillingAndTheSwitchOn(): void
    {
        self::assertTrue($this->seatModelRules()->active());
        self::assertFalse($this->seatModelRules(billing: false)->active(), 'no Stripe billing, no model rule');
        self::assertFalse($this->seatModelRules(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'])->active());
        self::assertFalse($this->seatModelRules(env: [BillingSetting::SEAT_MODEL_RULES->envVar() => 'off'])->active(), 'the variable wins over the stored switch');
        self::assertTrue(
            $this->seatModelRules(env: [BillingSetting::SEAT_MODEL_RULES->envVar() => 'on'], stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'])->active(),
        );
    }

    public function testAValueIsReadOncePerRequest(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        // One warning for each time the broken map is read: once, and once more after the reset.
        $logger->expects(self::exactly(2))->method('warning');
        $rules = $this->seatModelRules(env: [BillingSetting::SEAT_MODEL_CLASSES->envVar() => '{"EDU":[]}'], logger: $logger);

        $rules->classesOf('EDU');
        $rules->classesOf('CORE');
        $rules->classesOf('PRO');
        // The container does this between two requests and between two worker jobs.
        $rules->reset();
        $rules->classesOf('EDU');
    }

    private function loggerWarnedOnce(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        return $logger;
    }

    private function loggerNeverWarned(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        return $logger;
    }
}
