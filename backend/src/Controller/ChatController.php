<?php

namespace App\Controller;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\ChatTranscriptQuery;
use App\Service\Chat\ChatActionPolicy;
use App\Service\Chat\ChatListing;
use App\Service\Chat\EmptyChatTidying;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\ConversationOwner;
use App\Service\Chat\Shared\LiveChat;
use App\Service\File\ConversationFileHistory;
use App\Service\File\OgImageService;
use App\Service\Iam\ConversationCopyService;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\ShareService;
use App\Service\Message\MessageApiFormatter;
use App\Service\Multitask\InProgressTurnResolver;
use App\Service\RAG\VectorSearchService;
use App\Service\Widget\VisitorChatDeletion;
use App\Service\Widget\WidgetSessionService;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/chats', name: 'api_chats_')]
class ChatController extends AbstractController
{
    public function __construct(
        private ChatRepository $chatRepository,
        private VisitorChatDeletion $visitorChatDeletion,
        private ChatTranscriptQuery $transcript,
        private WidgetSessionService $widgetSessionService,
        private OgImageService $ogImageService,
        private MessageApiFormatter $messageApiFormatter,
        private InProgressTurnResolver $inProgressTurnResolver,
        private ChatRunService $chatRunService,
        private LoggerInterface $logger,
        private ChatWriters $writers,
        private ConversationCopyService $conversationCopyService,
        private ShareService $shareService,
        private ConversationFileHistory $conversationFileHistory,
        private ChatActionPolicy $chatActionPolicy,
        private VectorSearchService $vectorSearchService,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats',
        summary: 'List chats for authenticated user',
        description: 'Returns the user\'s chats ordered by last activity. Pagination is opt-in: pass a `limit` query parameter to page through the list (used by the mobile history drawer). Without `limit` the full list is returned for backwards compatibility.',
        tags: ['Chats'],
        parameters: [
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'When present, enables pagination and caps the page size.', schema: new OA\Schema(type: 'integer', default: 20, minimum: 1, maximum: 100)),
            new OA\Parameter(name: 'offset', in: 'query', required: false, description: 'Number of chats to skip (only used when `limit` is present).', schema: new OA\Schema(type: 'integer', default: 0, minimum: 0)),
            new OA\Parameter(name: 'archived', in: 'query', required: false, description: '1 or true lists archived chats, all lists both, anything else lists open chats.', schema: new OA\Schema(type: 'string', enum: ['0', '1', 'all'], default: '0')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of user chats',
                content: new OA\JsonContent(
                    required: ['success', 'chats', 'total', 'offset', 'limit', 'hasMore'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'chats',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'title', 'createdAt', 'updatedAt', 'messageCount', 'isShared'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'integer', example: 1),
                                    new OA\Property(property: 'title', type: 'string', example: 'My Chat'),
                                    new OA\Property(property: 'createdAt', type: 'string', format: 'date-time'),
                                    new OA\Property(property: 'updatedAt', type: 'string', format: 'date-time'),
                                    new OA\Property(property: 'messageCount', type: 'integer', example: 5),
                                    new OA\Property(property: 'isShared', type: 'boolean', example: false, description: 'A public link is on. This is not an IAM grant.'),
                                    new OA\Property(
                                        property: 'shareSummary',
                                        description: 'IAM grants on this owned chat. Empty groups and people 0 mean nobody else has a grant.',
                                        required: ['everyone', 'people', 'groups'],
                                        properties: [
                                            new OA\Property(property: 'everyone', type: 'boolean', example: false),
                                            new OA\Property(property: 'people', type: 'integer', example: 0),
                                            new OA\Property(property: 'groups', type: 'array', items: new OA\Items(type: 'string')),
                                        ],
                                        type: 'object',
                                    ),
                                    new OA\Property(property: 'source', type: 'string', nullable: true, example: 'web'),
                                    new OA\Property(property: 'firstMessagePreview', type: 'string', nullable: true, example: 'How do I reset my password?'),
                                    new OA\Property(property: 'pinned', type: 'boolean', example: false, description: 'When true, the chat is listed in the Pinned category.'),
                                    new OA\Property(property: 'pinnedAt', type: 'string', format: 'date-time', nullable: true, description: 'When the chat was last pinned. Null when it is not pinned.'),
                                    new OA\Property(property: 'archived', type: 'boolean', example: false, description: 'True when the chat is in Archived.'),
                                    new OA\Property(property: 'tags', type: 'array', items: new OA\Items(type: 'string')),
                                    new OA\Property(property: 'widgetSession', type: 'object', nullable: true, properties: [
                                        new OA\Property(property: 'widgetId', type: 'string'),
                                        new OA\Property(property: 'widgetName', type: 'string', nullable: true),
                                        new OA\Property(property: 'sessionId', type: 'string'),
                                        new OA\Property(property: 'messageCount', type: 'integer'),
                                        new OA\Property(property: 'lastMessage', type: 'integer', nullable: true),
                                        new OA\Property(property: 'created', type: 'integer'),
                                        new OA\Property(property: 'expires', type: 'integer'),
                                    ]),
                                ]
                            )
                        ),
                        new OA\Property(property: 'total', type: 'integer', example: 42),
                        new OA\Property(property: 'offset', type: 'integer', example: 0),
                        new OA\Property(property: 'limit', type: 'integer', example: 20),
                        new OA\Property(property: 'hasMore', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'activeRunChatIds',
                            description: 'Chats with a turn generating right now. A turn keeps running after the client that started it disconnects, so this marks where an answer is still being written after the user moved on. Not limited to the current page.',
                            type: 'array',
                            items: new OA\Items(type: 'integer'),
                            example: [7]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function list(#[CurrentUser] ?User $user, Request $request, ChatListing $listing): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        // Pagination is opt-in. Chat switching still omits `limit` and receives
        // the full list. The desktop chat menu and the mobile history drawer
        // pass `limit` and `offset` and append the next page.
        $paginate = $request->query->has('limit');
        $limit = max(1, min((int) $request->query->get('limit', 20), 100));
        $offset = max(0, (int) $request->query->get('offset', 0));
        $archivedParam = (string) $request->query->get('archived', '0');
        $archived = match ($archivedParam) {
            '1', 'true' => true,
            'all' => null,
            default => false,
        };

        return $this->json($listing->page($user, $paginate, $limit, $offset, $archived));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/chats',
        summary: 'Create a new chat',
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'title', type: 'string', example: 'New Discussion', nullable: true),
                ]
            )
        ),
        tags: ['Chats'],
        responses: [
            new OA\Response(
                response: 201,
                description: 'Chat created successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'chat',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'title', type: 'string', example: 'New Chat'),
                                new OA\Property(property: 'createdAt', type: 'string', format: 'date-time'),
                                new OA\Property(property: 'updatedAt', type: 'string', format: 'date-time'),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function create(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        $title = $data['title'] ?? null;

        $chat = new Chat();
        $chat->setUserId($user->getId());

        if ($title) {
            $chat->setTitle($title);
        }

        $this->chatRepository->save($chat);

        $this->logger->info('Chat created', [
            'chat_id' => $chat->getId(),
            'user_id' => $user->getId(),
        ]);

        return $this->json([
            'success' => true,
            'chat' => [
                'id' => $chat->getId(),
                'title' => $chat->getTitle() ?? 'New Chat',
                'createdAt' => $chat->getCreatedAt()->format('c'),
                'updatedAt' => $chat->getUpdatedAt()->format('c'),
            ],
        ], Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'get', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[OA\Get(
        path: '/api/v1/chats/{id}',
        summary: 'Get a specific chat by ID',
        tags: ['Chats'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Chat details',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'chat',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'title', type: 'string'),
                                new OA\Property(property: 'createdAt', type: 'string', format: 'date-time'),
                                new OA\Property(property: 'updatedAt', type: 'string', format: 'date-time'),
                                new OA\Property(property: 'isShared', type: 'boolean', description: 'Public link enabled'),
                                new OA\Property(property: 'shareToken', type: 'string', nullable: true, description: 'Public link token; only returned to the owner'),
                                new OA\Property(property: 'shareBlocked', type: 'boolean', description: 'Removed from sharing after a content report; always false for a non-owner'),
                                new OA\Property(property: 'widgetSession', type: 'object', nullable: true),
                                new OA\Property(property: 'access', type: 'string', enum: ['owner', 'edit', 'use', 'read'], example: 'owner', description: '`edit`: the viewer writes in this chat of someone else'),
                                new OA\Property(
                                    property: 'owner',
                                    type: 'object',
                                    required: ['id', 'name'],
                                    properties: [
                                        new OA\Property(property: 'id', type: 'integer'),
                                        new OA\Property(property: 'name', type: 'string'),
                                    ]
                                ),
                                new OA\Property(
                                    property: 'sharedVia',
                                    type: 'object',
                                    nullable: true,
                                    description: 'How this chat reached the viewer. Null when they own it.',
                                    required: ['type', 'name'],
                                    properties: [
                                        new OA\Property(property: 'type', type: 'string', enum: ['user', 'group', 'everyone'], example: 'group'),
                                        new OA\Property(property: 'name', type: 'string', example: 'Sales', description: 'Group name, or empty for "everyone" / a direct share'),
                                    ]
                                ),
                                new OA\Property(
                                    property: 'conversationFiles',
                                    type: 'array',
                                    description: 'Files this chat can still use on later turns, including uploads whose original message has scrolled out of the history window.',
                                    items: new OA\Items(
                                        required: ['id', 'reference', 'name', 'category', 'origin', 'fileType', 'messageId', 'hasText', 'mime'],
                                        properties: [
                                            new OA\Property(property: 'id', type: 'integer', nullable: true, example: 77),
                                            new OA\Property(property: 'reference', type: 'string', example: 'file:77'),
                                            new OA\Property(property: 'name', type: 'string', example: 'contract.pdf'),
                                            new OA\Property(property: 'category', type: 'string', enum: ['image', 'document', 'audio', 'video', 'other'], example: 'document'),
                                            new OA\Property(property: 'origin', type: 'string', enum: ['attached', 'uploaded', 'generated'], example: 'uploaded'),
                                            new OA\Property(property: 'fileType', type: 'string', example: 'pdf'),
                                            new OA\Property(property: 'messageId', type: 'integer', nullable: true, example: 100),
                                            new OA\Property(property: 'hasText', type: 'boolean', example: true), new OA\Property(property: 'mime', type: 'string', example: 'video/webm'),
                                        ]
                                    )
                                ),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat not found'),
        ]
    )]
    public function get(
        int $id,
        #[CurrentUser] ?User $user,
        ConversationOwner $owner,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $chat = $this->chatRepository->find($id);
        $denied = $this->denyConversation($user, $chat);
        if (null !== $denied) {
            return $denied;
        }
        \assert($chat instanceof Chat);
        $level = $this->writers->levelOf($user, $chat);

        $sessionInfo = $this->widgetSessionService->getSessionMapForChats([$chat->getId()]);
        $isOwner = Permission::Manage === $level;

        return $this->json([
            'success' => true,
            'chat' => [
                'id' => $chat->getId(),
                'title' => $chat->getTitle() ?? 'New Chat',
                'createdAt' => $chat->getCreatedAt()->format('c'),
                'updatedAt' => $chat->getUpdatedAt()->format('c'),
                'isShared' => $chat->isPublic(),
                // The public link is the owner's to hand out; a group share must
                // not turn into a redistributable token.
                'shareToken' => $isOwner ? $chat->getShareToken() : null,
                'shareBlocked' => $isOwner && $this->chatActionPolicy->isShareBlocked($chat),
                'widgetSession' => $isOwner ? ($sessionInfo[$chat->getId()] ?? null) : null,
                'access' => $isOwner ? 'owner' : $level?->value,
                'owner' => $owner->of($chat),
                'sharedVia' => $isOwner ? null : $this->shareService->sharedViaFor(
                    (int) $user->getId(),
                    ConversationKind::KEY,
                    (string) $chat->getId(),
                ),
                'conversationFiles' => $this->conversationFileHistory->forChat(
                    $chat->getUserId(),
                    (int) $chat->getId(),
                ),
            ],
        ]);
    }

    #[Route('/{id}/files', name: 'files', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats/{id}/files',
        summary: 'List files this chat can still use',
        description: 'Returns every file that belongs to this conversation — uploads and generated artefacts — so a follow-up can name or reuse them without re-attaching. The same list is also on GET /api/v1/chats/{id} as `conversationFiles`.',
        tags: ['Chats', 'Files'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Conversation file history',
                content: new OA\JsonContent(
                    required: ['success', 'files'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'files',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'reference', 'name', 'category', 'origin', 'fileType', 'messageId', 'hasText', 'mime', 'mine'],
                                properties: [
                                    new OA\Property(property: 'mine', type: 'boolean', example: true, description: 'The file lies in the account of the person who asks: they can attach it again. False on what others sent in a chat several people write in.'),
                                    new OA\Property(property: 'id', type: 'integer', nullable: true, example: 77),
                                    new OA\Property(property: 'reference', type: 'string', example: 'file:77'),
                                    new OA\Property(property: 'name', type: 'string', example: 'contract.pdf'),
                                    new OA\Property(property: 'category', type: 'string', enum: ['image', 'document', 'audio', 'video', 'other'], example: 'document'),
                                    new OA\Property(property: 'origin', type: 'string', enum: ['attached', 'uploaded', 'generated'], example: 'uploaded'),
                                    new OA\Property(property: 'fileType', type: 'string', example: 'pdf'),
                                    new OA\Property(property: 'messageId', type: 'integer', nullable: true, example: 100),
                                    new OA\Property(property: 'hasText', type: 'boolean', example: true), new OA\Property(property: 'mime', type: 'string', example: 'video/webm'),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat not found'),
        ]
    )]
    public function files(
        int $id,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $chat = $this->chatRepository->find($id);
        $denied = $this->denyConversation($user, $chat);
        if (null !== $denied) {
            return $denied;
        }
        \assert($chat instanceof Chat);

        return $this->json([
            'success' => true,
            'files' => $this->conversationFileHistory->forReader(
                (int) $user->getId(),
                $chat->getUserId(),
                (int) $chat->getId(),
            ),
        ]);
    }

    #[Route('/{id}', name: 'update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    #[OA\Patch(
        path: '/api/v1/chats/{id}',
        summary: 'Update chat title or pin',
        requestBody: new OA\RequestBody(
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'title', type: 'string', example: 'Updated Title'),
                    new OA\Property(property: 'pinned', type: 'boolean', example: true, description: 'Pin or unpin this chat. Only the owner may change it.'),
                ]
            )
        ),
        tags: ['Chats'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Chat updated successfully'),
            new OA\Response(response: 400, description: 'title is not a string or pinned is not a boolean'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat not found'),
        ]
    )]
    public function update(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $chat = $this->chatRepository->find($id);

        if (!$chat || $chat->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'Chat not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            $data = [];
        }

        if (isset($data['title'])) {
            if (!\is_string($data['title'])) {
                return $this->json(['error' => 'title must be a string'], Response::HTTP_BAD_REQUEST);
            }
            $chat->setTitle($data['title']);
            $chat->updateTimestamp();
        }

        if (\array_key_exists('pinned', $data)) {
            if (!\is_bool($data['pinned'])) {
                return $this->json(['error' => 'pinned must be a boolean'], Response::HTTP_BAD_REQUEST);
            }
            $chat->pin($data['pinned']);
        }

        $this->chatRepository->save($chat);

        return $this->json([
            'success' => true,
            'chat' => [
                'id' => $chat->getId(),
                'title' => $chat->getTitle(),
                'updatedAt' => $chat->getUpdatedAt()->format('c'),
                'pinned' => $chat->isPinned(),
                'pinnedAt' => $chat->getPinnedAt()?->format('c'),
            ],
        ]);
    }

    #[Route('/{id}', name: 'delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    #[OA\Delete(
        path: '/api/v1/chats/{id}',
        summary: 'Delete a chat',
        description: 'Deletes the chat with its messages. The chat of a widget visitor takes the visitor\'s session and uploads with it. With `onlyIfEmpty=true` the chat goes only while it is empty and nobody keeps it on purpose: with a message, a file or a running answer in it, or when it is named, pinned or shared, it stays and the answer is 409. The app uses that to tidy up empty chats by itself, because its own list can be out of date.',
        tags: ['Chats'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'onlyIfEmpty', in: 'query', required: false, description: 'Delete the chat only if it is empty. Send `true` or `false`; the name alone, without a value, is refused.', schema: new OA\Schema(type: 'boolean', default: false)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Chat deleted successfully',
                content: new OA\JsonContent(
                    required: ['success'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'onlyIfEmpty is not a boolean, or has no value'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat not found'),
            new OA\Response(
                response: 409,
                description: 'Only with onlyIfEmpty: the chat was kept, because it is not empty, somebody is writing into it, or it is named, pinned or shared',
                content: new OA\JsonContent(
                    required: ['error', 'code'],
                    properties: [
                        new OA\Property(property: 'error', type: 'string', example: 'Chat was kept: it is not empty, in use, named, pinned or shared'),
                        new OA\Property(property: 'code', type: 'string', example: 'chat_not_empty'),
                    ]
                )
            ),
        ]
    )]
    public function delete(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        EmptyChatTidying $tidying,
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] bool $onlyIfEmpty = false,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        // "?onlyIfEmpty" without a value reads as false, and would take the messages along.
        if ($request->query->has('onlyIfEmpty') && '' === trim($request->query->getString('onlyIfEmpty'))) {
            return $this->json(['error' => 'onlyIfEmpty must be true or false'], Response::HTTP_BAD_REQUEST);
        }

        $chat = $this->chatRepository->find($id);

        if (!$chat || $chat->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'Chat not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$onlyIfEmpty) {
            $this->visitorChatDeletion->deleteChat((int) $user->getId(), $chat);
        } elseif (!$tidying->deleteIfEmpty((int) $user->getId(), $chat)) {
            return $this->json(
                ['error' => 'Chat was kept: it is not empty, in use, named, pinned or shared', 'code' => 'chat_not_empty'],
                Response::HTTP_CONFLICT,
            );
        }

        $this->logger->info('Chat deleted', [
            'chat_id' => $id,
            'user_id' => $user->getId(),
            'only_if_empty' => $onlyIfEmpty,
        ]);

        return $this->json(['success' => true]);
    }

    #[Route('/{id}/share', name: 'share', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/chats/{id}/share',
        summary: 'Enable/disable chat sharing',
        requestBody: new OA\RequestBody(
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'enable', type: 'boolean', example: true),
                ]
            )
        ),
        tags: ['Chats'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Share settings updated',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(property: 'shareToken', type: 'string', nullable: true),
                        new OA\Property(property: 'isShared', type: 'boolean'),
                        new OA\Property(property: 'shareUrl', type: 'string', nullable: true),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'Sharing is turned off, or the chat was removed from sharing after a content report (error content_blocked)'),
            new OA\Response(response: 404, description: 'Chat not found'),
        ]
    )]
    public function share(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $chat = $this->chatRepository->find($id);

        if (!$chat || $chat->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'Chat not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        $enable = $data['enable'] ?? true;
        $refusal = $enable ? $this->chatActionPolicy->shareRefusal($user->getId(), $chat) : null;
        if (null !== $refusal) {
            return $this->json($refusal, Response::HTTP_FORBIDDEN);
        }

        if ($enable) {
            if (!$chat->getShareToken()) {
                $chat->generateShareToken();
            }
            $chat->setIsPublic(true);
            $ogImagePath = $this->ogImageService->generateOgImage($chat);
            $chat->setOgImagePath($ogImagePath);
        } else {
            $chat->setIsPublic(false);
            $this->ogImageService->deleteOgImage($chat);
            $chat->setOgImagePath(null);
        }

        $this->chatRepository->save($chat);

        return $this->json([
            'success' => true,
            'shareToken' => $chat->getShareToken(),
            'isShared' => $chat->isPublic(),
            'shareUrl' => $chat->isPublic()
                ? $this->generateUrl('api_chats_shared', ['token' => $chat->getShareToken()], true)
                : null,
        ]);
    }

    #[Route('/{id}/messages', name: 'messages', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats/{id}/messages',
        summary: 'Get messages for a chat',
        tags: ['Chats', 'Messages'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 50, maximum: 100)),
            new OA\Parameter(name: 'offset', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 0)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of messages with pagination. `usage` and `usageExtra` (tokens and costs) are null on answers somebody else asked for.',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(
                            property: 'messages',
                            type: 'array',
                            items: new OA\Items(
                                type: 'object',
                                properties: [
                                    new OA\Property(property: 'errorReason', type: 'string', nullable: true, description: 'Structured failure reason when this row is an ERROR reply'),
                                    new OA\Property(property: 'canRetryModel', type: 'boolean', nullable: true, description: 'Whether the user should retry with another model'),
                                    new OA\Property(property: 'errorDebug', type: 'string', nullable: true, description: 'Raw provider diagnostics. Sent only to an administrator, including one impersonating this account. Never sent to the account itself.'),
                                    new OA\Property(property: 'voiceReplyFailed', type: 'string', nullable: true, description: 'Voice-reply failure reason when TTS was requested but no audio was stored (provider_error, empty_text, rate_limited)'), new OA\Property(property: 'thinking_seconds', type: 'integer', nullable: true, description: 'Seconds from the first reasoning chunk to the first answer token. Null when none was stored.'),
                                    new OA\Property(property: 'projectFull', type: 'boolean', example: false, description: 'True on the one message of a chat whose file found the chat\'s project full: the file stays an attachment of the chat and is not in the project'),
                                    new OA\Property(property: 'truncated', type: 'boolean', example: false, description: 'True on an answer that stopped at the output limit of the model and can be continued'),
                                    new OA\Property(property: 'authorId', type: 'integer', nullable: true, example: 12, description: 'Who wrote this message; null on an answer. Only in a chat several people write in. GET /api/v1/chats/{id}/members has the names.'),
                                    new OA\Property(property: 'replyTo', type: 'integer', nullable: true, example: null, description: 'The person this answer is for; null on a message of a person. Only in a chat several people write in.'),
                                    new OA\Property(property: 'waiting', type: 'boolean', example: false, description: 'True on a message whose answer has not started yet, because another answer in the chat comes first. Only in a chat several people write in.'),
                                    new OA\Property(property: 'unanswered', type: 'boolean', example: false, description: 'True on a message that gets no answer, because its person may no longer write here or the answer broke off. Only in a chat several people write in.'),
                                    new OA\Property(property: 'stopped', type: 'boolean', example: false, description: 'True on a message its person took back or whose answer they stopped. Only in a chat several people write in.'),
                                    new OA\Property(property: 'amongPeople', type: 'boolean', example: false, description: 'True on a message its person wrote to the others and not to the AI, so it has no answer. Only in a chat several people write in.'),
                                    new OA\Property(property: 'trackId', type: 'integer', example: 1767000000000, description: 'The turn of its person: a message and its answer have the same number. Only in a chat several people write in.'),
                                ]
                            )
                        ),
                        new OA\Property(
                            property: 'pagination',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'offset', type: 'integer'),
                                new OA\Property(property: 'limit', type: 'integer'),
                                new OA\Property(property: 'total', type: 'integer'),
                                new OA\Property(property: 'hasMore', type: 'boolean'),
                            ]
                        ),
                        new OA\Property(property: 'liveMark', type: 'string', example: '6f1ed002ab5595859014ebf0951522d9', description: 'Present when several people write in this chat: the `mark` of GET /api/v1/chats/{id}/live at the time of this response.'),
                        new OA\Property(
                            property: 'inProgressTurn',
                            description: 'Present only on the first page (offset 0) when the newest message is a still-running multi-task turn: the per-node task cards rebuilt from persisted plan state so a mid-stream reload shows running/completed cards before the assistant reply row exists (#1142). Settled cards include text/url/error so content survives reload (#1343).',
                            type: 'object',
                            nullable: true,
                            properties: [
                                new OA\Property(property: 'reply_node', type: 'string'),
                                new OA\Property(property: 'questionId', type: 'integer', example: 811, description: 'The message this turn answers. In a chat several people write in, others may have written after it.'),
                                new OA\Property(
                                    property: 'cards',
                                    type: 'array',
                                    items: new OA\Items(
                                        properties: [
                                            new OA\Property(property: 'nodeId', type: 'string'),
                                            new OA\Property(property: 'capability', type: 'string'),
                                            new OA\Property(property: 'kind', type: 'string'),
                                            new OA\Property(property: 'state', type: 'string'),
                                            new OA\Property(property: 'text', type: 'string', nullable: true),
                                            new OA\Property(property: 'url', type: 'string', nullable: true),
                                            new OA\Property(property: 'error', type: 'string', nullable: true),
                                            new OA\Property(property: 'query', type: 'string', nullable: true),
                                            new OA\Property(property: 'resultsCount', type: 'integer', nullable: true),
                                            new OA\Property(property: 'type', type: 'string', nullable: true),
                                        ]
                                    )
                                ),
                            ]
                        ),
                        new OA\Property(
                            property: 'activeRun',
                            description: 'Present only on the first page (offset 0) when a turn in this chat is still generating. The turn survives a client disconnect and mirrors its Server-Sent Events into a replayable log, so a client that reloaded can paint `partialText` immediately and then re-attach to the live stream via GET /api/v1/messages/stream/attach. Absent in incognito mode, which is never buffered server-side.',
                            type: 'object',
                            nullable: true,
                            properties: [
                                new OA\Property(property: 'runId', type: 'string', format: 'uuid', example: '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0'),
                                new OA\Property(property: 'trackId', type: 'string', example: '1234567890'),
                                new OA\Property(property: 'lastSeq', type: 'integer', description: 'Sequence number of the newest buffered event.', example: 42),
                                new OA\Property(property: 'partialText', type: 'string', description: 'Assistant text produced so far, for an instant repaint before the re-attach delivers the rest.', example: 'The answer so far'),
                                new OA\Property(property: 'replyMessageId', type: 'integer', nullable: true, description: 'The answer this turn already stored while it still runs (a spoken reply is made after the text is saved). The re-attach paints that answer again, so the client drops the stored copy first.', example: 812),
                                new OA\Property(property: 'continuesMessageId', type: 'integer', nullable: true, description: 'Set when the turn writes the rest of a cut-off answer ("Continue response"). `partialText` is then only that rest: the client paints the re-attached stream into the bubble of this message instead of a new one.', example: null),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat not found'),
        ]
    )]
    public function getMessages(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
        LiveChat $live,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $chat = $this->chatRepository->find($id);
        $denied = $this->denyConversation($user, $chat);
        if (null !== $denied) {
            return $denied;
        }
        \assert($chat instanceof Chat);

        $limit = (int) $request->query->get('limit', 50);
        $offset = (int) $request->query->get('offset', 0);
        $limit = min($limit, 100);

        // Before the messages: what comes in between makes the page look once more, and is never missed.
        $liveMark = $live->markOf($chat);
        $messages = $this->transcript->page((int) $chat->getId(), $limit, $offset);
        $messages = array_reverse($messages);

        // Issue #1070: serialization lives in MessageApiFormatter so this
        // endpoint and GET /api/v1/messages/{id} can never diverge.
        $messageData = $this->messageApiFormatter->formatMany($messages, (int) $user->getId());

        $totalCount = $this->transcript->count((int) $chat->getId());

        $payload = [
            'success' => true,
            'messages' => $messageData,
            'pagination' => [
                'offset' => $offset,
                'limit' => $limit,
                'total' => (int) $totalCount,
                'hasMore' => ($offset + count($messages)) < $totalCount,
            ],
        ];
        if (null !== $liveMark) {
            $payload['liveMark'] = $liveMark;
        }

        // Issue #1142: on a fresh load, surface a still-running multi-task turn
        // (user prompt sent, assistant OUT row not written yet) as in-progress
        // task cards rebuilt from BMESSAGE_TASKS, so returning mid-stream shows
        // running/completed cards instead of only the bare prompt. Only for the
        // first page.
        if (0 === $offset && [] !== $messages) {
            // In a chat several people write in, the steps are for the person who asked; the others read along.
            $inProgress = $this->inProgressTurnResolver->resolve($messages, null === $liveMark ? null : (int) $user->getId());
            if (null !== $inProgress) {
                $payload['inProgressTurn'] = $inProgress;
            }

            // A turn that is still generating right now: hand the client the
            // text produced so far plus the run id, so returning to the chat
            // re-attaches to the live stream instead of waiting for the
            // finished answer to land in BMESSAGES.
            $activeRun = $this->chatRunService->describeActiveForChat((int) $chat->getId(), ChatRunService::ownerKeyForUser((int) $user->getId()));
            if (null !== $activeRun) {
                $payload['activeRun'] = $activeRun;
            }
        }

        return $this->json($payload);
    }

    #[Route('/shared/{token}', name: 'shared', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats/shared/{token}',
        operationId: 'getSharedChat',
        summary: 'Get a publicly shared chat by token',
        description: 'Returns the chat title and its messages. Knowledge sources are ids and labels only; the passage is loaded separately.',
        security: [],
        tags: ['Chats'],
        parameters: [
            new OA\Parameter(name: 'token', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Shared chat with messages',
                content: new OA\JsonContent(
                    required: ['success', 'chat', 'messages'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'answering', type: 'boolean', description: 'True while a turn of this chat is still running. An unfinished answer is not in messages; ask again to get it.', example: false),
                        new OA\Property(
                            property: 'chat',
                            required: ['title', 'createdAt'],
                            properties: [
                                new OA\Property(property: 'title', type: 'string'),
                                new OA\Property(property: 'createdAt', type: 'string', format: 'date-time'),
                            ],
                            type: 'object',
                        ),
                        new OA\Property(
                            property: 'messages',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'text', 'direction', 'timestamp'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'integer'),
                                    new OA\Property(property: 'text', type: 'string'),
                                    new OA\Property(property: 'direction', type: 'string', enum: ['IN', 'OUT']),
                                    new OA\Property(property: 'timestamp', type: 'integer'),
                                    new OA\Property(property: 'topic', type: 'string'),
                                    new OA\Property(property: 'language', type: 'string'), new OA\Property(property: 'thinking_seconds', type: 'integer', nullable: true, description: 'Seconds from the first reasoning chunk to the first answer token. Null when the turn stored no duration.'),
                                    new OA\Property(property: 'provider', type: 'string'),
                                    new OA\Property(
                                        property: 'file',
                                        nullable: true,
                                        required: ['path', 'type'],
                                        properties: [
                                            new OA\Property(property: 'path', type: 'string'),
                                            new OA\Property(property: 'type', type: 'string'),
                                        ],
                                        type: 'object',
                                    ),
                                    new OA\Property(
                                        property: 'files',
                                        type: 'array',
                                        items: new OA\Items(
                                            required: ['id', 'filename', 'fileType', 'filePath'],
                                            properties: [
                                                new OA\Property(property: 'id', type: 'integer'),
                                                new OA\Property(property: 'filename', type: 'string'),
                                                new OA\Property(property: 'fileType', type: 'string'),
                                                new OA\Property(property: 'filePath', type: 'string'),
                                                new OA\Property(property: 'fileSize', type: 'integer', nullable: true),
                                                new OA\Property(property: 'fileMime', type: 'string', nullable: true),
                                                new OA\Property(property: 'generated', type: 'boolean', description: 'True for a file the app generated; the chat marks its media as AI generated'),
                                            ],
                                            type: 'object',
                                        ),
                                    ),
                                    new OA\Property(
                                        property: 'ragSources',
                                        type: 'array',
                                        nullable: true,
                                        description: 'Sources cited by this answer. Passage text is not included.',
                                        items: new OA\Items(
                                            required: ['n', 'chunkId', 'fileId', 'fileName', 'groupKey', 'startLine', 'endLine'],
                                            properties: [
                                                new OA\Property(property: 'n', type: 'integer'),
                                                new OA\Property(property: 'chunkId', type: 'string'),
                                                new OA\Property(property: 'fileId', type: 'integer'),
                                                new OA\Property(property: 'fileName', type: 'string'),
                                                new OA\Property(property: 'groupKey', type: 'string'),
                                                new OA\Property(property: 'score', type: 'number', nullable: true),
                                                new OA\Property(property: 'startLine', type: 'integer'),
                                                new OA\Property(property: 'endLine', type: 'integer'),
                                            ],
                                            type: 'object',
                                        ),
                                    ),
                                    new OA\Property(property: 'errorReason', type: 'string', nullable: true, description: 'Structured failure reason when this row is an ERROR reply'),
                                    new OA\Property(property: 'canRetryModel', type: 'boolean', nullable: true, description: 'Whether the user should retry with another model'),
                                    new OA\Property(property: 'errorDebug', type: 'string', nullable: true, description: 'Raw provider diagnostics. Sent only to an administrator, including one impersonating this account. Never sent to the account itself.'),
                                    new OA\Property(property: 'voiceReplyFailed', type: 'string', nullable: true, description: 'Voice-reply failure reason when TTS was requested but no audio was stored (provider_error, empty_text, rate_limited)'),
                                ],
                                type: 'object',
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 404, description: 'Chat not found or not shared'),
        ]
    )]
    public function getShared(string $token): JsonResponse
    {
        $chat = $this->chatRepository->findPublicByShareToken($token);

        if (!$chat) {
            return $this->json(['error' => 'Chat not found or not shared'], Response::HTTP_NOT_FOUND);
        }

        $messages = $this->transcript->all((int) $chat->getId());

        // The canonical formatter, as in the owner's history, so uploads (`files[]`) show (#1175).
        $messageData = $this->messageApiFormatter->formatManyForPublicShare($messages);

        return $this->json([
            'success' => true,
            'chat' => [
                'title' => $chat->getTitle() ?? 'Shared Chat',
                'createdAt' => $chat->getCreatedAt()->format('c'),
            ],
            'messages' => $messageData,
            'answering' => MessageApiFormatter::isAnswering($messages),
        ]);
    }

    /**
     * Passage for a source this shared chat already cited.
     * An unknown token and an uncited chunk id are the same not-found.
     */
    #[Route('/shared/{token}/rag/chunks/{chunkId}', name: 'shared_rag_chunk', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats/shared/{token}/rag/chunks/{chunkId}',
        operationId: 'getSharedChatRagChunk',
        summary: 'Load a cited knowledge passage for a shared chat',
        description: 'Returns the passage only when this share token is public and a message of that chat cites the chunk id. The chat list stores ids only.',
        security: [],
        tags: ['Chats'],
        parameters: [
            new OA\Parameter(name: 'token', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'chunkId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Passage text',
                content: new OA\JsonContent(
                    required: ['success', 'chunkId', 'fileId', 'text', 'startLine', 'endLine'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'chunkId', type: 'string'),
                        new OA\Property(property: 'fileId', type: 'integer'),
                        new OA\Property(property: 'fileName', type: 'string', nullable: true),
                        new OA\Property(property: 'groupKey', type: 'string'),
                        new OA\Property(property: 'text', type: 'string'),
                        new OA\Property(property: 'startLine', type: 'integer'),
                        new OA\Property(property: 'endLine', type: 'integer'),
                    ]
                )
            ),
            new OA\Response(response: 404, description: 'Share token or cited passage not found'),
        ]
    )]
    public function sharedRagChunk(string $token, string $chunkId): JsonResponse
    {
        $chat = $this->chatRepository->findPublicByShareToken($token);
        if (!$chat instanceof Chat) {
            return $this->json(['success' => false, 'error' => 'Passage not found'], Response::HTTP_NOT_FOUND);
        }
        $chatId = $chat->getId();
        if (null === $chatId || !$this->transcript->citesChunk($chatId, $chunkId)) {
            return $this->json(['success' => false, 'error' => 'Passage not found'], Response::HTTP_NOT_FOUND);
        }

        $passage = $this->vectorSearchService->passage($chat->getUserId(), $chunkId, 0);
        if (null === $passage) {
            return $this->json(['success' => false, 'error' => 'Passage not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['success' => true] + $passage);
    }

    #[Route('/{id}/continue', name: 'continue', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/chats/{id}/continue',
        operationId: 'continueSharedChat',
        summary: 'Continue a shared conversation as my copy',
        tags: ['Chats', 'IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 201,
                description: 'Copy created',
                content: new OA\JsonContent(
                    required: ['success', 'chat'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(
                            property: 'chat',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'title', type: 'string'),
                                new OA\Property(property: 'createdAt', type: 'string', format: 'date-time'),
                                new OA\Property(property: 'updatedAt', type: 'string', format: 'date-time'),
                                new OA\Property(property: 'access', type: 'string', example: 'owner'),
                                new OA\Property(
                                    property: 'owner',
                                    type: 'object',
                                    required: ['id', 'name'],
                                    properties: [
                                        new OA\Property(property: 'id', type: 'integer'),
                                        new OA\Property(property: 'name', type: 'string'),
                                    ]
                                ),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'Need Can use'),
            new OA\Response(response: 404, description: 'Chat not found'),
        ]
    )]
    public function continueAsCopy(int $id, #[CurrentUser] ?User $user, ConversationOwner $owner): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $chat = $this->chatRepository->find($id);
        $denied = $this->denyConversation($user, $chat, Permission::Use);
        if (null !== $denied) {
            return $denied;
        }
        \assert($chat instanceof Chat);

        $copy = $this->conversationCopyService->copyForUser($chat, $user);

        return $this->json([
            'success' => true,
            'chat' => [
                'id' => $copy->getId(),
                'title' => $copy->getTitle() ?? 'New Chat',
                'createdAt' => $copy->getCreatedAt()->format('c'),
                'updatedAt' => $copy->getUpdatedAt()->format('c'),
                'access' => 'owner',
                'owner' => $owner->of($copy),
            ],
        ], Response::HTTP_CREATED);
    }

    private function denyConversation(?User $user, ?Chat $chat, Permission $needed = Permission::Read): ?JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $level = $chat instanceof Chat ? $this->writers->levelOf($user, $chat) : null;

        return match (true) { // unreadable answers like missing; 403 only when readable but not usable
            null === $level => $this->json(['error' => 'Chat not found'], Response::HTTP_NOT_FOUND),
            !$level->implies($needed) => $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN),
            default => null,
        };
    }
}
