<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Auth\LoginThrottle;
use App\Service\Http\ClientAddress;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Puts {@see LoginThrottle} around the password sign-in route.
 *
 * Before the controller: a full window answers 429 with `Retry-After`, and
 * the password is never checked. After it: a 401 (wrong password or no such
 * account) counts as a failure, a 2xx clears the address window. Every other
 * answer (a failed human check, an unverified address, a suspended account)
 * leaves the windows alone.
 *
 * Priority 7 is behind the router (32), the setup lockdown (9) and the
 * firewall (8), so the route name is known and a closed installation still
 * answers for itself.
 */
final readonly class LoginThrottleSubscriber
{
    public const CODE = 'LOGIN_RATE_LIMITED';

    private const ROUTE = 'api_auth_login';

    public function __construct(
        private LoginThrottle $throttle,
    ) {
    }

    #[AsEventListener(priority: 7)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || self::ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        $wait = $this->throttle->retryAfter(self::email($request), ClientAddress::resolve($request));
        if (null === $wait) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => 'Too many sign-in attempts. Please wait a few minutes and try again.', 'code' => self::CODE],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $wait],
        ));
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || self::ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        $response = $event->getResponse();
        if (Response::HTTP_UNAUTHORIZED === $response->getStatusCode()) {
            $this->throttle->failed(self::email($request), ClientAddress::resolve($request));
        } elseif ($response->isSuccessful()) {
            $this->throttle->succeeded(self::email($request));
        }
    }

    private static function email(Request $request): string
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) && is_string($data['email'] ?? null) ? $data['email'] : '';
    }
}
