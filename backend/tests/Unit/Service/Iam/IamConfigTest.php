<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam;

use App\Entity\Share;
use App\Repository\ConfigRepository;
use App\Service\Auth\RegistrationConfig;
use App\Service\Feature\FeatureFlagEnv;
use App\Service\Iam\IamConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class IamConfigTest extends TestCase
{
    private ConfigRepository&MockObject $config;
    private IamConfig $iam;

    protected function setUp(): void
    {
        $this->config = $this->createMock(ConfigRepository::class);
        $this->iam = new IamConfig($this->config);
    }

    public function testDefaultsOffWhenNoRowExists(): void
    {
        $this->config->method('getValue')->willReturn(null);

        self::assertFalse($this->iam->isGroupsEnabled(1));
        self::assertFalse($this->iam->isSharingEnabled(1));
        self::assertFalse($this->iam->isUserSearchEnabled(1));
        self::assertFalse($this->iam->isDirectorySyncEnabled(1));
        self::assertFalse($this->iam->isGroupPoliciesEnabled(1));
        self::assertFalse($this->iam->isImpersonationDisabled(1));
        self::assertSame(IamConfig::DEFAULT_DIRECTORY_GROUPS_CLAIM, $this->iam->directoryGroupsClaim(1));
        self::assertSame(IamConfig::DEFAULT_AUDIT_RETENTION_DAYS, $this->iam->auditRetentionDays(1));
        self::assertSame(IamConfig::IMPERSONATION_AUDITED, $this->iam->adminImpersonationPolicy(1));
    }

    public function testPerUserRowOverridesGlobal(): void
    {
        $this->config->method('getValue')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting): ?string {
                if (IamConfig::CONFIG_GROUP !== $group || IamConfig::KEY_GROUPS_ENABLED !== $setting) {
                    return null;
                }

                return 4 === $ownerId ? '1' : '0';
            }
        );

        self::assertTrue($this->iam->isGroupsEnabled(4));
        self::assertFalse($this->iam->isGroupsEnabled(9));
    }

    public function testThePartnerPagesAreOffUntilTheInstallTurnsThemOn(): void
    {
        self::assertFalse($this->partnerRows(null)->isPartnersEnabled());
        self::assertTrue($this->partnerRows('1')->isPartnersEnabled());
        self::assertFalse($this->partnerRows('0')->isPartnersEnabled());
    }

    public function testTheEnvironmentWinsOverTheStoredPartnerSwitch(): void
    {
        $pinnedOff = new FeatureFlagEnv(['FEATURE_IAM_PARTNERS_ENABLED' => 'false']);
        $pinnedOn = new FeatureFlagEnv(['FEATURE_IAM_PARTNERS_ENABLED' => 'true']);

        self::assertFalse($this->partnerRows('1', flags: $pinnedOff)->isPartnersEnabled());
        self::assertTrue($this->partnerRows('0', flags: $pinnedOn)->isPartnersEnabled());
        self::assertTrue($this->partnerRows(null, flags: $pinnedOn)->isPartnersEnabled());
    }

    #[DataProvider('activeDays')]
    public function testACustomerCountsAsActiveForTheStoredNumberOfDays(?string $stored, int $days): void
    {
        self::assertSame($days, $this->partnerRows(null, $stored)->partnersActiveDays());
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function activeDays(): iterable
    {
        yield 'no row' => [null, IamConfig::DEFAULT_PARTNERS_ACTIVE_DAYS];
        yield 'a week' => ['7', 7];
        yield 'the longest' => ['365', 365];
        yield 'padded' => [' 14 ', 14];
        yield 'zero' => ['0', IamConfig::DEFAULT_PARTNERS_ACTIVE_DAYS];
        yield 'more than a year' => ['366', IamConfig::DEFAULT_PARTNERS_ACTIVE_DAYS];
        yield 'not a number' => ['soon', IamConfig::DEFAULT_PARTNERS_ACTIVE_DAYS];
        yield 'negative' => ['-3', IamConfig::DEFAULT_PARTNERS_ACTIVE_DAYS];
    }

    public function testSharingRequiresGroups(): void
    {
        $this->config->method('getValue')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting): ?string {
                if (IamConfig::CONFIG_GROUP !== $group || 0 !== $ownerId) {
                    return null;
                }

                return match ($setting) {
                    IamConfig::KEY_GROUPS_ENABLED => '0',
                    IamConfig::KEY_SHARING_ENABLED => '1',
                    default => null,
                };
            }
        );

        self::assertFalse($this->iam->isSharingEnabled(1));
    }

    public function testMissingEveryonePolicyFailsClosedWhileSignUpIsOpen(): void
    {
        self::assertSame(
            IamConfig::EVERYONE_SHARES_DISABLED,
            $this->everyonePolicy(registration: null, everyone: null),
        );
        self::assertSame(
            IamConfig::EVERYONE_SHARES_DISABLED,
            $this->everyonePolicy(registration: '1', everyone: 'yes'),
        );
    }

    public function testMissingEveryonePolicyKeepsCompanyDefaultWhenSignUpIsClosed(): void
    {
        self::assertSame(
            IamConfig::EVERYONE_SHARES_ANY_OWNER,
            $this->everyonePolicy(registration: '0', everyone: null),
        );
    }

    public function testStoredEveryonePolicyIsHonoured(): void
    {
        self::assertSame(
            IamConfig::EVERYONE_SHARES_ANY_OWNER,
            $this->everyonePolicy(registration: '1', everyone: IamConfig::EVERYONE_SHARES_ANY_OWNER),
        );
    }

    public function testPerUserEveryoneRowNarrowsButNeverWidensTheGlobalPolicy(): void
    {
        $iam = $this->everyoneRows(
            global: IamConfig::EVERYONE_SHARES_ANY_OWNER,
            perUser: [4 => IamConfig::EVERYONE_SHARES_ADMINS_ONLY, 5 => 'garbage'],
        );
        self::assertSame(IamConfig::EVERYONE_SHARES_ADMINS_ONLY, $iam->everyoneSharesPolicy(4));
        // An unrecognized per-user value falls back to the global row, not to the sign-up rule.
        self::assertSame(IamConfig::EVERYONE_SHARES_ANY_OWNER, $iam->everyoneSharesPolicy(5));
        self::assertSame(IamConfig::EVERYONE_SHARES_ANY_OWNER, $iam->everyoneSharesPolicy(9));
        self::assertTrue($iam->isEveryoneAudienceEnabled());

        $closed = $this->everyoneRows(
            global: IamConfig::EVERYONE_SHARES_DISABLED,
            perUser: [4 => IamConfig::EVERYONE_SHARES_ANY_OWNER],
        );
        self::assertSame(IamConfig::EVERYONE_SHARES_DISABLED, $closed->everyoneSharesPolicy(4));
        self::assertFalse($closed->isEveryoneAudienceEnabled());
    }

    public function testOnlyPlatformEveryoneGrantsReachAccountsWhileTheAudienceIsOff(): void
    {
        $person = (new Share())->setSubjectType(Share::SUBJECT_EVERYONE)->setGrantedBy(7);
        $platform = (new Share())->setSubjectType(Share::SUBJECT_EVERYONE)->setGrantedBy(Share::PLATFORM_GRANTOR);
        $direct = (new Share())->setSubjectType(Share::SUBJECT_USER)->setSubjectId(3)->setGrantedBy(7);

        $off = $this->everyoneRows(global: IamConfig::EVERYONE_SHARES_DISABLED, perUser: []);
        self::assertFalse($off->everyoneShareReaches($person));
        self::assertTrue($off->everyoneShareReaches($platform));
        self::assertTrue($off->everyoneShareReaches($direct));

        $on = $this->everyoneRows(global: IamConfig::EVERYONE_SHARES_ADMINS_ONLY, perUser: []);
        self::assertTrue($on->everyoneShareReaches($person));
        self::assertTrue($on->everyoneShareReaches($platform));
    }

    public function testTheListFilterReadsThePolicyOnceForAnyNumberOfRows(): void
    {
        $config = $this->createMock(ConfigRepository::class);
        $config->expects(self::once())->method('getValue')->willReturn(IamConfig::EVERYONE_SHARES_DISABLED);
        $reaches = (new IamConfig($config))->everyoneShareReachesFilter();

        $person = (new Share())->setSubjectType(Share::SUBJECT_EVERYONE)->setGrantedBy(7);
        $platform = (new Share())->setSubjectType(Share::SUBJECT_EVERYONE)->setGrantedBy(Share::PLATFORM_GRANTOR);
        $group = (new Share())->setSubjectType(Share::SUBJECT_GROUP)->setSubjectId(2)->setGrantedBy(7);

        // Platform and non-everyone rows never touch the policy at all.
        self::assertTrue($reaches($platform));
        self::assertTrue($reaches($group));
        self::assertFalse($reaches($person));
        self::assertFalse($reaches($person));
        self::assertFalse($reaches($person));
    }

    /**
     * The install's rows of the partner settings. A row of an account is
     * never asked for: no account turns the pages on for itself.
     */
    private function partnerRows(?string $enabled, ?string $activeDays = null, ?FeatureFlagEnv $flags = null): IamConfig
    {
        $config = $this->createMock(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting) use ($enabled, $activeDays): ?string {
                self::assertSame(0, $ownerId);
                self::assertSame(IamConfig::CONFIG_GROUP, $group);

                return match ($setting) {
                    IamConfig::KEY_PARTNERS_ENABLED => $enabled,
                    IamConfig::KEY_PARTNERS_ACTIVE_DAYS => $activeDays,
                    default => null,
                };
            }
        );

        return new IamConfig($config, $flags);
    }

    /**
     * @param array<int, string> $perUser
     */
    private function everyoneRows(string $global, array $perUser): IamConfig
    {
        $config = $this->createMock(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting) use ($global, $perUser): ?string {
                if (IamConfig::CONFIG_GROUP !== $group || IamConfig::KEY_EVERYONE_SHARES !== $setting) {
                    return null;
                }

                return 0 === $ownerId ? $global : ($perUser[$ownerId] ?? null);
            }
        );

        return new IamConfig($config);
    }

    private function everyonePolicy(?string $registration, ?string $everyone): string
    {
        $previous = $_ENV[RegistrationConfig::ENV_VAR] ?? null;
        unset($_ENV[RegistrationConfig::ENV_VAR]);
        try {
            $config = $this->createMock(ConfigRepository::class);
            $config->method('getValue')->willReturnCallback(
                static function (int $ownerId, string $group, string $setting) use ($registration, $everyone): ?string {
                    if (0 !== $ownerId) {
                        return null;
                    }
                    if (RegistrationConfig::CONFIG_GROUP === $group && RegistrationConfig::KEY_ENABLED === $setting) {
                        return $registration;
                    }
                    if (IamConfig::CONFIG_GROUP === $group && IamConfig::KEY_EVERYONE_SHARES === $setting) {
                        return $everyone;
                    }

                    return null;
                }
            );
            $iam = new IamConfig($config, null, new RegistrationConfig($config));

            return $iam->everyoneSharesPolicy(null);
        } finally {
            if (null === $previous) {
                unset($_ENV[RegistrationConfig::ENV_VAR]);
            } else {
                $_ENV[RegistrationConfig::ENV_VAR] = $previous;
            }
        }
    }
}
