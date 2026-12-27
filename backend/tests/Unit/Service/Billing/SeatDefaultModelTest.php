<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatDefaultModel;
use App\Service\Billing\SeatModelRules;
use App\Service\Config\LayeredConfigResolver;
use App\Tests\Support\CatalogKeyModels;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The model a level starts on: the person's choice or the default of their
 * group if the seat reaches it, the model the operator named for the level
 * if it can answer, the default of the installation if allowed, and for a
 * chat on a seat the rule limits the cheapest chat model the seat reaches.
 *
 * A new EDU account chats on `groq:openai/gpt-oss-120b`. Groq is no
 * frontier service, so every seat reaches its models. Without the Groq key
 * the next rule applies. Nothing is stored for the account, so the class
 * under test holds nothing it could write with.
 *
 * Unless a test stores its own, the one starting model there is is the
 * chat model of EDU ({@see EDU_CHAT_ONLY}), and the model rule limits the
 * seats.
 *
 * The rows are built here. The plan of a lab model is the one {@see PLANS}
 * names, or PRO when it names none; the models of the open service are
 * open to every plan. The prices only order the search for the cheapest
 * model, and the cheapest rows are deliberately of the higher plans.
 */
final class SeatDefaultModelTest extends TestCase
{
    use SeatModelDoubles;

    private const ACCOUNT = 7;

    private const SEAT_DEFAULT = 76;
    private const EDU_CHEAP = 10;
    private const EDU_DEAR = 11;
    private const CORE = 20;
    private const PRO = 30;
    private const PRO_CHEAP = 31;
    private const NOT_OFFERED = 32;
    private const FREE = 40;
    private const UNPRICED = 41;
    private const HIDDEN_EDU = 42;
    private const EMBEDDING = 60;
    private const PICTURE_READER = 61;
    private const IMAGE = 62;
    private const IMAGE_EDITOR = 63;
    private const FILM = 64;
    private const ANIMATION = 65;
    private const OPEN_READER = 66;

    /** The starting models of the tests that name none: EDU chats on the Groq model, and nothing else is named. */
    private const EDU_CHAT_ONLY = '{"EDU":{"CHAT":"groq:openai/gpt-oss-120b:chat"}}';

    /** A whole set for EDU and one model for CORE and TEAM. The picture reader of the lab is no model of any plan, so only PRO reaches it. */
    private const SETS = '{"EDU":{"CHAT":"groq:openai/gpt-oss-120b:chat","ANALYZE":"lab:edu-model","PIC2TEXT":"open:reader-two:pic2text","TEXT2PIC":"lab:image-one:text2pic","PIC2PIC":"lab:image-two:text2pic","TEXT2VID":"lab:film-one:text2vid","IMG2VID":"lab:animate-one:text2vid"},"CORE":{"PIC2TEXT":"lab:reader-one:pic2text"},"TEAM":{"TEXT2PIC":"lab:image-one:text2pic"}}';

    /** The plans of the lab's models in this test: two EDU models a person can pick, one they cannot, one CORE model, one offered to no plan. */
    private const PLANS = '{"lab:edu-cheap":"EDU","lab:edu-model":"EDU","lab:hidden-edu":"EDU","lab:core-model":"CORE","lab:offered-to-none":"NONE"}';

    /** The catalog keys the catalog of this test knows, and the row each names. */
    private const CATALOG = [
        'groq:openai/gpt-oss-120b:chat' => self::SEAT_DEFAULT,
        'lab:embed-one:vectorize' => self::EMBEDDING,
        'lab:embed-one' => self::EMBEDDING,
        'lab:reader-one:pic2text' => self::PICTURE_READER,
        'lab:image-one:text2pic' => self::IMAGE,
        'lab:image-two:text2pic' => self::IMAGE_EDITOR,
        'lab:film-one:text2vid' => self::FILM,
        'lab:animate-one:text2vid' => self::ANIMATION,
    ];

    /** @var array<int, Model> */
    private array $rows = [];

