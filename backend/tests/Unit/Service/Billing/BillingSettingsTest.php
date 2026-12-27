<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\ConfigEnvOverride;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\BillingSettingKind;
use App\Service\Billing\BillingSettings;
use App\Service\Billing\Reload\ReloadLimits;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Partners install with the Helm chart and configure billing from env files
 * only. So every billing setting can be pinned, the pin wins over the stored
 * row, and a typo in a values file falls through to the next source instead
 * of being guessed.
 *
 * Every test walks {@see BillingSetting::cases()}, so a setting added to the
 * list is held to the same rules without a new test.
 */
final class BillingSettingsTest extends TestCase
{
    use SeatModelDoubles;

    /** @return iterable<string, array{BillingSetting}> */
    public static function settings(): iterable
    {
        foreach (BillingSetting::cases() as $setting) {
            yield $setting->name => [$setting];
        }
    }

    #[DataProvider('settings')]
    public function testEverySettingCanBePinnedFromTheEnvironment(BillingSetting $setting): void
    {
        self::assertTrue(ConfigEnvOverride::isOverridable(BillingSetting::GROUP, $setting->value));
        self::assertSame('CONFIG_BILLING_'.$setting->value, $setting->envVar());
    }

    #[DataProvider('settings')]
    public function testTheDefaultIsAReadableValue(BillingSetting $setting): void
    {
        $default = self::read($this->billingSettings(), $setting);

        // Stored as its own default, the setting reads the same.
        self::assertSame($default, self::read($this->billingSettings(stored: [$setting->value => $setting->default()]), $setting));
    }

    #[DataProvider('settings')]
    public function testTheVariableWinsOverTheStoredRow(BillingSetting $setting): void
    {
        [$other, $otherRaw] = $this->valueOtherThanTheDefault($setting);

        $settings = $this->billingSettings(
            env: [$setting->envVar() => $otherRaw],
            stored: [$setting->value => $setting->default()],
        );

        self::assertSame($other, self::read($settings, $setting));
    }

    #[DataProvider('settings')]
    public function testTheStoredRowWinsOverTheDefault(BillingSetting $setting): void
    {
        [$other, $otherRaw] = $this->valueOtherThanTheDefault($setting);

        self::assertSame($other, self::read($this->billingSettings(stored: [$setting->value => $otherRaw]), $setting));
    }

    #[DataProvider('settings')]
    public function testAnEmptyVariableDoesNotPin(BillingSetting $setting): void
    {
        [$other, $otherRaw] = $this->valueOtherThanTheDefault($setting);

        $settings = $this->billingSettings(
            env: [$setting->envVar() => '   '],
            stored: [$setting->value => $otherRaw],
        );

        self::assertSame($other, self::read($settings, $setting));
    }

    #[DataProvider('settings')]
    public function testAVariableThatDoesNotParseFallsBackToTheStoredRow(BillingSetting $setting): void
    {
        $broken = self::brokenText($setting->kind());
        if (null === $broken) {
            self::assertSame(BillingSettingKind::Text, $setting->kind(), 'Only text has no unreadable form.');

            return;
        }
        [$other, $otherRaw] = $this->valueOtherThanTheDefault($setting);

        $settings = $this->billingSettings(
            env: [$setting->envVar() => $broken],
            stored: [$setting->value => $otherRaw],
            logger: $this->loggerExpectingWarnings(1, $broken),
        );

        self::assertSame($other, self::read($settings, $setting));
    }

    #[DataProvider('settings')]
    public function testNothingReadableGivesTheDefault(BillingSetting $setting): void
    {
        $broken = self::brokenText($setting->kind());
        if (null === $broken) {
            self::assertSame(BillingSettingKind::Text, $setting->kind(), 'Only text has no unreadable form.');

            return;
        }
        $settings = $this->billingSettings(
            env: [$setting->envVar() => $broken],
            stored: [$setting->value => $broken],
            logger: $this->loggerExpectingWarnings(2, $broken),
        );

        self::assertSame(self::read($this->billingSettings(), $setting), self::read($settings, $setting));
    }

