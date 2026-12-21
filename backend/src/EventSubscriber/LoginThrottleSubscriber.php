<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Service\Auth\LoginAttempt;
use App\Service\Auth\LoginRateLimited;
use App\Service\Auth\LoginThrottle;
use App\Service\Http\ClientAddress;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Puts {@see LoginThrottle} around the password sign-in route.
 *
 * Before the controller: a full window answers 429 with `Retry-After`, and
 * the password is never checked. An address that is not text is refused
 * here, so the controller only ever looks up the address the window counted.
 *
 * After the controller: its 401 (wrong password or no such account) counts
 * as a failure, its 2xx clears the address window. Every other answer (a
 * failed human check, an unverified address, a suspended account) counts
 * for nothing. Only an attempt this listener let through is counted: a 401
 * the firewall gave before the controller ran never reached the password.
 *
 * Priority 7 is behind the router (32), the setup lockdown (9) and the
 * firewall (8), so the route name is known and a closed installation still
 * answers for itself.
 */
final readonly class LoginThrottleSubscriber
{
    public const CODE = 'LOGIN_RATE_LIMITED';

    private const ROUTE = 'api_auth_login';
    private const ATTEMPT_ATTRIBUTE = '_login_attempt';

    public function __construct(
        private LoginThrottle $throttle,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(priority: 7)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || self::ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        $data = json_decode($request->getContent(), true);
        $email = is_array($data) ? ($data['email'] ?? '') : '';
        if (!is_string($email)) {
            $event->setResponse(new JsonResponse(['error' => 'Email and password required'], Response::HTTP_BAD_REQUEST));

            return;
        }

        try {
            $request->attributes->set(self::ATTEMPT_ATTRIBUTE, $this->throttle->begin($email, ClientAddress::resolve($request)));
        } catch (LoginRateLimited $refused) {
            $event->setResponse(new JsonResponse(
                ['error' => 'Too many sign-in attempts. Please wait a few minutes and try again.', 'code' => self::CODE],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $refused->retryAfterSeconds],
            ));
        }
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $attempt = $request->attributes->get(self::ATTEMPT_ATTRIBUTE);
        if (!$event->isMainRequest() || !$attempt instanceof LoginAttempt) {
            return;
        }
        $request->attributes->remove(self::ATTEMPT_ATTRIBUTE);

        $response = $event->getResponse();
        try {
            $this->throttle->finish($attempt, match (true) {
                Response::HTTP_UNAUTHORIZED === $response->getStatusCode() => false,
                $response->isSuccessful() => true,
                default => null,
            });
        } catch (\Throwable $e) {
            // The controller has answered; a counter that cannot be written
            // must not replace that answer. The attempt's places free
            // themselves.
            $this->logger->error('Sign-in attempt could not be counted', ['error' => $e->getMessage()]);
        }
    }
}