    protected function setUp(): void
    {
        $this->rows = [
            self::SEAT_DEFAULT => self::modelRow('openai/gpt-oss-120b', 'chat', 'groq', 0.71),
            self::EDU_CHEAP => self::modelRow('edu-cheap', priceOut: 0.2),
            self::EDU_DEAR => self::modelRow(self::EDU_MODEL, priceOut: 0.9),
            self::CORE => self::modelRow(self::CORE_MODEL, priceOut: 5.0),
            self::PRO => self::modelRow(self::PRO_MODEL, priceOut: 25.0),
            // Cheaper than every EDU model: the plan, not the price, says who reaches a model.
            self::PRO_CHEAP => self::modelRow('pro-cheap', priceOut: 0.1),
            self::NOT_OFFERED => self::modelRow(self::NO_PLAN_MODEL, priceOut: 0.05),
            // Every seat reaches these two, but neither is ever the "cheapest".
            self::FREE => self::modelRow('free-one', 'chat', self::OPEN_SERVICE, 0.0),
            self::UNPRICED => self::modelRow('unpriced-one', 'chat', self::OPEN_SERVICE, 0.1)->setJson(['meta' => ['import' => ['priceKnown' => false]]]),
            // Cheaper than every other EDU row, but not a row a person can pick.
            self::HIDDEN_EDU => self::modelRow('hidden-edu', priceOut: 0.03)->setSelectable(0),
            // Rows of the catalog that are no chat rows.
            self::EMBEDDING => self::modelRow('embed-one', 'vectorize', priceOut: 0.02),
            self::PICTURE_READER => self::modelRow('reader-one', 'pic2text', priceOut: 0.3),
            self::IMAGE => self::modelRow('image-one', 'text2pic', priceOut: 0.04),
            self::IMAGE_EDITOR => self::modelRow('image-two', 'text2pic', priceOut: 0.05)->setJson(['features' => ['pic2pic']]),
            self::FILM => self::modelRow('film-one', 'text2vid', priceOut: 0.07),
            // Shares the tag of text-to-video and needs a picture to start from.
            self::ANIMATION => self::modelRow('animate-one', 'text2vid', priceOut: 1.25)->setJson(['features' => ['image2video']]),
            // Added at runtime: no key of the catalog names it.
            self::OPEN_READER => self::modelRow('reader-two', 'pic2text', self::OPEN_SERVICE, 0.5),
        ];
        foreach ($this->rows as $id => $row) {
            (new \ReflectionProperty(Model::class, 'id'))->setValue($row, $id);
        }
    }

