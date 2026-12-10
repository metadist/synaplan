<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiKey;
use Monolog\Attribute\WithMonologChannel;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records which routes a {@see ApiKeyScope::LEGACY} key calls, so each one
 * can later be replaced by a key with only the scopes its app uses.
 *
 * One `notice` line per key, method, route name and status, at most once a
 * day: the lines list what a key needs without one line per request of a
 * busy integration. The route name, not the path, so no ids or file names
 * from the address reach the log. Keys with any other scope list are not
 * logged. The channel has its own `notice` handler, so the lines are kept
 * even when `LOG_LEVEL` is `warning`.
 */
#[WithMonologChannel('legacy_api_key')]
final readonly class LegacyApiKeyUsageSubscriber implements EventSubscriberInterface
{
    public const MESSAGE = 'Legacy API key used';
    public const UNMATCHED_ROUTE = 'unmatched';
    public const REPEAT_WINDOW_SECONDS = 86400;

    private const CACHE_PREFIX = 'legacy_api_key_usage.';

    public function __construct(
        private LoggerInterface $logger,
        private CacheItemPoolInterface $cache,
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
        $context = [
            'key_id' => $apiKey->getId(),
            'owner_id' => $apiKey->getOwnerId(),
            'method' => $request->getMethod(),
            'route' => \is_string($route) && '' !== $route ? $route : self::UNMATCHED_ROUTE,
            'status' => $event->getResponse()->getStatusCode(),
        ];

        if ($this->seenRecently($context)) {
            return;
        }

        $this->logger->notice(self::MESSAGE, $context);
    }

    /**
     * True when the same line was written within the repeat window. A cache
     * that cannot be reached never hides a line and never fails the request.
     *
     * @param array<string, int|string|null> $context
     */
    private function seenRecently(array $context): bool
    {
        try {
            $item = $this->cache->getItem(self::CACHE_PREFIX.hash('xxh128', implode("\0", array_map(strval(...), $context))));
            if ($item->isHit()) {
                return true;
            }
            $item->set(true);
            $item->expiresAfter(self::REPEAT_WINDOW_SECONDS);
            $this->cache->save($item);
        } catch (\Throwable) {
            return false;
        }

        return false;
    }
}
