<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Service\Auth\AccountActivityRecorder;
use App\Service\Auth\TokenService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * A call a firewall authenticated is activity of the account it acts as: the
 * web app and the mobile app with their session, an API key, Synaplan
 * Desktop, MCP, a connected cloud. A call an administrator makes as another
 * account is not that account's activity.
 */
final readonly class AccountActivitySubscriber implements EventSubscriberInterface
{
    public function __construct(
        private AccountActivityRecorder $activity,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLoginSuccess'];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        $request = $event->getRequest();
        if (!$user instanceof User || $request->attributes->has(TokenService::IMPERSONATOR_ATTRIBUTE)) {
            return;
        }

        $this->activity->record($user, $this->channel($request));
    }

    private function channel(Request $request): AccountActivityChannel
    {
        $path = $request->getPathInfo();
        if ('/mcp' === $path || str_starts_with($path, '/mcp/')) {
            return AccountActivityChannel::Mcp;
        }

        $apiKey = $request->attributes->get('api_key');
        if ($apiKey instanceof ApiKey) {
            return ApiKeyScope::isPairedDesktop($apiKey->getScopes()) ? AccountActivityChannel::Desktop : AccountActivityChannel::Api;
        }

        // A Synaplan session is the web app or the mobile app. A bearer token
        // of another issuer is the mobile app when it says so, else a client
        // acting for the person.
        $session = $this->activity->sessionChannel($request);
        if (AccountActivityChannel::App === $session
            || $request->attributes->has(CookieTokenAuthenticator::SESSION_ATTRIBUTE)
            || $request->attributes->has(QueryTokenAuthenticator::USER_ID_ATTRIBUTE)) {
            return $session;
        }

        return AccountActivityChannel::Api;
    }
}
