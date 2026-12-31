<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\User;
use App\Module\Chat\ProjectsModule;
use App\Repository\ChatRepository;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectChatSharing;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use App\Service\Project\Sharing\ProjectFileSharing;
use App\Service\Project\Sharing\ProjectItemSharing;
use App\Service\Project\Sharing\ProjectMembership;
use App\Service\Project\Sharing\ProjectSourceViews;
use App\Service\Project\Sharing\ProjectViews;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Who is in a project, leaving it, and what a person shows the others.
 * Inviting and removing people is `POST` and `DELETE /api/v1/shares` with
 * the kind `project`. While projects cannot be shared for the owner, every
 * route answers 404 `feature_not_configured`.
 */
#[Route('/api/v1/projects/{uuid}', name: 'api_projects_sharing_', requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
#[OA\Tag(name: 'Projects')]
final class ProjectSharingController extends AbstractController
{
    public function __construct(
        private readonly ProjectDoor $door,
        private readonly ProjectsAccess $access,
        private readonly ProjectMembership $membership,
        private readonly ProjectChatSharing $chatSharing,
        private readonly ProjectItemSharing $itemSharing,
        private readonly ProjectItemPresenter $items,
        private readonly ProjectViews $views,
        private readonly ChatRepository $chats,
        private readonly ProjectFileSharing $fileSharing,
        private readonly ProjectSourceViews $sourceViews,
    ) {
    }

