<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatDefaultModel;
use App\Service\Config\LayeredConfigResolver;
use App\Tests\Support\CatalogKeyModels;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The chat model a seat starts on: the person's choice if the seat reaches
 * it, the model the operator named for the level if it can answer, the
 * default of the installation if allowed, the cheapest chat model the seat
 * reaches.
 *
 * A new EDU account chats on `groq:openai/gpt-oss-120b`. Without the Groq
 * key the next rule applies. Nothing is stored for the account, so the
 * class under test holds nothing it could write with.
 *
 * The rows are built here, with the prices the three classes need.
 */
final class SeatDefaultModelTest extends TestCase
{
    use SeatModelDoubles;

    private const ACCOUNT = 7;

    private const SEAT_DEFAULT = 76;
    private const BASIC_CHEAP = 10;
    private const BASIC_DEAR = 11;
    private const REGULAR = 20;
    private const FRONTIER = 30;
    private const FREE = 40;
    private const UNPRICED = 41;
    private const HIDDEN_BASIC = 42;
    private const EMBEDDING = 60;
    private const PICTURE_READER = 61;
    private const IMAGE = 62;

    /** The catalog keys the catalog of this test knows, and the row each names. */
    private const CATALOG = [
        'groq:openai/gpt-oss-120b:chat' => self::SEAT_DEFAULT,
        'test:embed-one:vectorize' => self::EMBEDDING,
        'test:embed-one' => self::EMBEDDING,
        'test:reader-one:pic2text' => self::PICTURE_READER,
        'test:image-one:text2pic' => self::IMAGE,
    ];

    /** @var array<int, Model> */
    private array $rows = [];

    protected function setUp(): void
    {
        $this->rows = [
            self::SEAT_DEFAULT => self::modelRow('openai/gpt-oss-120b', 0.71, 'chat', 'per1M', 'groq'),
            self::BASIC_CHEAP => self::modelRow('basic-cheap', 0.2),
            self::BASIC_DEAR => self::modelRow('basic-dear', 0.9),
            self::REGULAR => self::modelRow('regular-one', 5.0),
            self::FRONTIER => self::modelRow('frontier-one', 25.0),
            // Regular by the rule for a row without a price, and never the "cheapest".
            self::FREE => self::modelRow('free-one', 0.0),
            self::UNPRICED => self::modelRow('unpriced-one', 0.1)->setJson(['meta' => ['import' => ['priceKnown' => false]]]),
            // Cheaper than every other basic row, but not a row a person can pick.
            self::HIDDEN_BASIC => self::modelRow('hidden-basic', 0.05)->setSelectable(0),
            // Rows of the catalog that are no chat rows.
            self::EMBEDDING => self::modelRow('embed-one', 0.02, 'vectorize'),
            self::PICTURE_READER => self::modelRow('reader-one', 0.3, 'pic2text'),
            self::IMAGE => self::modelRow('image-one', 0.04, 'text2pic'),
        ];
        foreach ($this->rows as $id => $row) {
            (new \ReflectionProperty(Model::class, 'id'))->setValue($row, $id);
        }
    }

