<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use App\Repository\ExternalIdentityRepository;
use App\Repository\PartnerCustomerRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\OidcPartnerAccounts;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\SignupPauseSwitch;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\Iam\Partner\PartnerCustomers;
use App\Service\Iam\Partner\PartnerEnvironment;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Service\Iam\Partner\PartnerRegistry;
use App\Service\Iam\Partner\PartnerSignInDoor;
use App\Service\ModelConfigService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The partner registry with an environment the test names: the `PARTNERS`
 * variable as a list, and the sign-in partners of `OIDC_PARTNER_ISSUERS`.
 * Everything else is the container's.
 */
final readonly class PartnerRegistryFixture
{
    public PartnerRegistry $registry;
    public PartnerCustomers $customers;
    public PartnerSignInDoor $door;

    /**
     * @param list<array<string, mixed>>|string $partners the `PARTNERS` variable, as a list or as raw text
     */
    public function __construct(
        private ContainerInterface $container,
        array|string $partners = [],
        OidcProvider ...$signIns,
    ) {
        $logger = new NullLogger();
        $this->customers = new PartnerCustomers(
            $container->get(PartnerCustomerRepository::class),
            $container->get(AuditLogWriter::class),
        );
        $this->registry = new PartnerRegistry(
            new PartnerEnvironment(is_string($partners) ? $partners : json_encode($partners, JSON_THROW_ON_ERROR), $logger),
            OidcProvidersFixture::withPartners('', ...$signIns),
            $container->get(PartnerRepository::class),
            $container->get(PartnerCustomerRepository::class),
            $this->customers,
            $container->get(UserRepository::class),
            $logger,
        );
        $this->door = new PartnerSignInDoor($this->registry, $this->customers, new OidcClaimResolver(), $logger);
    }

    /** The partner sign-in, wired to this registry or to the door the test names. */
    public function accounts(?SignupPauseSwitch $signupPause = null, ?LoggerInterface $logger = null, ?PartnerSignInDoor $door = null): OidcPartnerAccounts
    {
        return new OidcPartnerAccounts(
            $this->container->get(UserRepository::class),
            $this->container->get(EntityManagerInterface::class),
            $this->container->get(ExternalIdentityRepository::class),
            $this->container->get(ModelConfigService::class),
            $this->container->get(DirectoryGroupSync::class),
            $signupPause ?? $this->container->get(SignupPauseSwitch::class),
            $logger ?? new NullLogger(),
            $door ?? $this->door,
            $this->container->get(PartnerPaidPlan::class),
            FirstSignInLockFixture::inMemory(),
        );
    }

    /** An account with a password of its own, as a self sign-up makes it. */
    public function account(string $mail, bool $verified = true): User
    {
        $user = new User();
        $user->setMail($mail);
        $user->setType('WEB');
        $user->setProviderId('local');
        $user->setEmailVerified($verified);
        $user->setCreated(date('Y-m-d H:i:s'));
        $user->setUserDetails([]);
        $user->setPaymentDetails([]);
        $em = $this->container->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
