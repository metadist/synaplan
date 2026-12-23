<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Service\Http\AddressBucket;
use App\Service\Http\ClientAddress;
use App\Service\Http\LimitWindow;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Visitor messages to widgets per connection (`WIDGET_MESSAGE_IP_LIMIT` per
 * minute), over all widgets and sessions.
 *
 * A widget session has limits of its own, but the caller chooses the session
 * id, so a script gets a fresh session, and a fresh session limit, for every
 * message. Every public way a visitor's message arrives asks here before it
 * looks the session up, and they all count in the same window: the widget's
 * own message route and the chat stream called with the widget headers.
 */
final readonly class WidgetConnectionLimit
{
    public const REASON = 'connection_limit_exceeded';

    public function __construct(
        #[Autowire(service: 'app.limit_window.widget_messages')]
        private LimitWindow $window,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Counts one message of the request's connection.
     *
     * @return array{error: string, reason: string, remaining: int, retryAfter: int}|null the 429 answer while the window is full, in the shape of the
     *                                                                                    session's own per-minute limit, so the widget shows what it
     *                                                                                    already shows for a visitor who writes too fast; null when
     *                                                                                    the message fits
     */
    public function refusal(string $widgetId, Request $request): ?array
    {
        $address = ClientAddress::resolve($request);
        $retryAfter = $this->window->take(AddressBucket::of($address));
        if (null === $retryAfter) {
            return null;
        }
        $this->logger->warning('Widget message refused: per-connection limit reached', ['widget_id' => $widgetId, 'ip' => $address, 'setting' => 'WIDGET_MESSAGE_IP_LIMIT']);

        return ['error' => 'Rate limit exceeded', 'reason' => self::REASON, 'remaining' => 0, 'retryAfter' => $retryAfter];
    }
}