    public function testANewEduAccountStartsOnTheModelOfItsSeat(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::FRONTIER]));
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::BASIC_DEAR]), 'also before a default of the installation the seat reaches');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: []));
    }

    public function testWithoutTheGroqKeyTheDefaultOfTheInstallationAppliesWhenTheSeatReachesIt(): void
    {
        self::assertSame(self::BASIC_DEAR, $this->pick('EDU', configured: [(string) self::BASIC_DEAR], unusable: [self::SEAT_DEFAULT]));
    }

    public function testWithoutTheGroqKeyAndWithADefaultTheSeatDoesNotReachTheCheapestAllowedModelApplies(): void
    {
        self::assertSame(self::BASIC_CHEAP, $this->pick('EDU', configured: [(string) self::FRONTIER], unusable: [self::SEAT_DEFAULT]));
        self::assertSame(self::BASIC_DEAR, $this->pick('EDU', configured: [(string) self::FRONTIER], unusable: [self::SEAT_DEFAULT, self::BASIC_CHEAP]), 'the next cheapest when the cheapest cannot answer');
    }

    public function testThePersonsOwnChoiceComesFirstWhenTheSeatReachesIt(): void
    {
        self::assertSame(self::BASIC_DEAR, $this->pick('EDU', configured: [(string) self::BASIC_DEAR, (string) self::FRONTIER], source: 'user'));
    }

    public function testAChoiceTheSeatDoesNotReachIsSkippedForTheModelOfTheSeat(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::FRONTIER, (string) self::BASIC_DEAR], source: 'user'));
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: ['no-such:model', (string) self::BASIC_DEAR], source: 'user'), 'a stored choice that names no model is not replaced by the next stored value');
    }

    public function testALockedDefaultComesFirstAndOnlyTheSeatCanRefuseIt(): void
    {
        // The allow-list of the account holds the model of the seat and nothing else.
        self::assertSame(self::BASIC_DEAR, $this->pick('EDU', configured: [(string) self::BASIC_DEAR], locked: true, allowList: [self::SEAT_DEFAULT]), 'a lock reaches past the allow-list');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::FRONTIER], locked: true), 'a lock does not reach past the seat');
    }

    public function testAPinnedDefaultOfTheInstallationComesFirstWhenTheSeatReachesIt(): void
    {
        // A pin is the one configured value: nothing of the person or of an admin stands beside it.
        self::assertSame(self::BASIC_DEAR, $this->pick('EDU', configured: [(string) self::BASIC_DEAR], source: 'environment'), 'the operator pinned it, so it is used before the model of the level');
        self::assertSame(self::REGULAR, $this->pick('CORE', configured: [(string) self::REGULAR], source: 'environment'));
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::BASIC_DEAR], source: 'admin'), 'a stored default of the installation still comes after the model of the level');
    }

    public function testAPinnedDefaultTheSeatDoesNotReachGivesWayToTheModelOfTheSeat(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::FRONTIER], source: 'environment'), 'a pin does not reach past the seat');
        self::assertSame(self::BASIC_CHEAP, $this->pick('EDU', configured: [(string) self::FRONTIER], source: 'environment', unusable: [self::SEAT_DEFAULT]), 'and the order goes on as without the pin');
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::BASIC_DEAR], source: 'environment', unusable: [self::BASIC_DEAR]), 'a pinned model without a usable provider is passed over too');
    }

    public function testAPinChangesNothingWhileTheRuleDoesNotAct(): void
    {
        self::assertNull($this->pick('EDU', configured: [(string) self::FRONTIER], source: 'environment', stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false']));
        self::assertNull($this->pick('EDU', configured: [(string) self::FRONTIER], source: 'environment', billing: false));
        self::assertNull($this->pick('PRO', configured: [(string) self::FRONTIER], source: 'environment'), 'a plan without a limit is left to the caller, which uses the pin as before');
    }

    public function testAGroupAllowListNarrowsEveryStep(): void
    {
        self::assertSame(self::BASIC_CHEAP, $this->pick('EDU', configured: [(string) self::BASIC_DEAR], allowList: [self::BASIC_CHEAP, self::FRONTIER]), 'neither the model of the seat nor the default of the installation is on the list');
        self::assertNull($this->pick('EDU', configured: [], allowList: [self::FRONTIER]), 'nothing the seat reaches is on the list: the caller goes on as before');
    }

    public function testCoreHasNoModelOfItsOwnAndKeepsADefaultItReaches(): void
    {
        self::assertSame(self::REGULAR, $this->pick('CORE', configured: [(string) self::REGULAR]));
        self::assertSame(self::BASIC_CHEAP, $this->pick('CORE', configured: [(string) self::FRONTIER]), 'the cheapest model the seat reaches, not a row without a price');
    }

    public function testTheCheapestModelIsOneAPersonCanPickWithAKnownPrice(): void
    {
        $withoutBasic = [self::BASIC_CHEAP, self::BASIC_DEAR, self::SEAT_DEFAULT];

        self::assertSame(self::REGULAR, $this->pick('CORE', configured: [], unusable: $withoutBasic), 'not the free row, not the row without a price, not the hidden row');
    }

    public function testALevelWithoutALimitAndWithoutAModelOfItsOwnIsLeftAlone(): void
    {
        foreach (['NEW', 'PRO', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'] as $level) {
            self::assertNull($this->pick($level, configured: [(string) self::FRONTIER]), $level);
        }
    }

    public function testAnAccountThatChangesItsPlanGetsTheDefaultOfTheNewLevelAtOnce(): void
    {
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [(string) self::FRONTIER]));
        // Nothing was stored for the account, so on PRO the configured default applies again.
        self::assertNull($this->pick('PRO', configured: [(string) self::FRONTIER]));
    }

    public function testWithoutTheRuleNothingIsPicked(): void
    {
        self::assertNull($this->pick('EDU', configured: [(string) self::FRONTIER], stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false']));
        self::assertNull($this->pick('EDU', configured: [(string) self::FRONTIER], billing: false));
        self::assertNull($this->pick('EDU', configured: [(string) self::FRONTIER], userId: null), 'a caller without an account has no seat');
    }

    public function testOnlyTheChatDefaultIsPicked(): void
    {
        foreach (['SORT', 'TOOLS', 'SUMMARIZE', 'PIC2TEXT', 'TEXT2PIC', 'VECTORIZE'] as $capability) {
            self::assertNull($this->pick('EDU', configured: [(string) self::FRONTIER], capability: $capability), $capability);
        }
        self::assertSame(self::SEAT_DEFAULT, $this->pick('EDU', configured: [], capability: 'chat'));
    }

    public function testAnOperatorCanNameAStartingModelForAnyLevel(): void
    {
        $stored = [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"PRO":"test:basic-dear:chat","CORE":"test:regular-one"}'];

        self::assertSame(self::BASIC_DEAR, $this->pick('PRO', configured: [(string) self::FRONTIER], stored: $stored), 'a model added at runtime is found by the key of its row');
        self::assertSame(self::REGULAR, $this->pick('CORE', configured: [(string) self::BASIC_CHEAP], stored: $stored), 'a key without the tag names the chat row');
        self::assertSame(self::FRONTIER, $this->pick('PRO', configured: [(string) self::FRONTIER], source: 'user', stored: $stored), 'the person\'s choice still comes first');
        self::assertNull($this->pick('PRO', configured: [], unusable: [self::BASIC_DEAR], stored: $stored), 'a level without a limit gets no "cheapest" model');
        self::assertSame(self::BASIC_CHEAP, $this->pick('EDU', configured: [], stored: $stored), 'the map is the whole map: EDU has no model of its own here');
    }

    public function testAModelOfTheSeatThatTheSeatDoesNotReachIsNotUsed(): void
    {
        $stored = [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"EDU":"test:frontier-one:chat"}'];

        self::assertSame(self::BASIC_DEAR, $this->pick('EDU', configured: [(string) self::BASIC_DEAR], stored: $stored));
    }

    public function testARetiredModelIsAnsweredByItsSuccessor(): void
    {
        self::assertSame(self::BASIC_DEAR, $this->pick('EDU', configured: [], successors: [self::SEAT_DEFAULT => self::BASIC_DEAR]));
    }

    public function testWhenNothingCanAnswerTheCallerGoesOnAsBefore(): void
    {
        self::assertNull($this->pick('EDU', configured: [(string) self::BASIC_DEAR], unusable: array_keys($this->rows)));
    }

    public function testTheAnswerIsWorkedOutOncePerRequest(): void
    {
        $rules = $this->seatModelRules();
        $policy = $this->seatModelPolicy(levels: [self::ACCOUNT => 'EDU', 8 => 'EDU'], rules: $rules);
        $stored = [(string) self::FRONTIER];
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
        $models->method('findActiveByTag')->willReturn($this->chatRows());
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
        $stored = [(string) self::BASIC_DEAR, (string) self::FRONTIER];
        $source = 'user';
        self::assertSame(self::BASIC_DEAR, $default->pick(self::ACCOUNT, 'CHAT', $allowed, $serving), 'a changed default is not answered from the old one');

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
            yield $level.', an embedding row' => [$level, 'test:embed-one:vectorize'];
            yield $level.', an embedding row named without its tag' => [$level, 'test:embed-one'];
            yield $level.', a row that only reads pictures' => [$level, 'test:reader-one:pic2text'];
            yield $level.', an image row' => [$level, 'test:image-one:text2pic'];
        }
    }

    #[DataProvider('keysThatNameNoChatRow')]
    public function testAKeyThatNamesNoChatRowIsNotTheChatModelOfAnyLevel(string $level, string $key): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('is no chat model'),
            self::callback(static fn (array $context): bool => $level === $context['level'] && self::CATALOG[$key] === $context['model_id'] && !in_array($key, $context, true)),
        );
        $stored = [BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode([$level => $key])];

        // The default of the installation is a chat row every level reaches; a row without a class would pass the seat.
        $picked = $this->pick($level, configured: [(string) self::BASIC_DEAR], stored: $stored, logger: $logger);

        self::assertNotSame(self::CATALOG[$key], $picked, 'a row that cannot answer a chat is not the chat default');
        self::assertSame(self::BASIC_DEAR, $picked, 'the order goes on as if the level had no model of its own');
    }

    public function testAKeyThatNamesAChatRowIsStillTheChatModelOfItsLevel(): void
    {
        foreach (['PRO', 'EDU', 'CORE'] as $level) {
            $stored = [BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode([$level => 'groq:openai/gpt-oss-120b:chat'])];

            self::assertSame(self::SEAT_DEFAULT, $this->pick($level, configured: [(string) self::BASIC_DEAR], stored: $stored, logger: $this->loggerNeverWarned()), $level);
        }
    }

    public function testAKeyThatNamesNoChatRowIsLoggedOncePerRequestWhoeverAsks(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        // Once for the request, and once more after the container reset the rules.
        $logger->expects(self::exactly(2))->method('warning');
        $rules = $this->seatModelRules(stored: [BillingSetting::SEAT_DEFAULT_CHAT->value => '{"PRO":"test:embed-one:vectorize"}']);
        $policy = $this->seatModelPolicy(levels: [self::ACCOUNT => 'PRO', 8 => 'PRO'], rules: $rules);
        $layers = $this->createStub(LayeredConfigResolver::class);
        $layers->method('chain')->willReturn([(string) self::BASIC_DEAR]);
        $layers->method('source')->willReturn('admin');
        $default = new SeatDefaultModel($policy, $rules, $this->catalog(), $layers, $logger);
        $allowed = static fn (): bool => true;
        $serving = static fn (int $id): int => $id;

        // The same account asks twice in one request, then another account of the level asks.
        foreach ([self::ACCOUNT, self::ACCOUNT, 8] as $account) {
            self::assertSame(self::BASIC_DEAR, $default->pick($account, 'CHAT', $allowed, $serving));
        }
        $rules->reset();
        self::assertSame(self::BASIC_DEAR, $default->pick(8, 'CHAT', $allowed, $serving));
    }

    public function testTheStartingModelIsFoundByEitherSpellingOfAProviderIdWithAColon(): void
    {
        $local = self::modelRow('gpt-oss:120b', 0.0, 'chat', 'per1M', 'Ollama');
        (new \ReflectionProperty(Model::class, 'id'))->setValue($local, 50);
        $this->rows[50] = $local;

        foreach (['ollama:gpt-oss:120b', 'ollama:gpt-oss-120b', 'ollama:gpt-oss:120b:chat', 'Ollama:gpt-oss-120b:chat'] as $key) {
            $picked = $this->pick('EDU', [(string) self::FRONTIER], stored: [
                BillingSetting::SEAT_DEFAULT_CHAT->value => (string) json_encode(['EDU' => $key]),
                // A local model has no price; the operator says it is basic.
                BillingSetting::MODEL_CLASS_OVERRIDES->value => (string) json_encode([$key => 'basic']),
            ]);

            self::assertSame(50, $picked, $key);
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
    ): ?int {
        $rules = $this->seatModelRules(stored: $stored, billing: $billing);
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

        return (new SeatDefaultModel($policy, $rules, $models, $layers, $logger ?? new NullLogger()))->pick($userId, $capability, $allowed, $serving);
    }

    /**
     * The catalog as the repository answers for it: the keys of
     * {@see CATALOG} name their rows, and every other row was added at
     * runtime and is found among the chat rows.
     */
    private function catalog(): ModelRepository
    {
        $rows = $this->rows;
        $models = CatalogKeyModels::storedReferences($this->createStub(ModelRepository::class));
        $models->method('findIdByCatalogKey')->willReturnCallback(static fn (string $key): ?int => self::CATALOG[$key] ?? null);
        $models->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $rows[$id] ?? null);
        $models->method('findActiveByTag')->willReturn($this->chatRows());

        return $models;
    }

    /** @return list<Model> the rows tagged chat, as the repository lists them for that tag */
    private function chatRows(): array
    {
        return array_values(array_filter($this->rows, static fn (Model $row): bool => 'chat' === $row->getTag()));
    }

    private function loggerNeverWarned(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        return $logger;
    }
}
