<?php

declare(strict_types=1);

namespace App\Service\Widget\Turn;

use App\Entity\User;
use App\Entity\Widget;
use App\Entity\WidgetSession;
use App\Service\Http\AddressBucket;
use App\Service\Http\ClientAddress;
use App\Service\Http\LimitWindow;
use App\Service\Widget\InvalidWidgetSessionId;
use App\Service\Widget\WidgetDomainGuard;
use App\Service\Widget\WidgetRequestRefused;
use App\Service\Widget\WidgetService;
use App\Service\Widget\WidgetSessionResolver;
use App\Service\Widget\WidgetSessionService;
use App\Service\Widget\WidgetVisitorIdentity;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * First stage of a widget turn: admits the visitor's message or refuses it
 * with the answer the widget shows. In order: the body, the widget and its
 * owner's limits, the embedding domain, the connection's window, the
 * visitor's session, the session's message limit (not for the owner's
 * internal session) and the owner. The session's first message records the
 * visitor's country. The visitor's id is kept only when the embedding site
 * signed it.
 *
 * The connection's window (`WIDGET_MESSAGE_IP_LIMIT` per minute) comes
 * before the session: the caller chooses the session id, so without it a
 * script gets a fresh session, and a fresh session limit, for every message.
 */
final readonly class WidgetTurnGate
{
    public function __construct(
        private WidgetService $widgets,
        private WidgetDomainGuard $domains,
        private WidgetSessionResolver $sessionResolver,
        private WidgetSessionService $sessions,
        private EntityManagerInterface $em,
        private WidgetVisitorIdentity $visitorIdentity,
        #[Autowire(service: 'app.limit_window.widget_messages')]
        private LimitWindow $connectionWindow,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws WidgetRequestRefused
     */
    public function admit(string $widgetId, Request $request): WidgetTurn
    {
        $data = json_decode($request->getContent(), true);
        if (null === $data) {
            throw WidgetRequestRefused::json(['error' => 'Invalid JSON in request body'], Response::HTTP_BAD_REQUEST);
        }
        if (!is_array($data) || empty($data['sessionId']) || !is_scalar($data['sessionId']) || !\array_key_exists('text', $data) || !is_scalar($data['text'])) {
            throw WidgetRequestRefused::json(['error' => 'Missing required fields: sessionId, text'], Response::HTTP_BAD_REQUEST);
        }
        $files = !empty($data['files']) && is_array($data['files']) ? $data['files'] : [];
        if (empty($data['text']) && [] === $files) {
            throw WidgetRequestRefused::json(['error' => 'Missing required fields: sessionId, text'], Response::HTTP_BAD_REQUEST);
        }

        $widget = $this->widgets->getWidgetById($widgetId)
            ?? throw WidgetRequestRefused::json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        if (!$this->widgets->isWidgetActive($widget)) {
            throw WidgetRequestRefused::json(['error' => 'Widget is not active', 'reason' => 'owner_limits_exceeded'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $config = $widget->getConfig();
        $this->domains->check($config, $request, $widget->getOwnerId());
        $this->checkConnectionWindow($widgetId, $request);

        try {
            $session = $this->sessionResolver->resolve($request, $widget, (string) $data['sessionId']);
        } catch (InvalidWidgetSessionId $invalid) {
            throw WidgetRequestRefused::json(['error' => $invalid->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        $this->recordCountry($session, $request);
        $heldForOperator = in_array($session->getMode(), [WidgetSession::MODE_HUMAN, WidgetSession::MODE_WAITING], true);

        if (!$session->isInternalMode()) {
            $this->checkSessionLimit($session, $config);
        }

        return new WidgetTurn(
            widget: $widget,
            owner: $this->owner($widget),
            session: $session,
            config: $config,
            text: (string) $data['text'],
            files: $files,
            externalUserId: $this->visitorIdentity->verified($widget, $data),
            heldForOperator: $heldForOperator,
        );
    }

    /**
     * Same answer as the session's own per-minute limit, so the widget shows
     * what it already shows for a visitor who writes too fast.
     */
    private function checkConnectionWindow(string $widgetId, Request $request): void
    {
        $address = ClientAddress::resolve($request);
        $retryAfter = $this->connectionWindow->take(AddressBucket::of($address));
        if (null === $retryAfter) {
            return;
        }
        $this->logger->warning('Widget message refused: per-connection limit reached', ['widget_id' => $widgetId, 'ip' => $address, 'setting' => 'WIDGET_MESSAGE_IP_LIMIT']);

        throw WidgetRequestRefused::json(['error' => 'Rate limit exceeded', 'reason' => 'connection_limit_exceeded', 'remaining' => 0, 'retryAfter' => $retryAfter], Response::HTTP_TOO_MANY_REQUESTS);
    }

    /** Cloudflare's geolocation header, kept from the session's first message on. */
    private function recordCountry(WidgetSession $session, Request $request): void
    {
        if (null !== $session->getCountry()) {
            return;
        }
        $country = $request->headers->get('CF-IPCountry');
        if (null !== $country && '' !== $country) {
            $session->setCountry($country);
            $this->em->flush();
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function checkSessionLimit(WidgetSession $session, array $config): void
    {
        $limit = $this->sessions->checkSessionLimit($session, (int) ($config['messageLimit'] ?? WidgetSessionService::DEFAULT_MAX_MESSAGES));
        if (!$limit['allowed']) {
            throw WidgetRequestRefused::json(['error' => 'Rate limit exceeded', 'reason' => $limit['reason'], 'remaining' => $limit['remaining'], 'retryAfter' => $limit['retry_after']], Response::HTTP_TOO_MANY_REQUESTS);
        }
    }

    private function owner(Widget $widget): User
    {
        $ownerId = $widget->getOwnerId();
        $owner = $ownerId ? $this->em->getRepository(User::class)->find($ownerId) : null;
        if (!$owner instanceof User) {
            throw WidgetRequestRefused::json(['error' => 'Widget owner not found'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $owner;
    }
}