    #[Route('/members', name: 'members', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/members',
        summary: 'Who is in the project',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The owner first, then the members by name', content: new OA\JsonContent(
                required: ['success', 'members'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'members', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectMember')),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or projects cannot be shared'),
        ]
    )]
    public function members(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($uuid, $user, fn (Project $project, int $userId): array => ['members' => $this->membership->of($project, $userId)]);
    }

    #[Route('/members/me', name: 'leave', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/projects/{uuid}/members/me',
        summary: 'Leave a project somebody shared with the account',
        description: 'The chats the person shared with the project stay in it and pass to its owner, with every message under the name of its author. Their other chats leave with them as ordinary chats.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The person is out', content: new OA\JsonContent(required: ['success'], properties: [new OA\Property(property: 'success', type: 'boolean', example: true)])),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The owner cannot leave'),
            new OA\Response(response: 404, description: 'No such project, or projects cannot be shared'),
            new OA\Response(response: 409, description: 'A group brings the person in (member_by_group): they leave the group'),
        ]
    )]
    public function leave(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($uuid, $user, function (Project $project, int $userId): array {
            $this->membership->leave($project, $userId);

            return [];
        });
    }

    #[Route('/chats/{chatId}', name: 'chat', methods: ['PATCH'], requirements: ['chatId' => '\d+'])]
    #[OA\Patch(
        path: '/api/v1/projects/{uuid}/chats/{chatId}',
        summary: 'Share one of the account\'s chats with the project, or take it back',
        description: 'Sharing shows the chat, its files and what the board took from it to everybody in the project. Taking it back hides the chat; its files and items stay.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'chatId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['sharedWithProject'],
            properties: [new OA\Property(property: 'sharedWithProject', type: 'boolean', example: true)]
        )),
        responses: [
            new OA\Response(response: 200, description: 'The chat', content: new OA\JsonContent(
                required: ['success', 'chat'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'chat', ref: '#/components/schemas/ProjectChat'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The chat of somebody else in the project'),
            new OA\Response(response: 404, description: 'No such project or chat, or projects cannot be shared'),
            new OA\Response(response: 422, description: 'Nobody else is in the project (project_not_shared), or the chat was removed from sharing (content_blocked)'),
        ]
    )]
    public function chat(string $uuid, int $chatId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($uuid, $user, function (Project $project, int $userId) use ($chatId, $request): array {
            $chat = $this->ownChat($project, $chatId, $userId);
            $shared = json_decode($request->getContent(), true)['sharedWithProject'] ?? null;
            if (!\is_bool($shared)) {
                throw ProjectException::invalid('sharedWithProject must be true or false');
            }
            $shared ? $this->chatSharing->share($project, $chat) : $this->chatSharing->takeBack($project, $chat);

            return ['chat' => $this->views->chat($chat, $userId)];
        });
    }

    #[Route('/chats/share', name: 'chats', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/chats/share',
        summary: 'Share every chat the account has in the project with it',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'How many chats are shared now that were not', content: new OA\JsonContent(
                required: ['success', 'shared'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'shared', type: 'integer', example: 3),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or projects cannot be shared'),
            new OA\Response(response: 422, description: 'Nobody else is in the project (project_not_shared)'),
        ]
    )]
    public function chats(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($uuid, $user, fn (Project $project, int $userId): array => ['shared' => $this->chatSharing->shareAllOf($project, $userId)]);
    }

    #[Route('/items/{itemId}/share', name: 'item', methods: ['POST'], requirements: ['itemId' => '[0-9a-fA-F-]{36}'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/items/{itemId}/share',
        summary: 'Show an item from a private chat to everybody in the project',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'itemId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The item', content: new OA\JsonContent(
                required: ['success', 'item'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'item', ref: '#/components/schemas/ProjectBoardItem'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project or item, the board is off, or projects cannot be shared'),
            new OA\Response(response: 422, description: 'Nobody else is in the project (project_not_shared)'),
        ]
    )]
    public function item(string $uuid, string $itemId, #[CurrentUser] ?User $user): JsonResponse
    {
        if ($user instanceof User && !$this->door->opens($user, ProjectFeature::Board, $uuid)) {
            return $this->unavailable();
        }

        return $this->answer($uuid, $user, fn (Project $project, int $userId): array => [
            'item' => $this->items->item($this->itemSharing->share($project, $itemId, $userId), $userId),
        ]);
    }

    #[Route('/sources/{fileId}/share', name: 'source', methods: ['POST'], requirements: ['fileId' => '\d+'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/sources/{fileId}/share',
        summary: 'Show a file from a private chat to everybody in the project',
        description: 'With the attachments of a mail and what the board read out of the file.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'fileId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The file', content: new OA\JsonContent(
                required: ['success', 'source'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'source', ref: '#/components/schemas/ProjectSource'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project or file, or projects cannot be shared'),
            new OA\Response(response: 422, description: 'Nobody else is in the project (project_not_shared)'),
        ]
    )]
    public function source(string $uuid, int $fileId, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($uuid, $user, fn (Project $project, int $userId): array => [
            'source' => $this->sourceViews->file($project, $userId, $this->fileSharing->share($project, $fileId, $userId)),
        ]);
    }

    /**
     * @param \Closure(Project, int): array<string, mixed> $act for the owner or a member
     */
    private function answer(string $uuid, ?User $user, \Closure $act): JsonResponse
    {
        if (!$this->access->sharingExists()) {
            return $this->unavailable();
        }
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->door->opens($user, ProjectFeature::Sharing, $uuid)) {
            return $this->unavailable();
        }
        try {
            $userId = (int) $user->getId();

            return $this->json(['success' => true, ...$act($this->door->enter($uuid, $userId), $userId)]);
        } catch (ProjectException $e) {
            return $this->json(array_filter(['error' => $e->getMessage(), 'code' => $e->reason], \is_string(...)), $e->getCode());
        }
    }

    /** Somebody else's shared chat is known to everybody in the project, their private one to nobody. */
    private function ownChat(Project $project, int $chatId, int $userId): Chat
    {
        $chat = $this->chats->find($chatId);
        if (!$chat instanceof Chat || $chat->getProjectId() !== $project->getId() || ($chat->getUserId() !== $userId && !$chat->isProjectShared())) {
            throw ProjectException::notFound('Chat');
        }
        if ($chat->getUserId() !== $userId) {
            throw ProjectException::forbidden('Only its author can share a chat or take it back');
        }

        return $chat;
    }

    private function unavailable(): JsonResponse
    {
        return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
