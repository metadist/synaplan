<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\AccountLevel;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatModelRules;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

/**
 * What a setting of the seat rule has to be to count, beyond being
 * readable ({@see SeatModelRules}). A value that breaks a rule is ignored
 * as a whole and the default in code applies. So a typo in a values file
 * never opens every model to a seat and never closes every model.
 *
 * The defaults: the frontier services are `openai`, `anthropic`, `google`,
 * `meta` and `xai`; the plan setting names the plans their models started
 * on, `google:gemini-3.8-flash` for EDU among them; a model of a frontier
 * service it does not name is for PRO only; EDU starts on
 * `groq:openai/gpt-oss-120b:chat`.
 */
final class SeatModelRulesTest extends TestCase
{
    use SeatModelDoubles;

    private const DEFAULT_FRONTIER = ['openai', 'anthropic', 'google', 'meta', 'xai'];

    public function testWithNothingSetTheBigLabsAreFrontierServicesAndTheirModelsHaveTheirStartingPlans(): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::FRONTIER_SERVICES->value => '', BillingSetting::PLAN_MODELS->value => ''],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame(self::DEFAULT_FRONTIER, $rules->frontierServices());
        self::assertSame('EDU', $rules->planOf('Google', 'gemini-3.8-flash'));
        self::assertSame('CORE', $rules->planOf('OpenAI', 'gpt-6-sol'));
        self::assertSame('PRO', $rules->planOf('Anthropic', 'a-model-nobody-assigned'), 'a model of a frontier service that the setting does not name');
        self::assertNull($rules->planOf('Groq', 'openai/gpt-oss-120b'), 'the model EDU starts on belongs to a service every plan reaches');
    }

    public function testEveryModelTheDefaultPlanMapNamesBelongsToADefaultFrontierService(): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::FRONTIER_SERVICES->value => '', BillingSetting::PLAN_MODELS->value => ''],
            logger: $this->loggerNeverWarned(),
        );

        self::assertNotSame([], $rules->planModels());
        foreach ($rules->planModels() as $key => $plan) {
            self::assertContains(explode(':', $key)[0], $rules->frontierServices(), $key.' would have no plan: its service is open to every plan');
            self::assertContains($plan, ['EDU', 'CORE', 'PRO', SeatModelRules::NOT_OFFERED], $key);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function frontierServicesThatDoNotCount(): iterable
    {
        yield 'commas without a name, which would open every model' => [' , ,'];
        yield 'a semicolon where a comma belongs' => ['openai;anthropic'];
        yield 'a name with a slash' => ['lab,openai/azure'];
        yield 'a name with a colon' => ['lab:edu-model'];
        yield 'a name that starts with a dash' => ['-lab'];
        yield 'a wildcard' => ['*'];
        yield 'a JSON list' => ['["lab","house"]'];
    }

    #[DataProvider('frontierServicesThatDoNotCount')]
    public function testAFrontierServiceListThatBreaksARuleGivesTheDefaultList(string $raw): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::FRONTIER_SERVICES->envVar() => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame(self::DEFAULT_FRONTIER, $rules->frontierServices());
        self::assertSame('PRO', $rules->planOf('OpenAI', 'a-new-model'), 'not every model is open');
        self::assertNull($rules->planOf(self::OPEN_SERVICE, 'any-model'), 'and not every model is closed');
    }

    #[DataProvider('frontierServicesThatDoNotCount')]
    public function testAStoredFrontierServiceListThatBreaksARuleGivesTheDefaultListToo(string $raw): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::FRONTIER_SERVICES->value => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame(self::DEFAULT_FRONTIER, $rules->frontierServices());
        self::assertNull($rules->planOf(self::LAB, self::EDU_MODEL), 'the lab is not a frontier service of the default list');
    }

    public function testAFrontierServiceListThatBreaksARuleInTheVariableGivesTheDefaultNotTheStoredList(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::FRONTIER_SERVICES->envVar() => 'lab;house'],
            stored: [BillingSetting::FRONTIER_SERVICES->value => self::LAB],
        );

        self::assertSame(self::DEFAULT_FRONTIER, $rules->frontierServices(), 'the variable is readable text, so it is the value; it breaks a rule, so the default applies');
    }

    public function testThePinnedFrontierServicesWinOverTheStoredOnes(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::FRONTIER_SERVICES->envVar() => 'house'],
            stored: [BillingSetting::FRONTIER_SERVICES->value => self::LAB],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame(['house'], $rules->frontierServices());
        self::assertNull($rules->planOf(self::LAB, self::PRO_MODEL), 'the pinned list is the whole list: the lab is open');
        self::assertSame('PRO', $rules->planOf('house', 'house-model'));
    }

    /** A typo in a service name keeps the name, but the operator is told the catalog has no such service. */
    public function testAFrontierServiceNoModelHasIsKeptAndWarnedOf(): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::FRONTIER_SERVICES->value => 'openai,antropic'],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame(['openai', 'antropic'], $rules->frontierServices());
        self::assertSame(['openai', 'antropic'], $rules->frontierServices(), 'read once, warned once');
    }

    public function testFrontierServicesAreNamedInAnyCaseWithSpacesAndEachOnce(): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::FRONTIER_SERVICES->value => ' Lab , HOUSE,lab,, Hugging Face,x.ai_2 '],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame(['lab', 'house', 'huggingface', 'x.ai_2'], $rules->frontierServices());
        self::assertSame('EDU', $rules->planOf('LAB', self::EDU_MODEL), 'a row names its service in any case too');
        self::assertSame('PRO', $rules->planOf('HuggingFace', 'some-org/some-model'));
    }

    public function testAModelOfAFrontierServiceHasThePlanTheSettingNamesAndProOtherwise(): void
    {
        $rules = $this->seatModelRules(logger: $this->loggerNeverWarned());

        self::assertSame('EDU', $rules->planOf(self::LAB, self::EDU_MODEL));
        self::assertSame('CORE', $rules->planOf(self::LAB, self::CORE_MODEL));
        self::assertSame(SeatModelRules::NOT_OFFERED, $rules->planOf(self::LAB, self::NO_PLAN_MODEL));
        self::assertSame(SeatModelRules::UNASSIGNED_PLAN, $rules->planOf(self::LAB, self::PRO_MODEL), 'a new model never lands in a cheaper plan by itself');
        self::assertSame(SeatModelRules::UNASSIGNED_PLAN, $rules->planOf('house', 'house-model'), 'a frontier service without any model in the setting');
        self::assertSame('EDU', $rules->planOf('Lab', 'EDU-Model'), 'service and model id in any case');
    }

    public function testAModelOfAServiceThatIsNotAFrontierServiceHasNoPlanEvenWhenTheSettingNamesIt(): void
    {
        $rules = $this->seatModelRules(stored: [
            BillingSetting::PLAN_MODELS->value => '{"open:named":"NONE","lab:edu-model":"EDU"}',
        ]);

        self::assertNull($rules->planOf(self::OPEN_SERVICE, 'named'), 'every plan reaches the models of an open service');
        self::assertNull($rules->planOf(self::OPEN_SERVICE, 'not-named'));
    }

    public function testAPlanMapNamesModelsInTheNormalFormOfTheirKeyWithoutTheTagAndPlansInAnyCase(): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::PLAN_MODELS->value => (string) json_encode([
                ' Lab:GPT-OSS:120b:chat ' => 'core',
                'lab:Vision-One:pic2text' => ' Edu ',
                'lab:withdrawn' => 'none',
                'HuggingFace:moonshotai/Kimi-K2.6:deepinfra' => 'PRO',
            ])],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame([
            'lab:gpt-oss-120b' => 'CORE',
            'lab:vision-one' => 'EDU',
            'lab:withdrawn' => 'NONE',
            'huggingface:moonshotai/kimi-k2.6-deepinfra' => 'PRO',
        ], $rules->planModels());
        self::assertSame('CORE', $rules->planOf(self::LAB, 'gpt-oss:120b'), 'the colon of a provider id matches the dash of the key');
        self::assertSame('EDU', $rules->planOf(self::LAB, 'vision-one'), 'a key with a tag names the model in every tag');
    }

    public function testAPlanKeyFindsTheModelsOfAServiceWhateverSpellingOfItTheRowOrTheKeyUses(): void
    {
        $rules = $this->seatModelRules(
            stored: [
                BillingSetting::FRONTIER_SERVICES->value => 'huggingface',
                BillingSetting::PLAN_MODELS->value => (string) json_encode([
                    'huggingface:moonshotai/kimi-k2.6' => 'EDU',
                    'Hugging Face:qwen/qwen3' => 'CORE',
                ]),
            ],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame('EDU', $rules->planOf('Hugging Face', 'moonshotai/Kimi-K2.6'), 'a row that spells the service another way');
        self::assertSame('CORE', $rules->planOf('HuggingFace', 'qwen/qwen3'), 'a key that spells the service another way');
        self::assertSame('PRO', $rules->planOf('Hugging Face', 'deepseek/r2'), 'a model the setting does not name');
    }

    /** @return iterable<string, array{string}> */
    public static function planMapsThatDoNotCount(): iterable
    {
        yield 'a plan that does not exist' => ['{"lab:edu-model":"GOLD"}'];
        yield 'a plan that does not exist beside one that does' => ['{"lab:edu-model":"EDU","lab:core-model":"PREMIUM"}'];
        yield 'a level that is no seat' => ['{"lab:edu-model":"TEAM"}'];
        yield 'NEW, which is no plan' => ['{"lab:edu-model":"NEW"}'];
        yield 'ADMIN, which is no plan' => ['{"lab:edu-model":"ADMIN"}'];
        yield 'an empty plan' => ['{"lab:edu-model":""}'];
        yield 'a plan that is no text' => ['{"lab:edu-model":1}'];
        yield 'a plan that is a list' => ['{"lab:edu-model":["EDU"]}'];
        yield 'a plan that is an object' => ['{"lab:edu-model":{"plan":"EDU"}}'];
        yield 'a key that is no catalog key' => ['{"edu-model":"EDU"}'];
        yield 'a key without a model id' => ['{"lab:":"EDU"}'];
        yield 'a key without a service' => ['{":edu-model":"EDU"}'];
        yield 'a key that is a number' => ['{"0":"EDU"}'];
        yield 'a list where an object belongs' => ['["lab:edu-model"]'];
        yield 'a list of objects' => ['[{"lab:edu-model":"EDU"}]'];
        yield 'an empty list, which is no empty map' => ['[]'];
    }

    #[DataProvider('planMapsThatDoNotCount')]
    public function testAPlanMapThatBreaksARuleGivesTheDefaultMap(string $raw): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::PLAN_MODELS->envVar() => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame(self::defaultPlanModels(), $rules->planModels());
        self::assertSame('PRO', $rules->planOf(self::LAB, self::EDU_MODEL), 'the readable half of a broken map is not used either, and the model is not opened');
        self::assertSame('PRO', $rules->planOf(self::LAB, self::NO_PLAN_MODEL));
    }

    #[DataProvider('planMapsThatDoNotCount')]
    public function testAStoredPlanMapThatBreaksARuleGivesTheDefaultMapToo(string $raw): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::PLAN_MODELS->value => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertSame(self::defaultPlanModels(), $rules->planModels());
        self::assertSame('EDU', $rules->planModels()['google:gemini-3.8-flash']);
    }

    public function testAnEmptyPlanMapLeavesEveryModelOfAFrontierServiceToPro(): void
    {
        $stored = $this->seatModelRules(stored: [BillingSetting::PLAN_MODELS->value => '{}'], logger: $this->loggerNeverWarned());
        $pinned = $this->seatModelRules(env: [BillingSetting::PLAN_MODELS->envVar() => ' {} '], logger: $this->loggerNeverWarned());

        foreach ([$stored, $pinned] as $rules) {
            self::assertSame([], $rules->planModels(), 'an empty object is a map without entries, from the variable too');
            self::assertSame('PRO', $rules->planOf(self::LAB, self::EDU_MODEL));
            self::assertSame('PRO', $rules->planOf(self::LAB, self::NO_PLAN_MODEL));
            self::assertNull($rules->planOf(self::OPEN_SERVICE, 'any-model'));
        }
    }

    public function testThePinnedPlanMapIsTheWholeMapAndWinsOverTheStoredOne(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::PLAN_MODELS->envVar() => '{"lab:pro-model":"EDU"}'],
            stored: [BillingSetting::PLAN_MODELS->value => self::LAB_PLANS],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame('EDU', $rules->planOf(self::LAB, self::PRO_MODEL));
        self::assertSame('PRO', $rules->planOf(self::LAB, self::EDU_MODEL), 'a model only the stored map names');
    }

    public function testAPlanMapThatBreaksARuleInTheVariableGivesTheDefaultNotTheStoredMap(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::PLAN_MODELS->envVar() => '{"lab:edu-model":"GOLD"}'],
            stored: [BillingSetting::PLAN_MODELS->value => '{"lab:edu-model":"EDU"}'],
        );

        self::assertSame('PRO', $rules->planOf(self::LAB, self::EDU_MODEL), 'the variable is readable JSON, so it is the value; it breaks a rule, so the default applies');
    }

    public function testAVariableThatIsNoJsonFallsBackToTheStoredMap(): void
    {
        $rules = $this->seatModelRules(
            env: [BillingSetting::PLAN_MODELS->envVar() => '{broken'],
            stored: [BillingSetting::PLAN_MODELS->value => '{"lab:pro-model":"CORE"}'],
        );

        self::assertSame('CORE', $rules->planOf(self::LAB, self::PRO_MODEL), 'the next source that can be read applies');
    }

    public function testAListInTheVariableIsItsValueAndTheStoredMapIsNotAsked(): void
    {
        $rules = $this->seatModelRules(
            env: [
                BillingSetting::PLAN_MODELS->envVar() => '[]',
                BillingSetting::SEAT_DEFAULT_CHAT->envVar() => '[]',
            ],
            stored: [
                BillingSetting::PLAN_MODELS->value => '{"lab:pro-model":"EDU"}',
                BillingSetting::SEAT_DEFAULT_CHAT->value => '{"EDU":"test:other:chat"}',
            ],
        );

        self::assertSame('PRO', $rules->planOf(self::LAB, self::PRO_MODEL), 'a list is readable JSON, so it is the value; it is no map, so the default applies');
        self::assertSame(self::defaultPlanModels(), $rules->planModels());
        self::assertNull($rules->defaultChatKey('EDU'), 'the default of the older setting names no level');
        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultKey('EDU', 'CHAT'), 'so the chat model of the level comes from the map of starting models');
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

        self::assertNull($rules->defaultChatKey('EDU'), 'the default map names no level');
        self::assertNull($rules->defaultChatKey('CORE'), 'the readable half of a broken map is not used either');
        self::assertNull($rules->defaultChatKey('ADMIN'), 'no value gives an administrator a starting model of the seat rule');
        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultKey('EDU', 'CHAT'), 'the chat model of a level then is the one of the map of starting models');
    }

    #[DataProvider('startingModelsThatDoNotCount')]
    public function testAStoredMapOfStartingModelsThatBreaksARuleGivesTheDefaultMapToo(string $raw): void
    {
        $rules = $this->seatModelRules(
            stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => $raw],
            logger: $this->loggerWarnedOnce(),
        );

        self::assertNull($rules->defaultChatKey('EDU'));
        self::assertNull($rules->defaultChatKey('CORE'));
        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultKey('EDU', 'CHAT'));
    }

    public function testAMapOfStartingModelsNamesAnyLevelAnAccountCanBeGivenAndAnEmptyMapNamesNone(): void
    {
        $named = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"core":" Test:Some-Model:chat ","NEW":"test:other:chat"}']);
        $none = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{}'], logger: $this->loggerNeverWarned());
        $nonePinned = $this->seatModelRules(env: [BillingSetting::SEAT_DEFAULT_CHAT->envVar() => '{}'], logger: $this->loggerNeverWarned());

        self::assertSame('test:some-model:chat', $named->defaultChatKey('CORE'));
        self::assertSame('test:other:chat', $named->defaultChatKey('new'), 'NEW can be named too');
        self::assertNull($named->defaultChatKey('EDU'), 'the map is the whole map');
        self::assertNull($none->defaultChatKey('EDU'));
        self::assertNull($nonePinned->defaultChatKey('EDU'), 'an empty object is a map without entries, from the variable too');
    }

    public function testEachPackageStartsOnItsOwnModelsUnlessASettingSaysOtherwise(): void
    {
        $rules = $this->seatModelRules(logger: $this->loggerNeverWarned());

        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultKey('EDU', 'CHAT'));
        self::assertSame('openai:gpt-6.1-terra:chat', $rules->defaultKey('core', 'chat'), 'level and capability in any case');
        self::assertSame('anthropic:claude-opus-5-6:chat', $rules->defaultKey('PRO', 'CHAT'));
        foreach (AccountLevel::SEATS as $level) {
            self::assertTrue($rules->namesDefaultsFor($level), $level);
            foreach (['CHAT', 'ANALYZE', 'PIC2TEXT', 'TEXT2PIC', 'PIC2PIC', 'TEXT2VID', 'IMG2VID', 'TEXT2SOUND', 'SOUND2TEXT'] as $capability) {
                self::assertNotNull($rules->defaultKey($level, $capability), $level.' '.$capability);
            }
            foreach (['SORT', 'MEM', 'VECTORIZE', 'VOICE_LIVE', 'TOOLS'] as $capability) {
                self::assertNull($rules->defaultKey($level, $capability), $level.' '.$capability);
            }
        }
        foreach (array_diff(AccountLevel::ASSIGNABLE, AccountLevel::SEATS) as $level) {
            self::assertFalse($rules->namesDefaultsFor($level), $level.' starts on the defaults of the installation');
            self::assertNull($rules->defaultKey($level, 'CHAT'), $level);
        }
    }

    public function testNoLevelIsGivenAStartingModelForSortingMemoryEmbeddingOrLiveVoice(): void
    {
        $capabilities = SeatModelRules::startingCapabilities();

        // A live voice session reads its stored default itself, so a model named for it would never run.
        self::assertSame([], array_intersect(['SORT', 'MEM', 'VECTORIZE', 'VOICE_LIVE'], $capabilities));
        self::assertSame(['CHAT', 'PIC2TEXT', 'TEXT2PIC', 'PIC2PIC', 'TEXT2VID', 'IMG2VID', 'SOUND2TEXT', 'TEXT2SOUND', 'ANALYZE'], $capabilities);
    }

    public function testTheStoredMapOfStartingModelsIsTheWholeMapAndThePinWinsOverIt(): void
    {
        $stored = $this->seatModelRules(
            stored: [BillingSetting::SEAT_DEFAULT_MODELS->value => '{"team":{"chat":" Test:Some-Model:chat ","Text2Pic":"test:image:text2pic"},"EDU":{}}'],
            logger: $this->loggerNeverWarned(),
        );
        $pinned = $this->seatModelRules(
            env: [BillingSetting::SEAT_DEFAULT_MODELS->envVar() => '{"CORE":{"CHAT":"test:pinned:chat"}}'],
            stored: [BillingSetting::SEAT_DEFAULT_MODELS->value => '{"CORE":{"CHAT":"test:stored:chat"},"PRO":{"CHAT":"test:stored:chat"}}'],
            logger: $this->loggerNeverWarned(),
        );

        self::assertSame(['TEAM' => ['CHAT' => 'test:some-model:chat', 'TEXT2PIC' => 'test:image:text2pic'], 'EDU' => []], $stored->defaultModels());
        self::assertTrue($stored->namesDefaultsFor('TEAM'), 'any level an account can be given can be named');
        self::assertFalse($stored->namesDefaultsFor('EDU'), 'a level with an empty object has no starting models');
        self::assertNull($stored->defaultKey('PRO', 'CHAT'), 'the map is the whole map');
        self::assertSame('test:pinned:chat', $pinned->defaultKey('CORE', 'CHAT'));
        self::assertNull($pinned->defaultKey('PRO', 'CHAT'), 'a level only the stored map names');
    }

    public function testAnEmptyMapOfStartingModelsGivesNoLevelModelsOfItsOwn(): void
    {
        foreach ([['stored' => [BillingSetting::SEAT_DEFAULT_MODELS->value => '{}']], ['env' => [BillingSetting::SEAT_DEFAULT_MODELS->envVar() => '{}']]] as $source) {
            $rules = $this->seatModelRules(...$source, logger: $this->loggerNeverWarned());

            self::assertSame([], $rules->defaultModels());
            foreach (AccountLevel::SEATS as $level) {
                self::assertFalse($rules->namesDefaultsFor($level), $level);
            }
        }
    }

    public function testTheOlderChatSettingStillNamesTheChatModelOfItsLevels(): void
    {
        $rules = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"EDU":"test:older:chat","TEAM":"test:team:chat"}']);

        self::assertSame('test:older:chat', $rules->defaultKey('EDU', 'CHAT'), 'a level named there starts its chat on that model');
        self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultKey('EDU', 'ANALYZE'), 'only its chat');
        self::assertSame('openai:gpt-6.1-terra:chat', $rules->defaultKey('CORE', 'CHAT'), 'a level it does not name keeps the model of the map');
        self::assertSame('test:team:chat', $rules->defaultKey('TEAM', 'CHAT'));
        self::assertTrue($rules->namesDefaultsFor('TEAM'));
    }

    /** @return iterable<string, array{string}> */
    public static function mapsOfStartingModelsThatDoNotCount(): iterable
    {
        yield 'a level that does not exist' => ['{"GOLD":{"CHAT":"test:some-model:chat"}}'];
        yield 'ADMIN, which starts on the defaults of the installation' => ['{"ADMIN":{"CHAT":"test:some-model:chat"}}'];
        yield 'a level named with a key, as the older setting is written' => ['{"EDU":"test:some-model:chat"}'];
        yield 'a list under a level' => ['{"EDU":["test:some-model:chat"]}'];
        yield 'an empty list under a level' => ['{"EDU":[]}'];
        yield 'a capability that does not exist' => ['{"EDU":{"TALK":"test:some-model:chat"}}'];
        yield 'sorting, which no level is given a model for' => ['{"EDU":{"SORT":"test:some-model:chat"}}'];
        yield 'live voice, which reads its stored default itself' => ['{"EDU":{"VOICE_LIVE":"test:some-model:chat"}}'];
        yield 'the embedding model, which is one for the installation' => ['{"EDU":{"CHAT":"test:some-model:chat","VECTORIZE":"test:embed:vectorize"}}'];
        yield 'a key that is no catalog key' => ['{"EDU":{"CHAT":"some-model"}}'];
        yield 'a key that is no text' => ['{"EDU":{"CHAT":76}}'];
        yield 'a broken level beside a readable one' => ['{"CORE":{"CHAT":"test:some-model:chat"},"EDU":{"CHAT":""}}'];
        yield 'a list where an object belongs' => ['[{"EDU":{"CHAT":"test:some-model:chat"}}]'];
        yield 'an empty list, which is no empty map' => ['[]'];
    }

    #[DataProvider('mapsOfStartingModelsThatDoNotCount')]
    public function testAMapOfStartingModelsThatBreaksARuleGivesTheModelsOfThePackages(string $raw): void
    {
        foreach ([['stored' => [BillingSetting::SEAT_DEFAULT_MODELS->value => $raw]], ['env' => [BillingSetting::SEAT_DEFAULT_MODELS->envVar() => $raw]]] as $source) {
            $rules = $this->seatModelRules(...$source, logger: $this->loggerWarnedOnce());

            self::assertSame('groq:openai/gpt-oss-120b:chat', $rules->defaultKey('EDU', 'CHAT'));
            self::assertSame('openai:gpt-6.1-terra:chat', $rules->defaultKey('CORE', 'CHAT'), 'the readable half of a broken map is not used either');
            // Asked again in the same request: the warning is not repeated.
            self::assertSame('anthropic:claude-opus-5-6:chat', $rules->defaultKey('PRO', 'CHAT'));
        }
    }

    public function testALevelStartsOnItsModelsWhereverPlansAreSoldWhateverTheSwitchSays(): void
    {
        self::assertTrue($this->seatModelRules()->defaultsAct());
        self::assertTrue($this->seatModelRules(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false'])->defaultsAct(), 'the switch limits the seats, not their starting models');
        self::assertFalse($this->seatModelRules(billing: false)->defaultsAct(), 'no Stripe billing, no levels to tell apart');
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
        // One warning for each time a broken value is read: once, and once more after the reset.
        $logger->expects(self::exactly(4))->method('warning');
        $rules = $this->seatModelRules(
            env: [
                BillingSetting::FRONTIER_SERVICES->envVar() => 'lab;house',
                BillingSetting::PLAN_MODELS->envVar() => '{"lab:edu-model":"GOLD"}',
            ],
            logger: $logger,
        );

        $rules->planOf('openai', 'one');
        $rules->planOf('openai', 'two');
        $rules->planModels();
        $rules->frontierServices();
        // The container does this between two requests and between two worker jobs.
        $rules->reset();
        $rules->planOf('openai', 'one');
    }

    public function testAValueIsReadAgainOnceItIsAFewSecondsOld(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        // One warning for each time the broken map is read: at the start, and once it is five seconds old.
        $logger->expects(self::exactly(2))->method('warning');
        $clock = new MockClock('2030-01-01 12:00:00');
        $rules = $this->seatModelRules(env: [BillingSetting::PLAN_MODELS->envVar() => '{"lab:edu-model":"GOLD"}'], logger: $logger, clock: $clock);

        // A command that watches a mailbox for hours never comes back to the container.
        $rules->planOf(self::LAB, self::EDU_MODEL);
        $clock->sleep(SeatModelRules::KEEP_SECONDS - 1);
        $rules->planOf(self::LAB, self::EDU_MODEL);
        $clock->sleep(1);
        $rules->planOf(self::LAB, self::EDU_MODEL);
        $rules->planOf(self::LAB, self::CORE_MODEL);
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

    /** @return array<string, string> the plan map in code, as the rule reads it */
    private static function defaultPlanModels(): array
    {
        $decoded = json_decode(BillingSetting::PLAN_MODELS->default(), true);
        self::assertIsArray($decoded);

        return $decoded;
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
