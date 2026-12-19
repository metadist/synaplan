<?php

declare(strict_types=1);

namespace App\Tests\Integration\Iam;

use App\Entity\PartnerCustomer;
use App\Repository\ConfigRepository;
use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Partner\PartnerRoles;
use App\Tests\Support\PartnerRegistryFixture;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What an account is in the partner hierarchy, as the pages and routes of
 * a distributor and of a partner's manager ask it.
 */
final class PartnerRolesTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testThePeopleTheVariableNamesGetTheirRoleWithoutACommand(): void
    {
        $this->switch(true);
        $slug = 'roles-'.bin2hex(random_bytes(4));
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $distributor = $fixture->account($this->mail('distributor'));
        $manager = $fixture->account($this->mail('manager'));
        $unverified = $fixture->account($this->mail('unverified'), false);
        $stranger = $fixture->account($this->mail('stranger'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [[
            'slug' => $slug,
            'name' => 'Roles',
            'distributor' => strtoupper((string) $distributor->getMail()),
            'managers' => [$manager->getMail(), $unverified->getMail()],
        ]]);
        $roles = $this->roles($fixture);
        self::assertNull(self::getContainer()->get(PartnerRepository::class)->findBySlug($slug), 'Nothing ran app:partners:sync.');

        $ofDistributor = $roles->of($distributor);
        self::assertTrue($ofDistributor->isDistributor());
        self::assertSame([$slug], array_map(static fn ($partner): string => $partner->getSlug(), $ofDistributor->distributes));
        self::assertNull($ofDistributor->manages);

        $ofManager = $roles->of($manager);
        self::assertFalse($ofManager->isDistributor());
        self::assertSame($slug, $ofManager->manages?->getSlug());
        $link = $fixture->customers->of((int) $manager->getId());
        self::assertSame(PartnerCustomer::ROLE_MANAGER, $link['role'] ?? null);
        self::assertSame(PartnerCustomer::ROLE_VIA_ENVIRONMENT, $link['roleVia'] ?? null);

        self::assertNull($roles->of($unverified)->manages, 'An address nobody verified names no manager.');
        $ofStranger = $roles->of($stranger);
        self::assertFalse($ofStranger->isDistributor());
        self::assertNull($ofStranger->manages);
    }

    public function testAPersonTheVariableNoLongerNamesLosesTheRoleWithTheNextRequest(): void
    {
        $this->switch(true);
        $slug = 'roles-'.bin2hex(random_bytes(4));
        $accounts = new PartnerRegistryFixture(self::getContainer());
        $distributor = $accounts->account($this->mail('distributor'));
        $successor = $accounts->account($this->mail('successor'));
        $manager = $accounts->account($this->mail('manager'));
        $named = $this->roles(new PartnerRegistryFixture(self::getContainer(), [[
            'slug' => $slug,
            'name' => 'Roles',
            'distributor' => $distributor->getMail(),
            'managers' => [$manager->getMail()],
        ]]));
        self::assertTrue($named->of($distributor)->isDistributor());
        self::assertSame($slug, $named->of($manager)->manages?->getSlug());

        // A rollout names another distributor and no manager. Nothing runs
        // a sync, and no administrator opens the list.
        $changed = new PartnerRegistryFixture(self::getContainer(), [['slug' => $slug, 'name' => 'Roles', 'distributor' => $successor->getMail()]]);
        $roles = $this->roles($changed);

        self::assertFalse($roles->of($distributor)->isDistributor());
        self::assertNull($roles->of($manager)->manages);
        self::assertSame(PartnerCustomer::ROLE_CUSTOMER, $changed->customers->of((int) $manager->getId())['role'] ?? null, 'The account stays a customer.');
        self::assertTrue($roles->of($successor)->isDistributor());
    }

    public function testAnEntryThatLeftTheVariableTakesItsManagersAlongAndLeavesTheDistributor(): void
    {
        $this->switch(true);
        $slug = 'roles-'.bin2hex(random_bytes(4));
        $accounts = new PartnerRegistryFixture(self::getContainer());
        $distributor = $accounts->account($this->mail('distributor'));
        $manager = $accounts->account($this->mail('manager'));
        (new PartnerRegistryFixture(self::getContainer(), [[
            'slug' => $slug,
            'name' => 'Roles',
            'distributor' => $distributor->getMail(),
            'managers' => [$manager->getMail()],
        ]]))->registry->sync();

        $roles = $this->roles(new PartnerRegistryFixture(self::getContainer()));

        self::assertNull($roles->of($manager)->manages, 'Nobody names the manager any more.');
        self::assertTrue($roles->of($distributor)->isDistributor(), 'The row keeps its distributor; an administrator changes it from now on.');
    }

    public function testNobodyHasARoleWhileTheSwitchIsOff(): void
    {
        $this->switch(false);
        $slug = 'roles-off-'.bin2hex(random_bytes(4));
        $fixture = new PartnerRegistryFixture(self::getContainer());
        $both = $fixture->account($this->mail('both'));
        $fixture = new PartnerRegistryFixture(self::getContainer(), [[
            'slug' => $slug,
            'name' => 'Off',
            'distributor' => $both->getMail(),
            'managers' => [$both->getMail()],
        ]]);
        $fixture->registry->sync();

        $role = $this->roles($fixture)->of($both);

        self::assertFalse($role->isDistributor());
        self::assertNull($role->manages);
    }

    private function roles(PartnerRegistryFixture $fixture): PartnerRoles
    {
        return new PartnerRoles(
            self::getContainer()->get(IamConfig::class),
            $fixture->registry,
            self::getContainer()->get(PartnerRepository::class),
            self::getContainer()->get(PartnerCustomerRepository::class),
            new NullLogger(),
        );
    }

    private function switch(bool $on): void
    {
        self::getContainer()->get(ConfigRepository::class)
            ->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_PARTNERS_ENABLED, $on ? '1' : '0');
    }

    private function mail(string $label): string
    {
        return $label.'-'.bin2hex(random_bytes(5)).'@example.test';
    }
}
