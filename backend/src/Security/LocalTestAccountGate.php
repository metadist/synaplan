<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Model\AccountOrigin;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps the local test accounts on a development install.
 *
 * {@see \App\Seed\LocalTestAccountSeeder} adds one account per seat to a
 * development install, with a password that is written in the
 * documentation. Such an account is usable only where the kernel
 * environment is `dev`. Everywhere else, production first of all, no token
 * is minted for it and the firewall refuses each of its requests. That
 * covers a row that reached another database through a restored dump or a
 * wrong env file. The doors that work without a session (a widget, a saved
 * task, inbound mail and messages) ask only for the account status: the
 * seeder suspends such a row at the next start of the backend, which
 * closes those too.
 *
 * The account is known by its origin, which only the door that creates an
 * account writes: `system` with the reference `localtest`. An account a
 * person made with the same address has another origin and is not touched.
 */
final readonly class LocalTestAccountGate
{
    /** The one kernel environment a local test account works in. */
    public const ENVIRONMENT = 'dev';

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    /** Whether the seeder of the local test accounts made this account. */
    public static function covers(User $user): bool
    {
        return AccountOrigin::REF_LOCAL_TEST === $user->getOriginRef()
            && AccountOrigin::System === $user->getOrigin();
    }

    /** Whether this install is a development install. */
    public function isLocalInstall(): bool
    {
        return self::ENVIRONMENT === $this->environment;
    }

    /** Every account on a development install, and every account but a local test account elsewhere. */
    public function admits(User $user): bool
    {
        return $this->isLocalInstall() || !self::covers($user);
    }
}