    public function testTheReloadDefaultsFromTheVariableAreTheWholeMap(): void
    {
        $limits = new ReloadLimits(
            $this->billingSettings(
                env: [BillingSetting::RELOAD_DEFAULT_EUR->envVar() => '{"EDU":20}'],
                stored: [BillingSetting::RELOAD_DEFAULT_EUR->value => '{"EDU":15,"CORE":45}'],
            ),
            new NullLogger(),
        );

        self::assertSame(20, $limits->defaultEurFor('EDU'));
        self::assertNull($limits->defaultEurFor('CORE'), 'a level the pinned map leaves out has no default reload, whatever is stored');
    }

    public function testAReloadMinimumAboveTheMaximumCountsAsNotSetForBoth(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');
        $limits = new ReloadLimits(
            $this->billingSettings(env: [
                BillingSetting::RELOAD_MIN_EUR->envVar() => '600',
                BillingSetting::RELOAD_MAX_EUR->envVar() => '50',
            ]),
            $logger,
        );

        self::assertSame([10, 500], $limits->range());
    }

    public function testThePinnedPlanMapLetsEduUseACoreModelWhileTheStoredMapKeepsItForCore(): void
    {
        $policy = $this->seatModelPolicy(
            env: [BillingSetting::PLAN_MODELS->envVar() => '{"lab:core-model":"EDU"}'],
            stored: [BillingSetting::PLAN_MODELS->value => self::LAB_PLANS],
        );
        $stored = $this->seatModelPolicy(stored: [BillingSetting::PLAN_MODELS->value => self::LAB_PLANS]);
        $core = self::modelRow(self::CORE_MODEL);

        self::assertFalse($stored->allows(self::accountOn('EDU'), $core), 'the stored map alone keeps the model for CORE');
        self::assertTrue($policy->allows(self::accountOn('EDU'), $core), 'the variable wins');
        self::assertFalse($policy->allows(self::accountOn('EDU'), self::modelRow(self::PRO_MODEL)));
    }

    public function testAPlanMapThatDoesNotParseGivesTheCodeDefault(): void
    {
        $policy = $this->seatModelPolicy(
            env: [BillingSetting::PLAN_MODELS->envVar() => '{broken'],
            stored: [
                BillingSetting::FRONTIER_SERVICES->value => 'lab,google',
                BillingSetting::PLAN_MODELS->value => '{broken',
            ],
        );
        $flash = self::modelRow('gemini-3.8-flash', 'chat', 'Google');

        // Not every model is open, and not every model is closed.
        self::assertTrue($policy->allows(self::accountOn('EDU'), $flash), 'the default map gives this model to EDU');
        self::assertFalse($policy->allows(self::accountOn('EDU'), self::modelRow(self::EDU_MODEL)), 'the default map does not name the lab models, so they are for PRO only');
        self::assertFalse($policy->allows(self::accountOn('CORE'), self::modelRow(self::CORE_MODEL)));
        self::assertTrue($policy->allows(self::accountOn('PRO'), self::modelRow(self::CORE_MODEL)));
        self::assertTrue($policy->allows(self::accountOn('EDU'), self::modelRow('any-model', 'chat', self::OPEN_SERVICE)));
    }

