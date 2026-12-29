<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ModerationBlock;
use App\Entity\User;
use App\Service\Chat\Shared\WritingOffer;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Exception\ShareNotAllowedException;
use App\Service\Iam\Exception\UnknownResourceKindException;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\SharedInbox;
use App\Service\Iam\ShareService;
use App\Service\Moderation\ContentBlockedException;
use App\Service\Moderation\ModerationBlocks;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[OA\Tag(name: 'IAM Sharing')]
final class ShareController extends AbstractController
{
    public function __construct(
        private readonly IamConfig $iamConfig,
        private readonly ShareService $shareService,
        private readonly AccessGate $accessGate,
        private readonly SharedInbox $sharedInbox,
        private readonly RateLimiterFactoryInterface $iamSubjectSearchLimiter,
        private readonly ModerationBlocks $moderationBlocks,
        private readonly WritingOffer $writing,
    ) {
    }

    #[Route('/api/v1/shares', name: 'shares_list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/shares',
        operationId: 'listShares',
        summary: 'List who this item is shared with',
        tags: ['IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'kind', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'resource', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Shares',
                content: new OA\JsonContent(
                    required: ['shares', 'shareBlocked', 'writing'],
                    properties: [
                        new OA\Property(property: 'shareBlocked', type: 'boolean', example: false, description: 'True when an operator removed this chat from sharing after a report. New grants are refused.'),
                        new OA\Property(
                            property: 'writing',
                            type: 'object',
                            nullable: true,
                            description: 'Whether other people can be let write in this chat ("Can write"). Null for anything but a chat, and while writing together is off.',
                            required: ['possible', 'hasMessages'],
                            properties: [
                                new OA\Property(property: 'possible', type: 'boolean', example: true, description: 'False for a chat that is in no project'),
                                new OA\Property(property: 'hasMessages', type: 'boolean', example: true, description: 'True when a new person will find messages in the chat'),
                            ]
                        ),
                        new OA\Property(
                            property: 'shares',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'kind', 'resourceId', 'subjectType', 'subjectId', 'permission'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'integer'),
                                    new OA\Property(property: 'kind', type: 'string'),
                                    new OA\Property(property: 'resourceId', type: 'string'),
                                    new OA\Property(property: 'subjectType', type: 'string', enum: ['user', 'group', 'everyone']),
                                    new OA\Property(property: 'subjectId', type: 'integer'),
                                    new OA\Property(property: 'permission', type: 'string', enum: ['read', 'use', 'edit', 'manage']),
                                    new OA\Property(property: 'name', type: 'string'),
                                    new OA\Property(property: 'email', type: 'string', nullable: true),
                                    new OA\Property(property: 'grantedBy', type: 'integer'),
                                    new OA\Property(property: 'created', type: 'integer', format: 'int64'),
                                    new OA\Property(property: 'effective', type: 'boolean', description: 'False when an everyone share is stored but does not currently reach other accounts. The row can still be revoked.'),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'kind and resource are required'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Feature disabled or item not found'),
        ]
    )]
    public function list(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);
        $kind = (string) $request->query->get('kind', '');
        $resource = (string) $request->query->get('resource', '');
        if ('' === $kind || '' === $resource) {
            return $this->json(['error' => 'kind and resource are required.'], Response::HTTP_BAD_REQUEST);
        }
        if (!$this->accessGate->decide($user, $kind, $resource, Permission::Manage)) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'shares' => $this->shareService->serializeShares(
                $this->shareService->listForResource($kind, $resource),
            ),
            'shareBlocked' => ConversationKind::KEY === $kind && ctype_digit($resource)
                && null !== $this->moderationBlocks->find(ModerationBlock::CONTENT_TYPE_CHAT, (int) $resource),
            'writing' => $this->writing->forResource($kind, $resource),
        ]);
    }

    #[Route('/api/v1/shares', name: 'shares_grant', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/shares',
        operationId: 'grantShare',
        summary: 'Share an item with a user, a group, or everyone',
        tags: ['IAM Sharing'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['kind', 'resource', 'subjectType', 'permission'],
                properties: [
                    new OA\Property(property: 'kind', type: 'string', example: 'conversation'),
                    new OA\Property(property: 'resource', type: 'string', example: '42'),
                    new OA\Property(property: 'subjectType', type: 'string', enum: ['user', 'group', 'everyone']),
                    new OA\Property(property: 'subjectId', type: 'integer', example: 3, description: 'Required for user and group; ignored for everyone'),
                    new OA\Property(property: 'permission', type: 'string', enum: ['read', 'use', 'edit', 'manage'], example: 'use'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Share created or updated',
                content: new OA\JsonContent(
                    required: ['share'],
                    properties: [
                        new OA\Property(
                            property: 'share',
                            required: ['id', 'kind', 'resourceId', 'subjectType', 'subjectId', 'permission'],
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'kind', type: 'string'),
                                new OA\Property(property: 'resourceId', type: 'string'),
                                new OA\Property(property: 'subjectType', type: 'string', enum: ['user', 'group', 'everyone']),
                                new OA\Property(property: 'subjectId', type: 'integer'),
                                new OA\Property(property: 'permission', type: 'string', enum: ['read', 'use', 'edit', 'manage']),
                                new OA\Property(property: 'name', type: 'string'),
                                new OA\Property(property: 'email', type: 'string', nullable: true),
                                new OA\Property(property: 'grantedBy', type: 'integer'),
                                new OA\Property(property: 'created', type: 'integer', format: 'int64'),
                                new OA\Property(property: 'effective', type: 'boolean', description: 'False when an everyone share is stored but does not currently reach other accounts. The row can still be revoked.'),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid input'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'Not allowed, or the item was removed from sharing after a content report (error content_blocked)'),
            new OA\Response(response: 404, description: 'Feature disabled'),
            new OA\Response(response: 422, description: 'Permission not supported for this item'),
        ]
    )]
    public function grant(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);
        $data = $this->jsonBody($request);

        try {
            $share = $this->shareService->grant(
                $user,
                (string) ($data['kind'] ?? ''),
                (string) ($data['resource'] ?? ''),
                (string) ($data['subjectType'] ?? ''),
                (int) ($data['subjectId'] ?? 0),
                (string) ($data['permission'] ?? ''),
                (string) ($request->getClientIp() ?? ''),
            );
        } catch (ShareNotAllowedException $e) {
            if (ContentBlockedException::CODE === $e->errorCode) {
                return $this->json(['error' => ContentBlockedException::CODE, 'message' => $e->getMessage()], Response::HTTP_FORBIDDEN);
            }
            $status = str_contains($e->getMessage(), 'cannot be shared')
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : Response::HTTP_FORBIDDEN;

            return $this->json(['error' => $e->getMessage()], $status);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (UnknownResourceKindException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['share' => $this->shareService->serializeShare($share)], Response::HTTP_CREATED);
    }

    #[Route('/api/v1/shares', name: 'shares_revoke', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/shares',
        operationId: 'revokeShare',
        summary: 'Stop sharing an item with a user, a group, or everyone',
        tags: ['IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'kind', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'resource', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'subjectType', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'subjectId', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Removed',
                content: new OA\JsonContent(
                    required: ['success'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'kind, resource and subjectType are required'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'Not allowed'),
            new OA\Response(response: 404, description: 'Feature disabled'),
        ]
    )]
    public function revoke(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);
        $kind = (string) $request->query->get('kind', '');
        $resource = (string) $request->query->get('resource', '');
        $subjectType = (string) $request->query->get('subjectType', '');
        $subjectId = (int) $request->query->get('subjectId', 0);
        if ('' === $kind || '' === $resource || '' === $subjectType) {
            return $this->json(['error' => 'kind, resource and subjectType are required.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->shareService->revoke(
                $user,
                $kind,
                $resource,
                $subjectType,
                $subjectId,
                (string) ($request->getClientIp() ?? ''),
            );
        } catch (ShareNotAllowedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (UnknownResourceKindException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => true]);
    }

    #[Route('/api/v1/iam/subjects', name: 'iam_subjects', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/iam/subjects',
        operationId: 'searchIamSubjects',
        summary: 'Search people and groups to share with',
        tags: ['IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Users, groups, and everyone',
                content: new OA\JsonContent(
                    required: ['subjects', 'personScope'],
                    properties: [
                        new OA\Property(
                            property: 'personScope',
                            type: 'string',
                            enum: ['shared-group', 'everyone'],
                            description: 'shared-group: people who share a group with the actor. everyone: any account, because user search is on.',
                        ),
                        new OA\Property(
                            property: 'subjects',
                            type: 'array',
                            items: new OA\Items(
                                required: ['type', 'id', 'name', 'pinned'],
                                properties: [
                                    new OA\Property(property: 'type', type: 'string', enum: ['user', 'group', 'everyone']),
                                    new OA\Property(property: 'id', type: 'integer'),
                                    new OA\Property(property: 'name', type: 'string'),
                                    new OA\Property(property: 'email', type: 'string', nullable: true),
                                    new OA\Property(property: 'pinned', type: 'boolean'),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Feature disabled'),
            new OA\Response(response: 429, description: 'Too many searches — try again in a minute'),
        ]
    )]
    public function subjects(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);

        $limit = $this->iamSubjectSearchLimiter->create('user:'.$user->getId())->consume();
        if (!$limit->isAccepted()) {
            return $this->json(['error' => 'Too many searches. Try again in a minute.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->json([
            'personScope' => $this->iamConfig->isUserSearchEnabled((int) $user->getId()) ? 'everyone' : 'shared-group',
            'subjects' => $this->shareService->searchSubjects($user, (string) $request->query->get('q', '')),
        ]);
    }

    #[Route('/api/v1/me/shared', name: 'me_shared', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/me/shared',
        operationId: 'listSharedWithMe',
        summary: 'Items shared with me',
        tags: ['IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'kind', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Shared items',
                content: new OA\JsonContent(
                    required: ['items'],
                    properties: [
                        new OA\Property(
                            property: 'items',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'name', 'icon', 'permission', 'sharedVia', 'sharedAt', 'isNew'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'string'),
                                    new OA\Property(property: 'name', type: 'string'),
                                    new OA\Property(property: 'icon', type: 'string'),
                                    new OA\Property(property: 'meta', type: 'object'),
                                    new OA\Property(property: 'permission', type: 'string'),
                                    new OA\Property(property: 'ownerId', type: 'integer', nullable: true),
                                    new OA\Property(property: 'ownerName', type: 'string', nullable: true),
                                    new OA\Property(
                                        property: 'sharedVia',
                                        description: 'The subject through which the item reaches this user (the winning grant)',
                                        required: ['type', 'name'],
                                        properties: [
                                            new OA\Property(property: 'type', type: 'string', enum: ['user', 'group', 'everyone']),
                                            new OA\Property(property: 'name', type: 'string', description: 'Group name, or empty for "everyone" / a direct share', example: 'Sales'),
                                        ],
                                        type: 'object',
                                    ),
                                    new OA\Property(property: 'sharedAt', type: 'integer', description: 'Unix time the item first reached this user', example: 1788721849),
                                    new OA\Property(property: 'isNew', type: 'boolean', description: 'Arrived after the user last opened their incoming list', example: true),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'kind is required or unknown'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Feature disabled'),
        ]
    )]
    public function sharedWithMe(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);
        $kind = (string) $request->query->get('kind', '');
        if ('' === $kind) {
            return $this->json(['error' => 'kind is required.'], Response::HTTP_BAD_REQUEST);
        }
        $userId = (int) $user->getId();

        try {
            $rows = $this->shareService->listSharedWith($userId, $kind);
        } catch (UnknownResourceKindException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        $lastSeenAt = $this->sharedInbox->lastSeenAt($userId, $kind);
        $opened = $this->sharedInbox->openedMarks($userId, $kind);

        return $this->json([
            'items' => array_map(
                fn (array $row) => $this->shareService->serializeSharedItem(
                    $row,
                    $this->sharedInbox->rowIsNew($row, $userId, $lastSeenAt, $opened),
                ),
                $rows,
            ),
        ]);
    }

    #[Route('/api/v1/me/shared/unseen', name: 'me_shared_unseen', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/me/shared/unseen',
        operationId: 'countUnseenShared',
        summary: 'How many items of a kind reached me since I last opened my incoming list',
        tags: ['IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'kind', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: 'conversation')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Unseen count',
                content: new OA\JsonContent(
                    required: ['count', 'lastSeenAt'],
                    properties: [
                        new OA\Property(property: 'count', type: 'integer', example: 2),
                        new OA\Property(property: 'lastSeenAt', type: 'integer', description: 'Unix time of the last visit, 0 if never', example: 1788721849),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'kind is required or unknown'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Feature disabled'),
        ]
    )]
    public function unseenShared(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);
        $kind = (string) $request->query->get('kind', '');
        if ('' === $kind) {
            return $this->json(['error' => 'kind is required.'], Response::HTTP_BAD_REQUEST);
        }
        $userId = (int) $user->getId();

        try {
            $count = $this->sharedInbox->countUnseen($userId, $kind);
        } catch (UnknownResourceKindException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json([
            'count' => $count,
            'lastSeenAt' => $this->sharedInbox->lastSeenAt($userId, $kind),
        ]);
    }

    #[Route('/api/v1/me/shared/seen', name: 'me_shared_seen', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/me/shared/seen',
        operationId: 'markSharedSeen',
        summary: 'Mark my incoming list of a kind as seen (clears the "new" indicator)',
        tags: ['IAM Sharing'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['kind'],
                properties: [
                    new OA\Property(property: 'kind', type: 'string', example: 'conversation'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Watermark moved',
                content: new OA\JsonContent(
                    required: ['success', 'lastSeenAt'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'lastSeenAt', type: 'integer', example: 1788721849),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'kind is required or unknown'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Feature disabled'),
        ]
    )]
    public function markSharedSeen(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);
        $payload = json_decode((string) $request->getContent(), true);
        $kind = is_array($payload) ? (string) ($payload['kind'] ?? '') : '';
        if ('' === $kind) {
            return $this->json(['error' => 'kind is required.'], Response::HTTP_BAD_REQUEST);
        }
        $userId = (int) $user->getId();

        try {
            $lastSeenAt = $this->sharedInbox->markSeen($userId, $kind);
        } catch (UnknownResourceKindException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => true, 'lastSeenAt' => $lastSeenAt]);
    }

    #[Route('/api/v1/me/shared/opened', name: 'me_shared_opened', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/me/shared/opened',
        operationId: 'markSharedItemSeen',
        summary: 'Mark one shared item as opened without clearing the rest of the incoming list',
        tags: ['IAM Sharing'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['kind', 'resourceId'],
                properties: [
                    new OA\Property(property: 'kind', type: 'string', example: 'conversation'),
                    new OA\Property(property: 'resourceId', type: 'string', example: '42'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'That item is no longer new',
                content: new OA\JsonContent(
                    required: ['success'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'kind or resourceId is missing, unknown, or invalid'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Feature disabled'),
        ]
    )]
    public function markSharedItemSeen(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);
        $payload = json_decode((string) $request->getContent(), true);
        $kind = is_array($payload) ? (string) ($payload['kind'] ?? '') : '';
        $resourceId = is_array($payload) ? (string) ($payload['resourceId'] ?? '') : '';
        if ('' === $kind || '' === $resourceId) {
            return $this->json(['error' => 'kind and resourceId are required.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->sharedInbox->markItemSeen((int) $user->getId(), $kind, $resourceId);
        } catch (UnknownResourceKindException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => true]);
    }

    private function guard(?User $user): ?JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->iamConfig->isSharingEnabled((int) $user->getId())) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(Request $request): array
    {
        $data = json_decode((string) $request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
