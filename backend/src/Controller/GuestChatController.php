<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Chat;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\Chat\GuestChatConfig;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Run\ChatRunService;
use App\Service\File\Office\DocumentExportService;
use App\Service\File\Office\DocumentThumbnailGenerator;
use App\Service\File\Office\OfficeConverterClient;
use App\Service\Media\MediaCancellationStore;
use App\Service\Message\MessageApiFormatter;
use Doctrine\ORM\EntityManagerInterface;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Guest Chat API Controller.
 *
 * PUBLIC endpoints (no authentication required) for the guest trial chat mode.
 */
#[Route('/api/v1/guest', name: 'api_guest_')]
#[OA\Tag(name: 'Guest')]
class GuestChatController extends AbstractController
{
    public function __construct(
        private GuestSessionService $guestSessionService,
        private GuestChatConfig $guestChatConfig,
        private EntityManagerInterface $em,
        private MessageRepository $messageRepository,
        private FileRepository $fileRepository,
        private MediaCancellationStore $cancellationStore,
        private MessageApiFormatter $messageApiFormatter,
        private ChatRunService $chatRunService,
        private LoggerInterface $logger,
        private string $uploadDir,
        private DocumentExportService $documentExportService,
        private OfficeConverterClient $officeConverter,
    ) {
    }

    /**
     * Server-side gate for GUEST_CHAT_ENABLED=false (issue #1517): every guest
     * endpoint refuses so disabling the trial is not merely cosmetic. Applied
     * uniformly (not just to session creation) so a stale client with a stored
     * session cannot keep using it after the operator turns the trial off.
     */
    private function denyWhenDisabled(): ?JsonResponse
    {
        if ($this->guestChatConfig->isEnabled()) {
            return null;
        }

        return $this->json([
            'error' => 'Guest chat is disabled on this instance.',
            'code' => GuestChatConfig::DISABLED_CODE,
        ], Response::HTTP_FORBIDDEN);
    }

