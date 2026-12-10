<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiKey;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records which routes a {@see ApiKeyScope::LEGACY} key calls, so each one
 * can later be replaced by a key with only the scopes its app uses.
 *
 * One `notice` line per request of a legacy key: key id, owner id, method,
 * route name and status. The route name, not the path, so no ids or file
 * names from the address reach the log. Keys with any other scope list are
 * not logged. The channel has its own `notice` handler, so the lines are
 * kept even when `LOG_LEVEL` is `warning`.
 */
#[WithMonologChannel('legacy_api_key')]
final readonly class LegacyApiKeyUsageSubscriber implements EventSubscriberInterface
{
    public const MESSAGE = 'Legacy API key used';
    public const UNMATCHED_ROUTE = 'unmatched';

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // Late, so the status is the one the client receives.
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -256],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $apiKey = $request->attributes->get('api_key');
        if (!$apiKey instanceof ApiKey || !ApiKeyScope::isLegacy($apiKey->getScopes())) {
            return;
        }

        $route = $request->attributes->get('_route');

        $this->logger->notice(self::MESSAGE, [
            'key_id' => $apiKey->getId(),
            'owner_id' => $apiKey->getOwnerId(),
            'method' => $request->getMethod(),
            'route' => \is_string($route) && '' !== $route ? $route : self::UNMATCHED_ROUTE,
            'status' => $event->getResponse()->getStatusCode(),
        ]);
    }
}
