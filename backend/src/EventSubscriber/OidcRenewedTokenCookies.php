<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Auth\OidcRequestToken;
use App\Service\Auth\OidcTokenService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * When a request renewed the person's identity provider tokens on the way
 * ({@see OidcRequestToken}), the browser gets the renewed set with the
 * answer, so an identity provider that accepts every refresh token once
 * keeps the session.
 *
 * A streamed answer has sent its headers before the renewal happens. Its
 * renewed tokens are not handed back: the browser keeps the set it has.
 */
#[AsEventListener(event: KernelEvents::RESPONSE)]
final readonly class OidcRenewedTokenCookies
{
    public function __construct(
        private OidcTokenService $oidc,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $renewed = $event->getRequest()->attributes->get(OidcRequestToken::RENEWED);
        if (!is_array($renewed) || !is_string($renewed['access_token'] ?? null) || '' === $renewed['access_token']) {
            return;
        }

        $this->oidc->storeOidcTokens(
            $event->getResponse(),
            $renewed['access_token'],
            is_string($renewed['refresh_token'] ?? null) ? $renewed['refresh_token'] : null,
            (int) ($renewed['expires_in'] ?? 300),
            is_string($renewed['provider'] ?? null) ? $renewed['provider'] : 'keycloak',
            is_string($renewed['id_token'] ?? null) ? $renewed['id_token'] : null,
        );
    }
}