    /**
     * Create or retrieve a guest session.
     *
     * If a valid, non-expired sessionId is provided, returns its current state.
     * Otherwise creates a new session with a server-generated UUID.
     * The client must never generate session IDs — they are always issued by the server.
     */
    #[Route('/session', name: 'session_create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/guest/session',
        summary: 'Create or retrieve a guest chat session',
        tags: ['Guest']
    )]
    #[OA\RequestBody(
        required: false,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'sessionId', type: 'string', description: 'Previously server-issued session ID for reconnection (optional)', example: 'a1b2c3d4-e5f6-7890-abcd-ef1234567890'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Guest session status',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'sessionId', type: 'string'),
                new OA\Property(property: 'remaining', type: 'integer'),
                new OA\Property(property: 'maxMessages', type: 'integer'),
                new OA\Property(property: 'limitReached', type: 'boolean'),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Guest chat is disabled on this instance (GUEST_CHAT_ENABLED=false)')]
    public function createSession(Request $request): JsonResponse
    {
        if ($denied = $this->denyWhenDisabled()) {
            return $denied;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $clientSessionId = $data['sessionId'] ?? null;

        if ($clientSessionId && Uuid::isValid($clientSessionId)) {
            $session = $this->guestSessionService->getSession($clientSessionId);
            if ($session && !$session->isExpired()) {
                return $this->json([
                    'sessionId' => $session->getSessionId(),
                    'chatId' => $session->getChatId(),
                    'remaining' => $this->guestSessionService->getRemainingMessages($session),
                    'maxMessages' => $session->getMaxMessages(),
                    'limitReached' => $this->guestSessionService->isLimitReached($session),
                ]);
            }
        }

        $sessionId = Uuid::v4()->toRfc4122();

        try {
            $session = $this->guestSessionService->createSession($sessionId, $request);
        } catch (\OverflowException) {
            return $this->json([
                'error' => 'Too many guest sessions. Please try again later or register for an account.',
            ], Response::HTTP_TOO_MANY_REQUESTS);
        } catch (\LogicException) {
            return $this->json([
                'error' => 'Session conflict. Please try again.',
            ], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'sessionId' => $session->getSessionId(),
            'chatId' => null,
            'remaining' => $this->guestSessionService->getRemainingMessages($session),
            'maxMessages' => $session->getMaxMessages(),
            'limitReached' => $this->guestSessionService->isLimitReached($session),
        ]);
    }

    /**
     * Get current guest session status.
     */
    #[Route('/session/{sessionId}', name: 'session_status', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/guest/session/{sessionId}',
        summary: 'Get guest session status',
        tags: ['Guest']
    )]
    #[OA\Parameter(
        name: 'sessionId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Guest session status',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'sessionId', type: 'string'),
                new OA\Property(property: 'remaining', type: 'integer'),
                new OA\Property(property: 'maxMessages', type: 'integer'),
                new OA\Property(property: 'limitReached', type: 'boolean'),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Guest chat is disabled on this instance (GUEST_CHAT_ENABLED=false)')]
    #[OA\Response(response: 404, description: 'Session not found or expired')]
    public function getSessionStatus(string $sessionId): JsonResponse
    {
        if ($denied = $this->denyWhenDisabled()) {
            return $denied;
        }

        if (!Uuid::isValid($sessionId)) {
            return $this->json(['error' => 'Invalid session ID'], Response::HTTP_BAD_REQUEST);
        }

        $session = $this->guestSessionService->getSession($sessionId);

        if (!$session) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }

        if ($session->isExpired()) {
            return $this->json(['error' => 'Session expired', 'reason' => 'expired'], Response::HTTP_GONE);
        }

        return $this->json([
            'sessionId' => $session->getSessionId(),
            'remaining' => $this->guestSessionService->getRemainingMessages($session),
            'maxMessages' => $session->getMaxMessages(),
            'limitReached' => $this->guestSessionService->isLimitReached($session),
        ]);
    }

    /**
     * Create a chat for the guest session (or return existing one).
     */
    #[Route('/chat', name: 'chat_create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/guest/chat',
        summary: 'Create or retrieve a guest chat',
        tags: ['Guest']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['sessionId'],
            properties: [
                new OA\Property(property: 'sessionId', type: 'string'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Chat created or retrieved',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'chatId', type: 'integer'),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Guest chat is disabled on this instance (GUEST_CHAT_ENABLED=false)')]
    public function createChat(Request $request): JsonResponse
    {
        if ($denied = $this->denyWhenDisabled()) {
            return $denied;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $sessionId = $data['sessionId'] ?? null;

        if (!$sessionId || !Uuid::isValid($sessionId)) {
            return $this->json(['error' => 'Valid sessionId is required'], Response::HTTP_BAD_REQUEST);
        }

        $session = $this->guestSessionService->getSession($sessionId);
        if (!$session) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }
        if ($session->isExpired()) {
            return $this->json(['error' => 'Session expired', 'reason' => 'expired'], Response::HTTP_GONE);
        }

        if ($session->getChatId()) {
            return $this->json(['chatId' => $session->getChatId()]);
        }

        $user = $this->guestSessionService->getProcessingUser();
        if (!$user) {
            return $this->json(['error' => 'Guest mode unavailable'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Pessimistic write lock to prevent duplicate chat creation from concurrent requests
        $this->em->getConnection()->beginTransaction();
        try {
            $lockedSession = $this->em->find(
                \App\Entity\GuestSession::class,
                $session->getId(),
                \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE
            );

            if (!$lockedSession || $lockedSession->getChatId()) {
                $this->em->getConnection()->commit();

                return $this->json(['chatId' => $lockedSession?->getChatId()]);
            }

            $now = new \DateTime();
            $chat = new Chat();
            $chat->setUserId($user->getId());
            $chat->setTitle('Guest Chat • '.substr($sessionId, 0, 8));
            $chat->setSource('guest');
            $chat->setCreatedAt($now);
            $chat->setUpdatedAt($now);

            $this->em->persist($chat);
            $this->em->flush();

            $chatId = $chat->getId();
            if (!$chatId) {
                $this->em->getConnection()->rollBack();

                return $this->json(['error' => 'Failed to create chat'], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $this->guestSessionService->attachChat($lockedSession, $chatId);
            $this->em->flush();
            $this->em->getConnection()->commit();

            return $this->json(['chatId' => $chatId]);
        } catch (\Throwable $e) {
            $this->em->getConnection()->rollBack();

            throw $e;
        }
    }

    /**
     * Stop a running guest stream (guest counterpart of /api/v1/messages/stop-stream).
     *
     * Since detach-on-navigation (#1225), closing the EventSource no longer
     * aborts the backend turn — an explicit Stop must flag the turn via the
     * MediaCancellationStore. Guests cannot call the auth-guarded
     * /stop-stream (a 401 would force a login redirect, issue #1037), so this
     * public endpoint authorizes the cancel with the server-issued guest
     * session id and only accepts track ids that belong to that session's chat
     * (a bare track id is a guessable timestamp — never trust it alone).
     */
    #[Route('/stop-stream', name: 'stop_stream', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/guest/stop-stream',
        summary: 'Stop a streaming AI response for a guest session',
        description: 'Explicitly stops an ongoing guest streaming response. The turn is only cancelled when the track id belongs to the guest session\'s chat.',
        tags: ['Guest']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['sessionId', 'trackId'],
            properties: [
                new OA\Property(property: 'sessionId', type: 'string', description: 'Server-issued guest session ID', example: 'a1b2c3d4-e5f6-7890-abcd-ef1234567890'),
                new OA\Property(property: 'trackId', type: 'integer', description: 'Track ID of the running turn', example: 1234567890),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Stream stop acknowledged',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Stream stop requested'),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Missing or invalid sessionId/trackId')]
    #[OA\Response(response: 403, description: 'Guest chat is disabled on this instance (GUEST_CHAT_ENABLED=false)')]
    #[OA\Response(response: 404, description: 'Session not found, or no turn with this trackId in this session')]
    #[OA\Response(response: 410, description: 'Session expired')]
    public function stopStream(Request $request): JsonResponse
    {
        if ($denied = $this->denyWhenDisabled()) {
            return $denied;
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $sessionId = $data['sessionId'] ?? null;
        $trackId = isset($data['trackId']) && is_scalar($data['trackId']) ? trim((string) $data['trackId']) : '';

        if (!$sessionId || !Uuid::isValid($sessionId)) {
            return $this->json(['error' => 'Valid sessionId is required'], Response::HTTP_BAD_REQUEST);
        }
        if ('' === $trackId || !ctype_digit($trackId)) {
            return $this->json(['error' => 'Valid trackId is required'], Response::HTTP_BAD_REQUEST);
        }

        $session = $this->guestSessionService->getSession($sessionId);
        if (!$session) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }
        if ($session->isExpired()) {
            return $this->json(['error' => 'Session expired', 'reason' => 'expired'], Response::HTTP_GONE);
        }
        if (!$session->getChatId()) {
            return $this->json(['error' => 'No chat in this session'], Response::HTTP_NOT_FOUND);
        }

        // Ownership proof: the incoming message of the turn must live in this
        // session's chat (it is persisted at the start of the stream callback).
        $incomingMessage = $this->messageRepository->findOneBy([
            'chatId' => $session->getChatId(),
            'trackingId' => (int) $trackId,
            'direction' => 'IN',
        ]);
        if (!$incomingMessage) {
            return $this->json(['error' => 'No turn with this trackId in this session'], Response::HTTP_NOT_FOUND);
        }

        $this->cancellationStore->requestCancel($trackId);

        $this->logger->info('Guest stop stream requested', [
            'session_id' => substr($sessionId, 0, 12).'...',
            'track_id' => $trackId,
        ]);

        return $this->json([
            'success' => true,
            'message' => 'Stream stop requested',
        ]);
    }

    /**
     * Retrieve messages for a guest session's chat.
     */
    #[Route('/messages/{sessionId}', name: 'messages', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/guest/messages/{sessionId}',
        summary: 'Get messages for a guest chat session',
        tags: ['Guest']
    )]
    #[OA\Parameter(
        name: 'sessionId',
        in: 'path',
        required: true,
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Guest chat messages',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'messages', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(
                    property: 'activeRun',
                    description: 'Present when a turn in this session is still generating. The turn survives a client disconnect and buffers its Server-Sent Events, so a reloaded guest chat can paint `partialText` and re-attach via GET /api/v1/messages/stream/attach.',
                    type: 'object',
                    nullable: true,
                    properties: [
                        new OA\Property(property: 'runId', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'trackId', type: 'string'),
                        new OA\Property(property: 'lastSeq', type: 'integer'),
                        new OA\Property(property: 'partialText', type: 'string'),
                        new OA\Property(property: 'replyMessageId', type: 'integer', nullable: true, description: 'The answer this turn already stored while it still runs; the client drops that copy before it re-attaches.'),
                    ]
                ),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'Guest chat is disabled on this instance (GUEST_CHAT_ENABLED=false)')]
    #[OA\Response(response: 404, description: 'Session not found or has no chat')]
    public function getMessages(string $sessionId): JsonResponse
    {
        if ($denied = $this->denyWhenDisabled()) {
            return $denied;
        }

        if (!Uuid::isValid($sessionId)) {
            return $this->json(['error' => 'Invalid session ID'], Response::HTTP_BAD_REQUEST);
        }

        $session = $this->guestSessionService->getSession($sessionId);

        if (!$session) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }
        if ($session->isExpired()) {
            return $this->json(['error' => 'Session expired', 'reason' => 'expired'], Response::HTTP_GONE);
        }
        if (!$session->getChatId()) {
            return $this->json(['error' => 'No chat in this session'], Response::HTTP_NOT_FOUND);
        }

        $chatId = $session->getChatId();

        $messages = $this->messageRepository->createQueryBuilder('m')
            ->where('m.chatId = :chatId')
            ->setParameter('chatId', $chatId)
            ->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();

        // Serialize through the SAME formatter as the authenticated chat-history
        // endpoint (issue #1070) so the guest reload path reaches full parity:
        // task-plan cards, the `multitask` flag, generated media (video/image/
        // audio), and background media jobs all survive a page reload. Without
        // this the guest lost every task-plan card — most visibly the video from
        // the "video invitation" example prompt (it only rendered live and
        // vanished on reload). AI-generated files are public-serve
        // (StaticUploadController) so the card media URLs load without auth.
        $messageData = array_map(
            fn ($m) => $this->messageApiFormatter->format($m),
            $messages
        );

        $payload = [
            'success' => true,
            'messages' => $messageData,
        ];

        // A turn still generating for this session: hand the returning visitor
        // the text so far plus the run id to re-attach to.
        $activeRun = $this->chatRunService->describeActiveForChat(
            (int) $chatId,
            ChatRunService::ownerKeyForGuest($session->getSessionId()),
        );
        if (null !== $activeRun) {
            $activeRun['replyMessageId'] = $this->storedReplyId((int) $chatId, $activeRun['trackId']);
            $payload['activeRun'] = $activeRun;
        }

        return $this->json($payload);
    }

    /**
     * Download a file that was generated in a guest chat.
     *
     * PUBLIC endpoint — authorized by the server-issued guest session ID
     * instead of user auth (same pattern as the widget file download).
     * The file must be attached to a message inside the session's chat.
     */
    #[Route('/files/{sessionId}/{fileId}/download', name: 'file_download', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/guest/files/{sessionId}/{fileId}/download',
        summary: 'Download a file from a guest chat session',
        tags: ['Guest']
    )]
    #[OA\Parameter(name: 'sessionId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'fileId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'File content')]
    #[OA\Response(response: 403, description: 'Guest chat is disabled on this instance (GUEST_CHAT_ENABLED=false), or file not associated with this session')]
    #[OA\Response(response: 404, description: 'Session or file not found')]
    #[OA\Response(response: 410, description: 'Session expired')]
    public function downloadFile(string $sessionId, int $fileId): Response
    {
        if ($denied = $this->denyWhenDisabled()) {
            return $denied;
        }

        if (!Uuid::isValid($sessionId)) {
            return $this->json(['error' => 'Invalid session ID'], Response::HTTP_BAD_REQUEST);
        }

        $session = $this->guestSessionService->getSession($sessionId);
        if (!$session) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }
        if ($session->isExpired()) {
            return $this->json(['error' => 'Session expired', 'reason' => 'expired'], Response::HTTP_GONE);
        }

        $chatId = $session->getChatId();
        if (!$chatId) {
            return $this->json(['error' => 'No chat in this session'], Response::HTTP_NOT_FOUND);
        }

        $file = $this->fileRepository->find($fileId);
        if (!$file) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        // Ownership proof: the file must be attached to a message inside this
        // session's chat. A bare file id is guessable — never trust it alone.
        if (!$this->messageRepository->isFileInChat($chatId, $fileId)) {
            $this->logger->warning('Guest file download: file not in session chat', [
                'session_id' => substr($sessionId, 0, 12).'...',
                'file_id' => $fileId,
                'chat_id' => $chatId,
            ]);

            return $this->json(['error' => 'File not associated with this session'], Response::HTTP_FORBIDDEN);
        }

        $filePath = $file->getFilePath();
        if (!$filePath) {
            return $this->json(['error' => 'File path not found'], Response::HTTP_NOT_FOUND);
        }

        $absolutePath = $this->uploadDir.'/'.$filePath;
        if (!file_exists($absolutePath)) {
            $this->logger->error('Guest file download: file not on disk', [
                'file_id' => $fileId,
                'path' => $absolutePath,
            ]);

            return $this->json(['error' => 'File not found on disk'], Response::HTTP_NOT_FOUND);
        }

        $response = new BinaryFileResponse($absolutePath);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $file->getFileName()
        );

        return $response;
    }

    #[Route('/files/{sessionId}/{fileId}/export', name: 'file_export', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/guest/files/{sessionId}/{fileId}/export',
        summary: 'Export a guest-chat file as PDF',
        tags: ['Guest']
    )]
    #[OA\Parameter(name: 'sessionId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'fileId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'format', in: 'query', required: true, schema: new OA\Schema(type: 'string', enum: ['pdf']))]
    #[OA\Parameter(name: 'inline', in: 'query', required: false, schema: new OA\Schema(type: 'integer', enum: [0, 1]))]
    #[OA\Response(response: 200, description: 'File content')]
    #[OA\Response(response: 400, description: 'Unsupported format')]
    #[OA\Response(response: 403, description: 'Guest chat disabled or file not in session')]
    #[OA\Response(response: 404, description: 'Session or file not found')]
    #[OA\Response(response: 410, description: 'Session expired')]
    #[OA\Response(response: 503, description: 'Office conversion is not configured')]
    public function exportFile(string $sessionId, int $fileId, Request $request): Response
    {
        if ($denied = $this->denyWhenDisabled()) {
            return $denied;
        }
        if (!Uuid::isValid($sessionId)) {
            return $this->json(['error' => 'Invalid session ID'], Response::HTTP_BAD_REQUEST);
        }
        $session = $this->guestSessionService->getSession($sessionId);
        if (!$session) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }
        if ($session->isExpired()) {
            return $this->json(['error' => 'Session expired', 'reason' => 'expired'], Response::HTTP_GONE);
        }
        $chatId = $session->getChatId();
        $file = $this->fileRepository->find($fileId);
        if (!$chatId || !$file || !$this->messageRepository->isFileInChat($chatId, $fileId)) {
            return $this->json(['error' => 'File not associated with this session'], Response::HTTP_FORBIDDEN);
        }
        if ('pdf' !== strtolower((string) $request->query->get('format', ''))) {
            return $this->json(['error' => 'Unsupported export format'], Response::HTTP_BAD_REQUEST);
        }
        $needsEngine = !DocumentThumbnailGenerator::isPdf(DocumentThumbnailGenerator::extensionOf($file));
        if ($needsEngine && !$this->officeConverter->isEnabled()) {
            return $this->json(['error' => 'Office conversion is not configured'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $path = $this->documentExportService->exportToPdf($file);
        if (null === $path) {
            return $this->json(['error' => 'Export failed'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $inline = '1' === (string) $request->query->get('inline');
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(
            $inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            DocumentExportService::pdfDownloadName($file),
        );

        return $response;
    }

    /**
     * The answer a still-running turn already stored: a spoken reply is made
     * after the text is saved, and the re-attach paints that text again.
     */
    private function storedReplyId(int $chatId, string $trackId): ?int
    {
        if (!ctype_digit($trackId)) {
            return null;
        }

        return $this->messageRepository->findOneBy([
            'chatId' => $chatId,
            'trackingId' => (int) $trackId,
            'direction' => 'OUT',
        ])?->getId();
    }
}