    public function testANewEduAccountStartsOnTheModelOfItsSeat(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::PRO]));
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::EDU_DEAR]), 'also before a default of the installation the seat reaches');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: []));
    }

    public function testWithoutTheGroqKeyTheDefaultOfTheInstallationAppliesWhenTheSeatReachesIt(): void
    {
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::EDU_DEAR], unusable: [self::SEAT_DEFAULT]));
    }

    public function testWithoutTheGroqKeyAndWithADefaultTheSeatDoesNotReachTheCheapestModelOfItsPlanApplies(): void
    {
        self::assertSame(self::EDU_CHEAP, $this->pick('EDU', configured: [(string) self::PRO], unusable: [self::SEAT_DEFAULT]), 'not the cheaper PRO model, not the model no plan offers');
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::PRO], unusable: [self::SEAT_DEFAULT, self::EDU_CHEAP]), 'the next cheapest when the cheapest cannot answer');
    }

    public function testThePersonsOwnChoiceComesFirstWhenTheSeatReachesIt(): void
    {
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::EDU_DEAR, (string) self::PRO], source: 'user'));
        self::assertSame(self::FREE, $this->pick('EDU', configured: [(string) self::FREE], source: 'user'), 'a model of a service that is no frontier service is in every plan');
    }

    public function testAChoiceTheSeatDoesNotReachIsSkippedForTheModelOfTheSeat(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::PRO, (string) self::EDU_DEAR], source: 'user'));
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::CORE, (string) self::EDU_DEAR], source: 'user'), 'a CORE model is above an EDU seat');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: ['no-such:model', (string) self::EDU_DEAR], source: 'user'), 'a stored choice that names no model is not replaced by the next stored value');
    }

    public function testALockedDefaultComesFirstAndOnlyTheSeatCanRefuseIt(): void
    {
        // The allow-list of the account holds the model of the seat and nothing else.
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::EDU_DEAR], locked: true, allowList: [self::SEAT_DEFAULT]), 'a lock reaches past the allow-list');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::PRO], locked: true), 'a lock does not reach past the seat');
    }

    public function testAPinnedDefaultOfTheInstallationComesFirstWhenTheSeatReachesIt(): void
    {
        // A pin is the one configured value: nothing of the person or of an admin stands beside it.
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::EDU_DEAR], source: 'environment'), 'the operator pinned it, so it is used before the model of the level');
        self::assertSame(self::CORE, $this->pick('CORE', configured: [(string) self::CORE], source: 'environment'));
        self::assertSame(self::PRO, $this->pick('PRO', configured: [(string) self::PRO], source: 'environment'));
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::EDU_DEAR], source: 'admin'), 'a stored default of the installation still comes after the model of the level');
    }

    public function testAPinnedDefaultTheSeatDoesNotReachGivesWayToTheModelOfTheSeat(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::PRO], source: 'environment'), 'a pin does not reach past the seat');
        self::assertSame(self::EDU_CHEAP, $this->pick('EDU', configured: [(string) self::PRO], source: 'environment', unusable: [self::SEAT_DEFAULT]), 'and the order goes on as without the pin');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::EDU_DEAR], source: 'environment', unusable: [self::EDU_DEAR]), 'a pinned model without a usable provider is passed over too');
    }

    public function testWithoutTheRuleAPinIsReachedByEverySeat(): void
    {
        $ruleOff = [BillingSetting::SEAT_MODEL_RULES->value => 'false'];

        self::assertSame(self::PRO, $this->pick('EDU', configured: [(string) self::PRO], source: 'environment', stored: $ruleOff), 'no seat is limited, so the pin comes first as it does for a model the seat reaches');
        self::assertNull($this->pick('EDU', configured: [(string) self::PRO], source: 'environment', billing: false));
        self::assertNull($this->pick('TEAM', configured: [(string) self::PRO], source: 'environment'), 'a level without a model of its own is left to the caller, which uses the pin as before');
    }

    public function testTheDefaultOfTheGroupOfThePersonComesBeforeTheModelOfTheLevel(): void
    {
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::EDU_DEAR, (string) self::PRO], source: 'group'));
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::PRO, (string) self::EDU_DEAR], source: 'group'), 'a group default the seat does not reach gives way to the model of the level');
    }

    public function testAGroupAllowListNarrowsEveryStep(): void
    {
        self::assertSame(self::EDU_CHEAP, $this->pick('EDU', configured: [(string) self::EDU_DEAR], allowList: [self::EDU_CHEAP, self::PRO_CHEAP]), 'neither the model of the seat nor the default of the installation is on the list');
        self::assertNull($this->pick('EDU', configured: [], allowList: [self::PRO, self::PRO_CHEAP]), 'nothing the seat reaches is on the list: the caller goes on as before');
    }

    public function testCoreHasNoModelOfItsOwnAndKeepsADefaultItReaches(): void
    {
        self::assertSame(self::CORE, $this->pick('CORE', configured: [(string) self::CORE]));
        self::assertSame(self::EDU_DEAR, $this->pick('CORE', configured: [(string) self::EDU_DEAR]), 'a CORE seat reaches the EDU models too');
        self::assertSame(self::EDU_CHEAP, $this->pick('CORE', configured: [(string) self::PRO]), 'the cheapest model the seat reaches, not a cheaper one above its plan and not a row without a price');
    }

    public function testTheCheapestModelIsOneAPersonCanPickWithAKnownPriceInThePlanOfTheSeat(): void
    {
        $withoutEdu = [self::EDU_CHEAP, self::EDU_DEAR, self::SEAT_DEFAULT];

        self::assertSame(self::CORE, $this->pick('CORE', configured: [], unusable: $withoutEdu), 'not the free row, not the row without a price, not the hidden row, not a PRO row, not a row no plan offers');
    }

    public function testAProSeatKeepsTheModelsOfEveryPlanAndGetsTheCheapestWhenNothingElseCanAnswer(): void
    {
        self::assertSame(self::PRO, $this->pick('PRO', configured: [(string) self::PRO]), 'a PRO seat reaches a model the setting does not name');
        self::assertSame(self::EDU_DEAR, $this->pick('PRO', configured: [(string) self::EDU_DEAR]), 'and the models of the cheaper plans');
        self::assertSame(self::PRO_CHEAP, $this->pick('PRO', configured: [(string) self::PRO], unusable: [self::PRO]), 'the cheapest model the seat reaches answers');
    }

    public function testAModelNoPlanOffersIsReachedByNoSeat(): void
    {
        // The person chose it, and it is the cheapest row: each seat goes on to the cheapest model of its plan.
        foreach (['EDU' => self::EDU_CHEAP, 'CORE' => self::EDU_CHEAP, 'PRO' => self::PRO_CHEAP] as $level => $expected) {
            self::assertSame($expected, $this->pick($level, configured: [(string) self::NOT_OFFERED], source: 'user', unusable: [self::SEAT_DEFAULT]), $level);
        }
        self::assertSame(self::NOT_OFFERED, $this->pick('TEAM', configured: [(string) self::NOT_OFFERED], source: 'user', stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"TEAM":"lab:offered-to-none"}']), 'a level without a limit is not refused it');
    }

    public function testALevelWithoutALimitAndWithoutAModelOfItsOwnIsLeftAlone(): void
    {
        foreach (['NEW', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'] as $level) {
            self::assertNull($this->pick($level, configured: [(string) self::PRO]), $level);
        }
    }

    public function testAnAccountThatChangesItsPlanGetsTheDefaultOfTheNewLevelAtOnce(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::PRO]));
        // Nothing was stored for the account, so on PRO the configured default applies again.
        self::assertSame(self::PRO, $this->pick('PRO', configured: [(string) self::PRO]));
    }

    public function testWithoutTheRuleALevelStillStartsOnItsModelAndReachesEveryOther(): void
    {
        $ruleOff = [BillingSetting::SEAT_MODEL_RULES->value => 'false'];

        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::PRO], stored: $ruleOff));
        self::assertSame(self::PRO, $this->pick('EDU', configured: [(string) self::PRO], source: 'user', stored: $ruleOff), 'the person may choose any model');
        self::assertSame(self::PRO, $this->pick('EDU', configured: [(string) self::PRO], unusable: [self::SEAT_DEFAULT], stored: $ruleOff), 'the default of the installation answers when the model of the level cannot');
        self::assertNull($this->pick('EDU', configured: [], unusable: [self::SEAT_DEFAULT], stored: $ruleOff), 'no "cheapest" model without a limit: the caller goes on to the first usable one');
        self::assertNull($this->pick('CORE', configured: [(string) self::PRO], stored: $ruleOff), 'a level without a model of its own is left alone');
    }

    public function testWithoutBillingOrWithoutAnAccountNothingIsPicked(): void
    {
        self::assertNull($this->pick('EDU', configured: [(string) self::PRO], billing: false));
        self::assertNull($this->pick('EDU', configured: [(string) self::PRO], userId: null), 'a caller without an account has no level');
    }

    public function testACapabilityTheLevelNamesNoModelForIsLeftToTheCaller(): void
    {
        foreach (['SORT', 'MEM', 'VECTORIZE', 'VOICE_LIVE', 'TOOLS', 'SUMMARIZE', 'PLAN'] as $capability) {
            self::assertNull($this->pick('EDU', configured: [(string) self::PRO], capability: $capability, stored: [BillingSetting::SEAT_DEFAULT_MODELS->value => self::SETS]), $capability.' has no starting model on any level');
        }
        foreach (['ANALYZE', 'PIC2TEXT', 'TEXT2PIC', 'SOUND2TEXT'] as $capability) {
            self::assertNull($this->pick('EDU', configured: [(string) self::PRO], capability: $capability), $capability.': the level names a chat model only, and only a chat has a cheapest model');
        }
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [], capability: 'chat'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function startingModelsOfEdu(): iterable
    {
        yield 'CHAT' => ['CHAT', self::SEAT_DEFAULT];
        yield 'ANALYZE, a chat row named without its tag' => ['ANALYZE', self::EDU_DEAR];
        yield 'PIC2TEXT, a row added at runtime' => ['PIC2TEXT', self::OPEN_READER];
        yield 'TEXT2PIC' => ['TEXT2PIC', self::IMAGE];
        yield 'PIC2PIC, an image row that edits pictures' => ['PIC2PIC', self::IMAGE_EDITOR];
        yield 'TEXT2VID' => ['TEXT2VID', self::FILM];
        yield 'IMG2VID, a video row that starts from a picture' => ['IMG2VID', self::ANIMATION];
    }

    #[DataProvider('startingModelsOfEdu')]
    public function testALevelStartsOnItsModelForEveryCapabilityTheSettingNames(string $capability, int $expected): void
    {
        $sets = [BillingSetting::SEAT_DEFAULT_MODELS->value => self::SETS];

        foreach (['true', 'false'] as $rule) {
            $stored = $sets + [BillingSetting::SEAT_MODEL_RULES->value => $rule];

            self::assertSame($expected, $this->pick('EDU', configured: [(string) self::PRO], capability: $capability, stored: $stored, logger: $this->loggerNeverWarned()), 'rule '.$rule);
            self::assertSame($expected, $this->pick('EDU', configured: [(string) self::PRO], capability: strtolower($capability), stored: $stored), 'the capability in lower case, rule '.$rule);
            self::assertSame($expected, $this->packageModel('EDU', $capability, $stored), 'the page reads the same row, rule '.$rule);
        }
    }

    public function testTheModelOfTheLevelIsTheConfiguredDefaultUntilSomebodyDecidesAnother(): void
    {
        $sets = [BillingSetting::SEAT_DEFAULT_MODELS->value => self::SETS];
        $installation = [(string) self::IMAGE_EDITOR];

        self::assertSame(self::IMAGE, $this->pick('EDU', $installation, capability: 'TEXT2PIC', stored: $sets, binding: true), 'it comes before the default of the installation');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [], binding: true), 'a chat, with no stored default at all');
        self::assertSame(self::IMAGE_EDITOR, $this->pick('EDU', $installation, capability: 'TEXT2PIC', successors: [self::IMAGE => self::IMAGE_EDITOR], stored: $sets, binding: true), 'its successor answers for it');
        self::assertNull($this->pick('EDU', $installation, source: 'user', capability: 'TEXT2PIC', stored: $sets, binding: true), 'the person chose a model: the stored defaults say what is configured');
        self::assertNull($this->pick('EDU', $installation, source: 'group', capability: 'TEXT2PIC', stored: $sets, binding: true), 'so does the default of their group');
        self::assertNull($this->pick('EDU', $installation, locked: true, capability: 'TEXT2PIC', stored: $sets, binding: true), 'and a default an admin locked');
        self::assertNull($this->pick('EDU', $installation, capability: 'TEXT2PIC', allowList: [self::IMAGE_EDITOR], stored: $sets, binding: true), 'the group of the person does not allow it');
        self::assertNull($this->pick('PRO', $installation, capability: 'TEXT2PIC', stored: $sets, binding: true), 'the level names no model for the capability');
        self::assertNull($this->pick('EDU', $installation, capability: 'TEXT2PIC', stored: $sets, billing: false, binding: true), 'no plans are sold here');
    }

    public function testTheConfiguredDefaultIsNotReplacedByTheNextModelWhenItCannotAnswer(): void
    {
        $sets = [BillingSetting::SEAT_DEFAULT_MODELS->value => self::SETS];

        self::assertNull($this->pick('EDU', configured: [(string) self::IMAGE_EDITOR], capability: 'TEXT2PIC', unusable: [self::IMAGE], stored: $sets, binding: true), 'the caller reads the stored binding, as it did before');
        self::assertSame(self::IMAGE_EDITOR, $this->pick('EDU', configured: [(string) self::IMAGE_EDITOR], capability: 'TEXT2PIC', unusable: [self::IMAGE], stored: $sets), 'a model to answer with is another question, and the order goes on');
        self::assertNull($this->pick('EDU', configured: [], stored: [BillingSetting::SEAT_DEFAULT_MODELS->value => '{}'], binding: true), 'the cheapest chat model of a limited seat is no binding');
        self::assertNotNull($this->pick('EDU', configured: [], stored: [BillingSetting::SEAT_DEFAULT_MODELS->value => '{}']));
    }

    public function testThePersonsChoiceAndTheDefaultOfTheInstallationKeepTheirPlacesForEveryCapability(): void
    {
        $sets = [BillingSetting::SEAT_DEFAULT_MODELS->value => self::SETS];

        self::assertSame(self::IMAGE_EDITOR, $this->pick('EDU', configured: [(string) self::IMAGE_EDITOR], source: 'user', capability: 'TEXT2PIC', stored: $sets), 'the person chose another image model');
        self::assertSame(self::IMAGE_EDITOR, $this->pick('EDU', configured: [(string) self::IMAGE_EDITOR], capability: 'TEXT2PIC', unusable: [self::IMAGE], stored: $sets), 'the default of the installation answers when the model of the level cannot');
        self::assertNull($this->pick('EDU', configured: [], capability: 'TEXT2PIC', unusable: [self::IMAGE], stored: $sets), 'only a chat is given the cheapest model: the caller goes on to the first usable image model');
        self::assertSame(self::IMAGE, $this->pick('TEAM', configured: [(string) self::IMAGE_EDITOR], capability: 'TEXT2PIC', stored: $sets), 'a level the rule does not limit can be given a starting model too');
    }

    public function testAModelOfTheLevelThatItsSeatDoesNotReachIsPassedOverForAnyCapability(): void
    {
        $sets = [BillingSetting::SEAT_DEFAULT_MODELS->value => self::SETS];

        // The picture reader of the lab is in no plan, so a CORE seat does not reach it while the rule limits the seats.
        self::assertSame(self::OPEN_READER, $this->pick('CORE', configured: [(string) self::OPEN_READER], capability: 'PIC2TEXT', stored: $sets));
        self::assertSame(self::PICTURE_READER, $this->pick('CORE', configured: [(string) self::OPEN_READER], capability: 'PIC2TEXT', stored: $sets + [BillingSetting::SEAT_MODEL_RULES->value => 'false']), 'and reaches it when it does not');
    }

    /** @return iterable<string, array{string, string}> */
    public static function keysThatDoNotServeTheirCapability(): iterable
    {
        yield 'a video model that needs a picture, for text-to-video' => ['TEXT2VID', 'lab:animate-one:text2vid'];
        yield 'a video model that takes text only, for image-to-video' => ['IMG2VID', 'lab:film-one:text2vid'];
        yield 'an image model that edits nothing, for editing pictures' => ['PIC2PIC', 'lab:image-one:text2pic'];
        yield 'a chat model, for reading pictures' => ['PIC2TEXT', 'groq:openai/gpt-oss-120b:chat'];
        yield 'an image model, for speech' => ['TEXT2SOUND', 'lab:image-one:text2pic'];
    }

    #[DataProvider('keysThatDoNotServeTheirCapability')]
    public function testAKeyThatDoesNotServeTheCapabilityItIsNamedForIsPassedOverAndLogged(string $capability, string $key): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('does not serve'),
            self::callback(static fn (array $context): bool => BillingSetting::SEAT_DEFAULT_MODELS->value === $context['setting'] && 'EDU' === $context['level'] && $capability === $context['capability'] && self::CATALOG[$key] === $context['model_id']),
        );
        $stored = [
            BillingSetting::SEAT_DEFAULT_MODELS->value => (string) json_encode(['EDU' => [$capability => $key]]),
            BillingSetting::SEAT_MODEL_RULES->value => 'false',
        ];

        self::assertSame(self::PRO, $this->pick('EDU', configured: [(string) self::PRO], capability: $capability, stored: $stored, logger: $logger), 'the order goes on as if the level had no model for it');
        self::assertNull($this->packageModel('EDU', $capability, $stored), 'and the page shows no model of the plan');
    }

    public function testThePackageOfAnAccountIsItsLevelWhereTheSettingsNameModelsForIt(): void
    {
        $sets = [BillingSetting::SEAT_DEFAULT_MODELS->value => self::SETS];

        self::assertSame('EDU', $this->packageOf('EDU', $sets));
        self::assertSame('TEAM', $this->packageOf('TEAM', $sets), 'any level the setting names');
        self::assertSame('EDU', $this->packageOf('EDU', $sets + [BillingSetting::SEAT_MODEL_RULES->value => 'false']), 'whether the rule limits the seats or not');
        self::assertNull($this->packageOf('PRO', $sets), 'a level the setting does not name');
        self::assertNull($this->packageOf('EDU', $sets, billing: false), 'no plans are sold here');
        self::assertNull($this->packageOf('EDU', [BillingSetting::SEAT_DEFAULT_MODELS->value => '{}']));
        self::assertSame('CORE', $this->packageOf('CORE', [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"CORE":"lab:core-model"}']), 'the older chat setting names a level too');
        self::assertNull($this->packageModel('PRO', 'CHAT', $sets));
        self::assertNull($this->packageModel('EDU', 'SORT', $sets));
        self::assertNull($this->packageModel('EDU', 'CHAT', $sets, billing: false));
    }

    public function testAnOperatorCanNameAStartingModelForAnyLevel(): void
    {
        $stored = [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"PRO":"lab:edu-model:chat","CORE":"lab:core-model","TEAM":"lab:edu-model"}'];

        self::assertSame(self::EDU_DEAR, $this->pick('PRO', configured: [(string) self::PRO], stored: $stored), 'a model added at runtime is found by the key of its row');
        self::assertSame(self::CORE, $this->pick('CORE', configured: [(string) self::EDU_CHEAP], stored: $stored), 'a key without the tag names the chat row');
        self::assertSame(self::PRO, $this->pick('PRO', configured: [(string) self::PRO], source: 'user', stored: $stored), 'the person\'s choice still comes first');
        self::assertSame(self::PRO_CHEAP, $this->pick('PRO', configured: [], unusable: [self::EDU_DEAR], stored: $stored), 'a seat gets the cheapest model it reaches when its own cannot answer');
        self::assertNull($this->pick('TEAM', configured: [], unusable: [self::EDU_DEAR], stored: $stored), 'a level without a limit gets no "cheapest" model');
        self::assertSame(self::EDU_CHEAP, $this->pick('EDU', configured: [], stored: $stored), 'the map is the whole map: EDU has no model of its own here');
    }

    public function testAModelOfTheLevelThatTheSeatDoesNotReachIsNotUsed(): void
    {
        $abovePlan = [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"EDU":"lab:pro-model:chat","CORE":"lab:pro-model"}'];
        $offeredToNone = [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"EDU":"lab:offered-to-none","PRO":"lab:offered-to-none:chat"}'];

        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::EDU_DEAR], stored: $abovePlan));
        self::assertSame(self::EDU_DEAR, $this->pick('CORE', configured: [(string) self::EDU_DEAR], stored: $abovePlan));
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [(string) self::EDU_DEAR], stored: $offeredToNone), 'a model no plan offers');
        self::assertSame(self::EDU_DEAR, $this->pick('PRO', configured: [(string) self::EDU_DEAR], stored: $offeredToNone), 'not even for PRO');
    }

    public function testARetiredModelIsAnsweredByItsSuccessor(): void
    {
        self::assertSame(self::EDU_DEAR, $this->pick('EDU', configured: [], successors: [self::SEAT_DEFAULT => self::EDU_DEAR]));
    }

    public function testWhenNothingCanAnswerTheCallerGoesOnAsBefore(): void
    {
        self::assertNull($this->pick('EDU', configured: [(string) self::EDU_DEAR], unusable: array_keys($this->rows)));
    }

    public function testTheAnswerIsWorkedOutOncePerRequest(): void
    {
        $rules = $this->rules();
        $policy = $this->seatModelPolicy(levels: [self::ACCOUNT => 'EDU', 8 => 'EDU'], rules: $rules);
        $stored = [(string) self::PRO];
        $layers = $this->createStub(LayeredConfigResolver::class);
        $layers->method('chain')->willReturnCallback(static function () use (&$stored): array {
            return $stored;
        });
        $source = 'admin';
        $layers->method('source')->willReturnCallback(static function () use (&$source): string {
            return $source;
        });
        $models = CatalogKeyModels::storedReferences($this->createMock(ModelRepository::class));
        // The catalog is asked for the model of the level once per request, whoever asks: once, and once after the reset.
        $models->expects(self::exactly(2))->method('findIdByCatalogKey')->willReturn(null);
        $models->method('findActiveByTag')->willReturn($this->rowsTagged('chat'));
        $rows = $this->rows;
        $asked = 0;
        $allowed = static function (int $id) use ($rows, $policy, &$asked): bool {
            ++$asked;

            return $policy->allowsAccount(self::ACCOUNT, $rows[$id]);
        };
        $serving = static fn (int $id): int => $id;
        $default = new SeatDefaultModel($policy, $rules, $models, $layers, new NullLogger());

        // One chat turn asks for the default many times.
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(self::SEAT_DEFAULT, $default->pick(self::ACCOUNT, 'CHAT', $allowed, $serving));
        }
        $afterFive = $asked;
        self::assertGreaterThan(0, $afterFive);
        $default->pick(self::ACCOUNT, 'chat', $allowed, $serving);
        self::assertSame($afterFive, $asked, 'nothing is asked again');

        // Another account is another answer.
        $default->pick(8, 'CHAT', $allowed, $serving);
        self::assertGreaterThan($afterFive, $asked);

        // The person stores a default of their own: the next question is answered from it.
        $stored = [(string) self::EDU_DEAR, (string) self::PRO];
        $source = 'user';
        self::assertSame(self::EDU_DEAR, $default->pick(self::ACCOUNT, 'CHAT', $allowed, $serving), 'a changed default is not answered from the old one');

        // The container resets the rules between two requests.
        $rules->reset();
        $before = $asked;
        $default->pick(self::ACCOUNT, 'CHAT', $allowed, $serving);
        self::assertGreaterThan($before, $asked);
    }

    /** @return iterable<string, array{string, string}> */
    public static function keysThatNameNoChatRow(): iterable
    {
        foreach (['PRO', 'EDU', 'CORE'] as $level) {
            yield $level.', an embedding row' => [$level, 'lab:embed-one:vectorize'];
            yield $level.', an embedding row named without its tag' => [$level, 'lab:embed-one'];
            yield $level.', a row that only reads pictures' => [$level, 'lab:reader-one:pic2text'];
            yield $level.', an image row' => [$level, 'lab:image-one:text2pic'];
        }
    }

    #[DataProvider('keysThatNameNoChatRow')]
    public function testAKeyThatNamesNoChatRowIsNotTheChatModelOfAnyLevel(string $level, string $key): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('does not serve'),
            self::callback(static fn (array $context): bool => BillingSetting::SEAT_DEFAULT_CHAT->value === $context['setting'] && $level === $context['level'] && self::CATALOG[$key] === $context['model_id'] && !in_array($key, $context, true)),
        );
        $stored = [BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode([$level => $key])];

        // The default of the installation is a chat row every seat reaches; a row without a plan would pass the seat.
        $picked = $this->pick($level, configured: [(string) self::EDU_DEAR], stored: $stored, logger: $logger);

        self::assertNotSame(self::CATALOG[$key], $picked, 'a row that cannot answer a chat is not the chat default');
        self::assertSame(self::EDU_DEAR, $picked, 'the order goes on as if the level had no model of its own');
    }

    public function testAKeyThatNamesAChatRowIsStillTheChatModelOfItsLevel(): void
    {
        foreach (['PRO', 'EDU', 'CORE'] as $level) {
            $stored = [BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode([$level => 'groq:openai/gpt-oss-120b:chat'])];

            self::assertSame(self::SEAT_DEFAULT, $this->pick($level, configured: [(string) self::EDU_DEAR], stored: $stored, logger: $this->loggerNeverWarned()), $level);
        }
    }

    public function testAKeyThatNamesNoChatRowIsLoggedOncePerRequestWhoeverAsks(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        // Once for the request, and once more after the container reset the rules.
        $logger->expects(self::exactly(2))->method('warning');
        $rules = $this->rules([BillingSetting::SEAT_DEFAULT_CHAT->value => '{"PRO":"lab:embed-one:vectorize"}']);
        $policy = $this->seatModelPolicy(levels: [self::ACCOUNT => 'PRO', 8 => 'PRO'], rules: $rules);
        $layers = $this->createStub(LayeredConfigResolver::class);
        $layers->method('chain')->willReturn([(string) self::EDU_DEAR]);
        $layers->method('source')->willReturn('admin');
        $default = new SeatDefaultModel($policy, $rules, $this->catalog(), $layers, $logger);
        $allowed = static fn (): bool => true;
        $serving = static fn (int $id): int => $id;

        // The same account asks twice in one request, then another account of the level asks.
        foreach ([self::ACCOUNT, self::ACCOUNT, 8] as $account) {
            self::assertSame(self::EDU_DEAR, $default->pick($account, 'CHAT', $allowed, $serving));
        }
        $rules->reset();
        self::assertSame(self::EDU_DEAR, $default->pick(8, 'CHAT', $allowed, $serving));
    }

    public function testTheStartingModelIsFoundByEitherSpellingOfAProviderIdWithAColon(): void
    {
        $local = self::modelRow('gpt-oss:120b', 'chat', 'Ollama', 0.0);
        (new \ReflectionProperty(Model::class, 'id'))->setValue($local, 50);
        $this->rows[50] = $local;

        foreach (['ollama:gpt-oss:120b', 'ollama:gpt-oss-120b', 'ollama:gpt-oss:120b:chat', 'Ollama:gpt-oss-120b:chat'] as $key) {
            $picked = $this->pick('EDU', [(string) self::PRO], stored: [
                BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode(['EDU' => $key]),
                // The operator counts the local service as a frontier service and gives its model to EDU, in the same spelling.
                BillingSetting::FRONTIER_SERVICES->value => 'lab,ollama',
                BillingSetting::PLAN_MODELS->value => (string) json_encode([$key => 'EDU']),
            ]);

            self::assertSame(50, $picked, $key);
        }
    }

    public function testALocalModelOfAServiceThatIsNoFrontierServiceIsTheStartingModelOfAnySeat(): void
    {
        $local = self::modelRow('gpt-oss:120b', 'chat', 'Ollama', 0.0);
        (new \ReflectionProperty(Model::class, 'id'))->setValue($local, 50);
        $this->rows[50] = $local;

        foreach (['EDU', 'CORE', 'PRO'] as $level) {
            self::assertSame(50, $this->pick($level, [(string) self::PRO_CHEAP], stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode([$level => 'ollama:gpt-oss:120b'])]), $level);
        }
    }

    /**
     * Asks for the model of an account on $level.
     *
     * @param list<string>          $configured the stored chat defaults in their order: the person's, the group's, the installation's
     * @param string                $source     who stored the first of them
     * @param list<int>             $unusable   rows whose provider has no key
     * @param list<int>|null        $allowList  the rows the group allow-list holds; null for no list
     * @param array<int, int>       $successors a retired row → the row that answers for it
     * @param array<string, string> $stored     stored billing settings
     * @param bool                  $binding    ask for the configured default ({@see SeatDefaultModel::configured()})
     *                                          and not for a model to answer with
     */
    private function pick(
        string $level,
        array $configured,
        string $source = 'admin',
        bool $locked = false,
        array $unusable = [],
        ?array $allowList = null,
        array $successors = [],
        array $stored = [],
        bool $billing = true,
        string $capability = 'CHAT',
        ?int $userId = self::ACCOUNT,
        ?LoggerInterface $logger = null,
        bool $binding = false,
    ): ?int {
        $rules = $this->rules($stored, $billing);
        $policy = $this->seatModelPolicy(levels: [self::ACCOUNT => $level], rules: $rules);

        $layers = $this->createStub(LayeredConfigResolver::class);
        $layers->method('chain')->willReturn($configured);
        $layers->method('source')->willReturn($source);
        $layers->method('isLocked')->willReturn($locked);

        $models = $this->catalog();

        $rows = $this->rows;
        // As GroupPolicyService answers: the seat always, the allow-list unless an admin locked the default.
        $allowed = static fn (int $id, bool $lockedDefault): bool => isset($rows[$id])
            && $policy->allowsAccount($userId, $rows[$id])
            && ($lockedDefault || null === $allowList || in_array($id, $allowList, true));
        $serving = static function (int $id) use ($unusable, $successors): ?int {
            $id = $successors[$id] ?? $id;

            return in_array($id, $unusable, true) ? null : $id;
        };

        $seatDefault = new SeatDefaultModel($policy, $rules, $models, $layers, $logger ?? new NullLogger());

        return $binding
            ? $seatDefault->configured($userId, $capability, $allowed, $serving)
            : $seatDefault->pick($userId, $capability, $allowed, $serving);
    }

    /**
     * The row the page names as the model of the plan of an account on $level.
     *
     * @param array<string, string> $stored stored billing settings
     */
    private function packageModel(string $level, string $capability, array $stored, bool $billing = true): ?int
    {
        return $this->seatDefault($level, $stored, $billing)->packageModel(self::ACCOUNT, $capability);
    }

    /**
     * @param array<string, string> $stored stored billing settings
     */
    private function packageOf(string $level, array $stored, bool $billing = true): ?string
    {
        return $this->seatDefault($level, $stored, $billing)->packageOf(self::ACCOUNT);
    }

    /**
     * @param array<string, string> $stored stored billing settings
     */
    private function seatDefault(string $level, array $stored, bool $billing): SeatDefaultModel
    {
        $rules = $this->rules($stored, $billing);

        return new SeatDefaultModel($this->seatModelPolicy(levels: [self::ACCOUNT => $level], rules: $rules), $rules, $this->catalog(), $this->createStub(LayeredConfigResolver::class), new NullLogger());
    }

    /**
     * The settings of the rule with the plans of this test and the chat
     * model of EDU as the one starting model, unless the test stores its
     * own. A test that stores the older chat setting stores the whole
     * answer: no level has another starting model beside it.
     *
     * @param array<string, string> $stored
     */
    private function rules(array $stored = [], bool $billing = true): SeatModelRules
    {
        return $this->seatModelRules(stored: $stored + [
            BillingSetting::PLAN_MODELS->value => self::PLANS,
            BillingSetting::SEAT_DEFAULT_MODELS->value => isset($stored[BillingSetting::SEAT_DEFAULT_CHAT->value]) ? '{}' : self::EDU_CHAT_ONLY,
        ], billing: $billing);
    }

    /**
     * The catalog as the repository answers for it: the keys of
     * {@see CATALOG} name their rows, and every other row was added at
     * runtime and is found among the rows of its tag.
     */
    private function catalog(): ModelRepository
    {
        $rows = $this->rows;
        $models = CatalogKeyModels::storedReferences($this->createStub(ModelRepository::class));
        $models->method('findIdByCatalogKey')->willReturnCallback(static fn (string $key): ?int => self::CATALOG[$key] ?? null);
        $models->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $rows[$id] ?? null);
        $models->method('findActiveByTag')->willReturnCallback(fn (string $tag): array => $this->rowsTagged($tag));

        return $models;
    }

    /** @return list<Model> the rows of a tag, as the repository lists them for it */
    private function rowsTagged(string $tag): array
    {
        return array_values(array_filter($this->rows, static fn (Model $row): bool => $tag === $row->getTag()));
    }

    private function loggerNeverWarned(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        return $logger;
    }
}