    /** A new version at the same price must not take a model away from the seats of the version before it. */
    public function testTheDefaultMapKeepsClaude56OnThePlansOfClaude55(): void
    {
        $policy = $this->seatModelPolicy(stored: [
            BillingSetting::FRONTIER_SERVICES->value => 'anthropic',
            BillingSetting::PLAN_MODELS->value => (string) BillingSetting::PLAN_MODELS->default(),
        ]);

        foreach (['claude-sonnet-5-5', 'claude-sonnet-5-6'] as $sonnet) {
            $row = self::modelRow($sonnet, 'chat', 'Anthropic');
            self::assertFalse($policy->allows(self::accountOn('EDU'), $row), $sonnet);
            self::assertTrue($policy->allows(self::accountOn('CORE'), $row), $sonnet);
        }
        foreach (['claude-opus-5-5', 'claude-opus-5-6'] as $opus) {
            $row = self::modelRow($opus, 'chat', 'Anthropic');
            self::assertFalse($policy->allows(self::accountOn('CORE'), $row), $opus);
            self::assertTrue($policy->allows(self::accountOn('PRO'), $row), $opus);
        }
    }

    /** @return iterable<string, array{BillingSetting}> */
    public static function mapSettings(): iterable
    {
        foreach (BillingSetting::cases() as $setting) {
            if (BillingSettingKind::Json === $setting->kind()) {
                yield $setting->name => [$setting];
            }
        }
    }

    #[DataProvider('mapSettings')]
    public function testAnEmptyObjectIsAMapWithoutEntriesAndAnEmptyListIsNoMap(BillingSetting $setting): void
    {
        $never = $this->createMock(LoggerInterface::class);
        // An object and a list are both readable JSON, so neither is skipped.
        $never->expects(self::never())->method('warning');

        self::assertSame([], $this->billingSettings(env: [$setting->envVar() => '{}'], logger: $never)->json($setting), 'an empty object from the variable');
        self::assertSame([], $this->billingSettings(stored: [$setting->value => '{}'], logger: $never)->json($setting), 'an empty object from the stored row');
        self::assertNull($this->billingSettings(env: [$setting->envVar() => '[]'], logger: $never)->json($setting), 'an empty list from the variable');
        self::assertNull($this->billingSettings(stored: [$setting->value => '[]'], logger: $never)->json($setting), 'an empty list from the stored row');
        self::assertNull($this->billingSettings(stored: [$setting->value => '["TEST_ONLY"]'], logger: $never)->json($setting), 'a list with entries');
    }

    #[DataProvider('mapSettings')]
    public function testAListInTheVariableIsTheValueSoTheStoredMapIsNotRead(BillingSetting $setting): void
    {
        $settings = $this->billingSettings(env: [$setting->envVar() => '[]'], stored: [$setting->value => '{"TEST_ONLY":1}']);

        self::assertNull($settings->json($setting), 'a list is readable JSON: the reader of the setting gives its default, not the stored map');
    }

    public function testBelowTheRootAnObjectStaysAnObjectAndAListAList(): void
    {
        $entries = $this->billingSettings(stored: [BillingSetting::PLAN_MODELS->value => '{"lab:one":{"0":"EDU"},"lab:two":["EDU"],"lab:three":{},"lab:four":[]}'])
            ->json(BillingSetting::PLAN_MODELS);

        self::assertIsArray($entries);
        self::assertInstanceOf(\stdClass::class, $entries['lab:one'], 'an object with the keys of a list is still an object');
        self::assertSame(['EDU'], $entries['lab:two']);
        self::assertInstanceOf(\stdClass::class, $entries['lab:three']);
        self::assertSame([], $entries['lab:four']);
    }

    public function testAScalarIsNoJsonSettingAndTheNextSourceApplies(): void
    {
        foreach (['5', '"text"', 'true', 'null'] as $scalar) {
            $settings = $this->billingSettings(
                env: [BillingSetting::RELOAD_DEFAULT_EUR->envVar() => $scalar],
                stored: [BillingSetting::RELOAD_DEFAULT_EUR->value => '{"TEST_ONLY":1}'],
                logger: $this->loggerExpectingWarnings(1, $scalar),
            );

            self::assertSame(['TEST_ONLY' => 1], $settings->json(BillingSetting::RELOAD_DEFAULT_EUR), $scalar);
        }
    }

