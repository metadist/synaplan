<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\BillingSettingKind;
use App\Service\Billing\BillingSettings;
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
            BillingSettingKind::Json => $settings->json($setting),
        };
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
     * The reader over a fixed environment and fixed stored rows.
     *
     * @param array<string, string> $env    variable name → text
     * @param array<string, string> $stored BCONFIG setting name → text, group BILLING, owner 0
     */
    private function billingSettings(array $env = [], array $stored = [], ?LoggerInterface $logger = null): BillingSettings
    {
        $override = new ConfigEnvOverride($env);

        $repository = $this->createStub(ConfigRepository::class);
        // The real pin logic decides, so a group that cannot be pinned fails these tests.
        $repository->method('pinned')->willReturnCallback(
            static fn (string $group, string $setting): ?string => $override->forced($group, $setting)
        );
        $repository->method('findByOwnerGroupAndSetting')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting) use ($stored): ?Config {
                if (0 !== $ownerId || BillingSetting::GROUP !== $group || !isset($stored[$setting])) {
                    return null;
                }

                return (new Config())->setOwnerId(0)->setGroup($group)->setSetting($setting)->setValue($stored[$setting]);
            }
        );

        return new BillingSettings($repository, $logger ?? new NullLogger());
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
