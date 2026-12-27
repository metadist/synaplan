<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Service\Auth\Provider\PartnerAccountGate;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Rejects authentication for suspended or banned accounts (Apple Guideline 1.2:
 * "the ability to block abusive users").
 *
 * Wired as the firewall `user_checker`, so it runs for EVERY authenticator
 * (cookie/bearer token, API key, OIDC) — a suspended user's existing tokens stop
 * working immediately, no per-authenticator duplication. Password login has its
 * own explicit check in AuthController for a cleaner error message.
 *
 * An account a sign-in partner manages is refused, too, while that partner
 * is unknown or turned off ({@see PartnerAccountGate}). So is a local test
 * account outside a development install ({@see LocalTestAccountGate}).
 */
final class AccountStatusChecker implements UserCheckerInterface
{
    public function __construct(
        private readonly PartnerAccountGate $partners,
        private readonly LocalTestAccountGate $localTestAccounts,
    ) {
    }

    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        // A pending-payment account passes here so it can sign in and open
        // checkout. PendingPaymentSubscriber answers ACCOUNT_PENDING_PAYMENT
        // on every other request. API keys never get this far: their
        // authenticator requires an active owner.
        $closed = AccountAccess::signIn($user);
        if (null !== $closed) {
            throw new CustomUserMessageAccountStatusException(AccountAccess::message($closed));
        }

        if (!$this->partners->admits($user)) {
            throw new CustomUserMessageAccountStatusException(AccountAccess::message(AccountAccess::PARTNER_UNAVAILABLE));
        }

        if (!$this->localTestAccounts->admits($user)) {
            throw new CustomUserMessageAccountStatusException(AccountAccess::message(AccountAccess::SUSPENDED));
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        // No post-authentication checks required.
    }
}
