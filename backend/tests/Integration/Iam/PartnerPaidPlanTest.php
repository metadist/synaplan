<?php

declare(strict_types=1);

namespace App\Tests\Integration\Iam;

use App\Service\Auth\Provider\OidcPartnerPlan;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
use App\Service\Iam\Partner\PartnerManagesPlanException;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Tests\Support\OidcProvidersFixture;
use App\Tests\Support\PartnerRegistryFixture;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A sign-in partner that pays for its people: the level comes from the
 * partner's entry or the person's token, the account is noted as a customer
 * of that partner, and the partner manages its plan for as long as the
 * entry says so.
 */
final class PartnerPaidPlanTest extends KernelTestCase
{
    private const ACME = 'https://login.acme.example/realms/main';

    private EntityManagerInterface $em;
    private LevelGrantService $grants;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->grants = self::getContainer()->get(LevelGrantService::class);
    }

    public function testTheFirstSignInGivesThePartnersLevelAndNotesWhereTheAccountCameFrom(): void
    {
        $acme = $this->acme(new OidcPartnerPlan(true, 'CORE', 'https://portal.acme.example/account'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $acme);

        $user = $fixture->accounts()->signIn($acme, $this->claims('first'));

        self::assertSame('CORE', $user->getUserLevel());
        self::assertSame('CORE', $this->grants->levelFrom($user, LevelGrantSource::PARTNER));
        $views = $this->grants->views($user);
        self::assertSame(['partner'], array_column($views, 'source'));
        self::assertSame('acme', $views[0]['reference'], 'The grant names the partner that pays.');
        self::assertSame('oidc', $fixture->customers->of((int) $user->getId())['via'] ?? null);
        $manager = $this->plans($acme)->managerOf($user);
        self::assertSame(['acme', 'ACME', 'https://portal.acme.example/account'], [$manager?->slug, $manager?->name, $manager?->accountUrl]);
        self::assertFalse($manager?->ownPlan, 'The account bought nothing itself.');
    }

    public function testAnAccountThatStillHoldsItsOwnSubscriptionIsToldSoWhateverItGrantsNow(): void
    {
        $acme = $this->acme(new OidcPartnerPlan(true, 'CORE', 'https://portal.acme.example/account'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $acme);
        $user = $fixture->accounts()->signIn($acme, $this->claims('own-plan'));
        $plans = $this->plans($acme);

        foreach (['active', 'grace_period', 'on_hold', 'past_due', 'paused'] as $status) {
            $user->setSubscriptionData(['source' => 'google', 'status' => $status, 'purchase_token' => 'token-held']);
            self::assertTrue($plans->managerOf($user)?->ownPlan, $status.': the person must stay able to end what they pay for themselves.');
        }
        foreach (['canceled', 'expired', 'refunded'] as $status) {
            $user->setSubscriptionData(['source' => 'google', 'status' => $status, 'purchase_token' => 'token-held']);
            self::assertFalse($plans->managerOf($user)?->ownPlan, $status.': that subscription is over.');
        }
    }

    public function testAStoreSellsNoNewPlanButTheHeldSubscriptionKeepsReporting(): void
    {
        $acme = $this->acme(new OidcPartnerPlan(true, 'CORE'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $acme);
        $user = $fixture->accounts()->signIn($acme, $this->claims('store'));
        $plans = $this->plans($acme);

        try {
            $plans->refuseNewStorePlan($user, 'token-new');
            self::fail('An account without a subscription of its own buys none in a store.');
        } catch (PartnerManagesPlanException $refused) {
            self::assertSame('ACME', $refused->manager->name);
        }

        // On hold: no level is granted, and the subscription is still the person's to recover.
        $user->setSubscriptionData(['source' => 'google', 'status' => 'on_hold', 'purchase_token' => 'token-held']);
        $plans->refuseNewStorePlan($user, 'token-held');

        $this->expectException(PartnerManagesPlanException::class);
        $plans->refuseNewStorePlan($user, 'token-other');
    }

    public function testAnAccountThatPaysForItselfBuysInAStoreAsBefore(): void
    {
        $free = $this->acme(new OidcPartnerPlan());
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $free);
        $user = $fixture->accounts()->signIn($free, $this->claims('free'));

        $this->plans($free)->refuseNewStorePlan($user, 'token-new');

        self::assertNull($this->plans($free)->managerOf($user));
    }

    public function testTheTokenNamesThePersonsOwnLevelAndAddressAndALaterSignInFollowsIt(): void
    {
        $acme = $this->acme(new OidcPartnerPlan(true, 'EDU', 'https://portal.acme.example/', 'synaplan_level', 'synaplan_account_url'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $acme);
        $claims = $this->claims('own');

        $user = $fixture->accounts()->signIn($acme, ['synaplan_level' => 'PRO', 'synaplan_account_url' => 'https://portal.acme.example/u/1001'] + $claims);
        self::assertSame('PRO', $user->getUserLevel());
        self::assertSame('https://portal.acme.example/u/1001', $this->plans($acme)->managerOf($user)?->accountUrl);

        $fixture->accounts()->signIn($acme, ['synaplan_level' => 'CORE'] + $claims);
        $this->em->refresh($user);
        self::assertSame('CORE', $user->getUserLevel(), 'The partner moved the person to another plan.');
        self::assertSame('https://portal.acme.example/', $this->plans($acme)->managerOf($user)?->accountUrl, 'Without the claim the entry\'s address is back.');

        $fixture->accounts()->signIn($acme, ['synaplan_level' => 'BUSINESS'] + $claims);
        $this->em->refresh($user);
        self::assertSame('EDU', $user->getUserLevel(), 'A level the partner cannot give leaves the entry\'s.');
    }

    public function testAPartnerThatDoesNotPayLeavesItsPeopleAsTheyAre(): void
    {
        $acme = $this->acme(new OidcPartnerPlan());
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $acme);

        $user = $fixture->accounts()->signIn($acme, ['synaplan_level' => 'PRO', 'synaplan_account_url' => 'https://portal.acme.example/u/1'] + $this->claims('plain'));

        self::assertSame('NEW', $user->getUserLevel());
        self::assertSame([], $this->grants->views($user));
        self::assertArrayNotHasKey(PartnerPaidPlan::ACCOUNT_URL_KEY, $user->getUserDetails());
        self::assertNull($this->plans($acme)->managerOf($user));
    }

    public function testAPartnerThatStopsPayingTakesItsLevelBackAndKeepsWhatThePersonBought(): void
    {
        $paying = $this->acme(new OidcPartnerPlan(true, 'EDU', 'https://portal.acme.example/', '', 'synaplan_account_url'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $paying);
        $claims = $this->claims('stops');
        $user = $fixture->accounts()->signIn($paying, ['synaplan_account_url' => 'https://portal.acme.example/u/2'] + $claims);
        $this->grants->replace($user, LevelGrantSource::STRIPE, 'PRO', 'sub_test_own', null);
        self::assertSame('PRO', $user->getUserLevel());

        $plain = $this->acme(new OidcPartnerPlan());
        self::assertNull($this->plans($plain)->managerOf($user), 'The entry decides at once, before the next sign-in.');
        $fixture->accounts()->signIn($plain, $claims);
        $this->em->refresh($user);

        self::assertNull($this->grants->levelFrom($user, LevelGrantSource::PARTNER));
        self::assertSame('PRO', $user->getUserLevel(), 'The person\'s own subscription still counts.');
        self::assertArrayNotHasKey(PartnerPaidPlan::ACCOUNT_URL_KEY, $user->getUserDetails());
    }

    public function testOnlyThePartnersOwnPeopleAreManagedAndOnlyWhileThePartnerIsOn(): void
    {
        $paying = $this->acme(new OidcPartnerPlan(true, 'EDU'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [], $paying);
        $customer = $fixture->accounts()->signIn($paying, $this->claims('managed'));
        $local = $fixture->account('local-'.bin2hex(random_bytes(4)).'@example.test');

        self::assertNull($this->plans($paying)->managerOf($local), 'An account with a password is nobody\'s.');
        self::assertNull($this->plans($paying)->managerOf($customer)?->accountUrl, 'No address in the entry, none in the token: no link.');
        self::assertNotNull($this->plans($paying)->managerOf($customer));
        $off = OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-partner-acme-secret', enabled: false, plan: new OidcPartnerPlan(true, 'EDU'));
        self::assertNull($this->plans($off)->managerOf($customer));
        self::assertNull($this->plans()->managerOf($customer), 'A partner that left the configuration manages nobody.');
    }

    private function plans(OidcProvider ...$partners): PartnerPaidPlan
    {
        return new PartnerPaidPlan(OidcProvidersFixture::withPartners('', ...$partners), $this->grants, $this->em);
    }

    private function acme(OidcPartnerPlan $plan): OidcProvider
    {
        return OidcProvider::partner('acme', 'ACME', self::ACME, 'synaplan', 'test-partner-acme-secret', plan: $plan);
    }

    /**
     * @return array{sub: string, email: string, email_verified: bool}
     */
    private function claims(string $label): array
    {
        $unique = $label.'-'.bin2hex(random_bytes(5));

        return ['sub' => 'sub-'.$unique, 'email' => $unique.'@partner.example.test', 'email_verified' => true];
    }
}
