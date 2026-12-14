<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Repository\UserRepository;
use App\Service\Client\ClientContextResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * When an account was last active, and how (BUSER.BLASTACTIVE / BLASTACTIVEVIA).
 *
 * Fed by every sign-in and token refresh ({@see TokenService}), by every call
 * a firewall authenticated ({@see \App\Security\AccountActivitySubscriber}),
 * and by the channel turns that act as the account: mail, WhatsApp and
 * Telegram. At most one write per account and minute
 * ({@see UserRepository::touchLastActive()}).
 */
final readonly class AccountActivityRecorder
{
    public function __construct(
        private UserRepository $users,
        private RequestStack $requests,
        private ClientContextResolver $clients,
    ) {
    }

    public function record(User $user, AccountActivityChannel $via): void
    {
        $this->users->touchLastActive($user, $via, time());
    }

    /** A sign-in of any kind or a token refresh, in the web app or the mobile app. */
    public function recordSignIn(User $user): void
    {
        $request = $this->requests->getCurrentRequest();
        $this->record($user, null === $request ? AccountActivityChannel::Web : $this->sessionChannel($request));
    }

    /** The web app, or the mobile app when the request carries its user agent. */
    public function sessionChannel(Request $request): AccountActivityChannel
    {
        return $this->clients->fromRequest($request)->isMobileApp ? AccountActivityChannel::App : AccountActivityChannel::Web;
    }
}
