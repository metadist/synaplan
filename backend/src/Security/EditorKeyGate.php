<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiKey;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Office\Assistant\EditorAssistantSession;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The key Synaplan made for the office editor is answered only while the
 * assistant is switched on for its owner and they have a document open
 * ({@see EditorAssistantSession}). The plan is checked where every API key
 * is ({@see ApiKeyAuthenticator}).
 *
 * The key sits in an editor that is already open. Without this check it would
 * go on sending the document to a provider after an administrator switched the
 * assistant off, and it would work for whoever read it long after the editor
 * was closed. The check stands in front of every route of the gateway, so a
 * new one cannot forget it.
 */
final readonly class EditorKeyGate implements EventSubscriberInterface
{
    public const CODE = 'editor_assistant_closed';

    private const GATEWAY = '/v1/';

    public function __construct(
        private DocumentToolsConfig $switches,
        private EditorAssistantSession $session,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // After the scopes (6): a path the key does not cover is answered there.
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 5],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), self::GATEWAY) || !ModelsOnlyKey::reachedAsEditor($request)) {
            return;
        }
        $key = $request->attributes->get('api_key');
        if (!$key instanceof ApiKey) {
            return;
        }
        $ownerId = $key->getOwnerId();
        if ($this->switches->isEditorAssistantEnabled($ownerId) && $this->session->isOpen($ownerId)) {
            return;
        }

        $this->logger->info('The key of the office editor was refused: the assistant is off or no document is open', [
            'key_id' => $key->getId(),
            'owner_id' => $ownerId,
            'path' => $request->getPathInfo(),
        ]);
        $event->setResponse(new JsonResponse([
            'error' => [
                'message' => 'The assistant of the office editor is switched off, or the document is not open any more. Open the document again.',
                'type' => 'invalid_request_error',
                'param' => null,
                'code' => self::CODE,
            ],
        ], Response::HTTP_FORBIDDEN));
    }
}