    public function testAnObjectWithANameThatCannotBeHeldIsSkippedLikeBrokenJson(): void
    {
        // A name that starts with a NUL character is JSON, and PHP cannot hold it as the name of an entry.
        foreach (['{"\u0000lab:one":"EDU"}', '{"lab:one":{"\u0000":"EDU"}}'] as $raw) {
            $settings = $this->billingSettings(
                env: [BillingSetting::PLAN_MODELS->envVar() => $raw],
                stored: [BillingSetting::PLAN_MODELS->value => '{"TEST_ONLY":1}'],
                logger: $this->loggerExpectingWarnings(1, $raw),
            );

            self::assertSame(['TEST_ONLY' => 1], $settings->json(BillingSetting::PLAN_MODELS), 'the value is not used and the next source applies');
        }
    }

    public function testASettingIsReadOnlyAsItsOwnKind(): void
    {
        $this->expectException(\LogicException::class);

        $this->billingSettings()->int(BillingSetting::MARKUP_PERCENT);
    }

    /** Calls the reader method that belongs to the setting's kind. */
    private static function read(BillingSettings $settings, BillingSetting $setting): mixed
    {
        return match ($setting->kind()) {
            BillingSettingKind::Bool => $settings->bool($setting),
            BillingSettingKind::Int => $settings->int($setting),
            BillingSettingKind::Float => $settings->float($setting),
            BillingSettingKind::Text => $settings->string($setting),
            BillingSettingKind::Json => self::withoutObjects($settings->json($setting)),
        };
    }

    /**
     * A JSON value with every object below its root as an array. Two reads
     * of the same text hold equal objects and never the same ones, so they
     * are compared as the arrays they hold.
     *
     * @param array<array-key, mixed>|null $value
     *
     * @return array<array-key, mixed>|null
     */
    private static function withoutObjects(?array $value): ?array
    {
        return null === $value ? null : (array) json_decode((string) json_encode($value), true);
    }

    /**
     * A value of the setting's kind that differs from its default, as the
     * reader returns it and as stored text. A test that expects it cannot
     * pass by reading the default.
     *
     * @return array{mixed, string}
     */
    private function valueOtherThanTheDefault(BillingSetting $setting): array
    {
        $default = self::read($this->billingSettings(), $setting);

        return match ($setting->kind()) {
            BillingSettingKind::Bool => true === $default ? [false, 'false'] : [true, 'true'],
            BillingSettingKind::Int => 7001 === $default ? [7002, '7002'] : [7001, '7001'],
            BillingSettingKind::Float => 7.5 === $default ? [8.5, '8.5'] : [7.5, '7.5'],
            BillingSettingKind::Text => 'alpha' === $default ? ['beta', 'beta'] : ['alpha', 'alpha'],
            BillingSettingKind::Json => ['TEST_ONLY' => 1] === $default ? [['TEST_ONLY' => 2], '{"TEST_ONLY":2}'] : [['TEST_ONLY' => 1], '{"TEST_ONLY":1}'],
        };
    }

    /** Text that is not a value of this kind, or null when every text is one. */
    private static function brokenText(BillingSettingKind $kind): ?string
    {
        return match ($kind) {
            BillingSettingKind::Bool => 'maybe',
            BillingSettingKind::Int => '7.5',
            BillingSettingKind::Float => 'ten',
            BillingSettingKind::Json => '{broken',
            BillingSettingKind::Text => null,
        };
    }

    /**
     * A logger that must be warned exactly this often, and never with the
     * unreadable text itself: that text came from an operator's file.
     */
    private function loggerExpectingWarnings(int $count, string $unreadable): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly($count))
            ->method('warning')
            ->with(
                self::callback(static fn (string $message): bool => !str_contains($message, $unreadable)),
                self::callback(static fn (array $context): bool => !in_array($unreadable, $context, true)),
            );

        return $logger;
    }
}
