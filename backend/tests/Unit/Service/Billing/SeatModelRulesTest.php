<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\ModelClass;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelRules;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

/**
 * What a setting of the seat rule has to be to count, beyond being
 * readable ({@see SeatModelRules}). A value that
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
        yield 'an object where the list of a level belongs' => ['{"EDU":{"unexpected":"frontier"}}'];
        yield 'an object with the keys of a list where the list of a level belongs' => ['{"EDU":{"0":"frontier"}}'];
        yield 'an object beside a level that is right' => ['{"CORE":["basic"],"EDU":{"0":"basic","1":"regular","2":"frontier"}}'];
        yield 'an empty object where the list of a level belongs' => ['{"EDU":{}}'];
        yield 'a list with a class and something that is no text' => ['{"EDU":["basic",2]}'];
        yield 'a list with a class and a list' => ['{"EDU":["basic",["frontier"]]}'];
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

    #[DataProvider('classMapsThatDoNotCount')]
    public function testAStoredClassMapThatBreaksARuleGivesTheDefaultMapToo(string $raw): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::SEAT_MODEL_CLASSES->value => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame([ModelClass::Basic], $rules->classesOf('EDU'), 'EDU does not reach the frontier models by a value that is no list of classes');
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
        yield 'an empty list, which is no empty map' => ['[]'];
        yield 'a class that is an object' => ['{"test:some-model":{"class":"basic"}}'];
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

    #[DataProvider('overrideMapsThatDoNotCount')]
    public function testAStoredOverrideMapThatBreaksARuleGivesTheDefaultMapToo(string $raw): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame(ModelClass::Basic, $rules->overrideFor('google:gemini-3.8-flash'), 'the starter override of the default map');
        self::assertNull($rules->overrideFor('test:some-model'));
    }

    public function testAnEmptyOverrideMapMeansNoOverride(): void
    {
        $stored = $this->seatModelRules(stored: [BillingSetting::MODEL_CLASS_OVERRIDES->value => '{}'], logger: $this->loggerNeverWarned());
        $pinned = $this->seatModelRules(env: [BillingSetting::MODEL_CLASS_OVERRIDES->envVar() => ' {} '], logger: $this->loggerNeverWarned());

        self::assertNull($stored->overrideFor('google:gemini-3.8-flash:chat', 'google:gemini-3.8-flash'));
        self::assertNull($pinned->overrideFor('google:gemini-3.8-flash:chat', 'google:gemini-3.8-flash'), 'an empty object is a map without entries, from the variable too');
    }

    public function testAListInTheVariableIsItsValueAndTheStoredMapIsNotAsked(): void
    {
        $rules = $this->seatModelRules(
            env: [
                BillingSetting::MODEL_CLASS_OVERRIDES->envVar() => '[]',
                BillingSetting::SEAT_DEFAULT_CHAT->envVar() => '[]',
                BillingSetting::SEAT_MODEL_CLASSES->envVar() => '[]',
            ],
            stored: [
                BillingSetting::MODEL_CLASS_OVERRIDES->value => '{"test:one":"frontier"}',
                BillingSetting::SEAT_DEFAULT_CHAT->value => '{"EDU":"test:other:chat"}',
                BillingSetting::SEAT_MODEL_CLASSES->value => '{"EDU":["basic","regular","frontier"]}',
            ],
        );

        self::assertNull($rules->overrideFor('test:one'), 'a list is readable JSON, so it is the value; it is no map, so the default applies');
        self::assertSame(ModelClass::Basic, $rules->overrideFor('google:gemini-3.8-flash'));
        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultChatKey('EDU'));
        self::assertSame([ModelClass::Basic], $rules->classesOf('EDU'));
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
        yield 'ADMIN, which starts on the default of the installation' => ['{"ADMIN":"test:some-model:chat"}'];
        yield 'ADMIN beside a level that can be named' => ['{"CORE":"test:some-model:chat","admin":"test:some-model:chat"}'];
        yield 'a key that is no catalog key' => ['{"EDU":"some-model"}'];
        yield 'an empty key' => ['{"EDU":""}'];
        yield 'a key that is no text' => ['{"EDU":["test:some-model:chat"]}'];
        yield 'a list where an object belongs' => ['["test:some-model:chat"]'];
        yield 'an empty list, which is no empty map' => ['[]'];
        yield 'a key that is an object' => ['{"EDU":{"chat":"test:some-model:chat"}}'];
    }

    #[DataProvider('startingModelsThatDoNotCount')]
    public function testAMapOfStartingModelsThatBreaksARuleGivesTheDefaultMap(string $raw): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::SEAT_DEFAULT_CHAT->envVar() => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultChatKey('EDU'));
        self::assertNull($rules->defaultChatKey('CORE'), 'the readable half of a broken map is not used either');
        self::assertNull($rules->defaultChatKey('ADMIN'), 'no value gives an administrator a starting model of the seat rule');
    }

    #[DataProvider('startingModelsThatDoNotCount')]
    public function testAStoredMapOfStartingModelsThatBreaksARuleGivesTheDefaultMapToo(string $raw): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultChatKey('EDU'));
        self::assertNull($rules->defaultChatKey('CORE'));
    }

    public function testAMapOfStartingModelsNamesAnyLevelAnAccountCanBeGivenAndAnEmptyMapNamesNone(): void
    {
        $named = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"core":" Test:Some-Model:chat ","NEW":"test:other:chat"}']);
        $none = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{}'], logger: $this->loggerNeverWarned());
        $nonePinned = $this->seatModelRules(env: [BillingSetting::SEAT_DEFAULT_CHAT->envVar() => '{}'], logger: $this->loggerNeverWarned());

        self::assertSame('test:some-model:chat', $named->defaultChatKey('CORE'));
        self::assertSame('test:other:chat', $named->defaultChatKey('new'), 'NEW can be named, as in the class map');
        self::assertNull($named->defaultChatKey('EDU'), 'the map is the whole map');
        self::assertNull($none->defaultChatKey('EDU'));
        self::assertNull($nonePinned->defaultChatKey('EDU'), 'an empty object is a map without entries, from the variable too');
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

    public function testAValueIsReadAgainOnceItIsAFewSecondsOld(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        // One warning for each time the broken map is read: at the start, and once it is five seconds old.
        $logger->expects(self::exactly(2))->method('warning');
        $clock = new MockClock('2030-01-01 12:00:00');
        $rules = $this->seatModelRules(env: [BillingSetting::SEAT_MODEL_CLASSES->envVar() => '{"EDU":[]}'], logger: $logger, clock: $clock);

        // A command that watches a mailbox for hours never comes back to the container.
        $rules->classesOf('EDU');
        $clock->sleep(SeatModelRules::KEEP_SECONDS - 1);
        $rules->classesOf('EDU');
        $clock->sleep(1);
        $rules->classesOf('EDU');
        $rules->classesOf('CORE');
    }

    public function testAnAnswerIsKeptAsLongAsTheSettingsItCameFrom(): void
    {
        $clock = new MockClock('2030-01-01 12:00:00');
        $rules = $this->seatModelRules(clock: $clock);
        $asked = 0;
        $compute = static function () use (&$asked): int {
            return ++$asked;
        };

        self::assertSame(1, $rules->remembered('account 7', $compute));
        self::assertSame(1, $rules->remembered('account 7', $compute), 'the second question costs nothing');
        self::assertSame(2, $rules->remembered('account 8', $compute), 'another key is another answer');
        $rules->reset();
        self::assertSame(3, $rules->remembered('account 7', $compute), 'forgotten with the settings at the reset');
        $clock->sleep(SeatModelRules::KEEP_SECONDS);
        self::assertSame(4, $rules->remembered('account 7', $compute), 'and when the settings are read again');
    }

    public function testAnAnswerThatIsNoModelIsKeptToo(): void
    {
        $rules = $this->seatModelRules();
        $asked = 0;
        $none = static function () use (&$asked): ?int {
            ++$asked;

            return null;
        };

        self::assertNull($rules->remembered('account 7', $none));
        self::assertNull($rules->remembered('account 7', $none));
        self::assertSame(1, $asked);
    }

    public function testAPinnedSwitchThatCannotBeReadMeansOffAndIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $rules = $this->seatModelRules(
            env: [BillingSetting::SEAT_MODEL_RULES->envVar() => 'maybe'],
            stored: [BillingSetting::SEAT_MODEL_RULES->value => 'true'],
            logger: $logger,
        );

        self::assertFalse($rules->active(), 'the stored "true" does not switch the rule on under a pin nobody can read');
        self::assertFalse($rules->active(), 'and it is read, and logged, once');
    }

    /** @return iterable<string, array{string, string}> */
    public static function keySpellings(): iterable
    {
        yield 'a colon inside the provider id' => ['ollama:gpt-oss:120b', 'ollama:gpt-oss-120b'];
        yield 'the same id written with a dash' => ['ollama:gpt-oss-120b', 'ollama:gpt-oss-120b'];
        yield 'a colon and the tag' => ['ollama:gpt-oss:120b:chat', 'ollama:gpt-oss-120b:chat'];
        yield 'a dash and the tag' => ['Ollama:gpt-oss-120b:chat', 'ollama:gpt-oss-120b:chat'];
        yield 'a last part that is no tag belongs to the id' => ['huggingface:moonshotai/Kimi-K2.6:deepinfra', 'huggingface:moonshotai/kimi-k2.6-deepinfra'];
        yield 'the id of a router, with the tag' => ['HuggingFace:moonshotai/Kimi-K2.6:deepinfra:chat', 'huggingface:moonshotai/kimi-k2.6-deepinfra:chat'];
        yield 'a vision tag' => ['openai:gpt-5.4:pic2text', 'openai:gpt-5.4:pic2text'];
        yield 'no colon in the id' => [' Google:Gemini-3.8-Flash ', 'google:gemini-3.8-flash'];
        yield 'an id that is a tag word stays the id' => ['test:chat', 'test:chat'];
    }

    #[DataProvider('keySpellings')]
    public function testAKeyIsComparedInOneForm(string $written, string $normal): void
    {
        self::assertSame($normal, SeatModelRules::normalKey($written));
    }

    public function testAStartingModelMayBeWrittenWithTheColonOfItsProviderId(): void
    {
        foreach (['ollama:gpt-oss:120b', 'ollama:gpt-oss-120b', 'ollama:gpt-oss:120b:chat', 'ollama:gpt-oss-120b:chat'] as $written) {
            $rules = $this->seatModelRules(
                stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode(['EDU' => $written])],
                logger: $this->loggerNeverWarned(),
            );

            self::assertStringStartsWith('ollama:gpt-oss-120b', (string) $rules->defaultChatKey('EDU'), $written);
        }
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
