<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\OpenApi\File\FileReadingRefused;
use App\Entity\Chat;
use App\Entity\Project;
use App\Entity\User;
use App\Module\Chat\ProjectsModule;
use App\Repository\ChatRepository;
use App\Service\Project\File\ProjectFileGroups;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\File\ProjectSourceRemoval;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectService;
use App\Service\Project\ProjectSource;
use App\Service\Project\ProjectSourceService;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use App\Service\Project\Sharing\ProjectSourceViews;
use App\Service\Project\Sharing\ProjectViews;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Projects: HTTP only. The rules live in the services under
 * `App\Service\Project`. Every route answers 404 `feature_not_configured`
 * while `PROJECTS.ENABLED` is off (the module gate).
 */
#[Route('/api/v1/projects', name: 'api_projects_')]
#[OA\Tag(name: 'Projects')]
final class ProjectController extends AbstractController
{
    public function __construct(
        private readonly ProjectService $projects,
        private readonly ProjectSourceService $sources,
        private readonly ProjectChatMembership $membership,
        private readonly ChatRepository $chats,
        private readonly ProjectsAccess $access,
        private readonly ProjectFileGroups $groups,
        private readonly ProjectDoor $door,
        private readonly ProjectViews $views,
        private readonly ProjectSourceViews $sourceViews,
        private readonly ProjectSourceRemoval $removal,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects',
        summary: 'List the signed-in account\'s projects and those shared with it',
        tags: ['Projects'],
        responses: [
            // `calendarFiles` is not required: an app can be newer than the server it talks to.
            new OA\Response(response: 200, description: 'The own projects, then those shared with the account, each most recently changed first', content: new OA\JsonContent(
                required: ['success', 'projects', 'board'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'projects', type: 'array', items: new OA\Items(ref: '#/components/schemas/Project')),
                    new OA\Property(property: 'board', type: 'boolean', description: 'The project board is on for this account', example: false),
                    new OA\Property(property: 'calendarFiles', type: 'boolean', description: 'A date of the board can be downloaded as a calendar file by this account', example: false),
                    // Not required: an app can be newer than the server it talks to.
                    new OA\Property(property: 'export', type: 'boolean', description: 'This account can take a project along as one ZIP', example: false),
                    new OA\Property(property: 'canCreate', type: 'boolean', description: 'This account can have projects of its own; false for somebody who only works in projects shared with them', example: true),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Projects are turned off (feature_not_configured)'),
        ]
    )]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        if ($user instanceof User && $this->access->exists() && $this->door->opensList($user)) {
            return $this->json(['success' => true, ...$this->views->list($user)]);
        }

        return $this->deny($user) ?? $this->unavailable();
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects',
        summary: 'Create a project',
        tags: ['Projects'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name'], properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 120, example: 'New kitchen'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The project', content: new OA\JsonContent(
                required: ['success', 'project'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'project', ref: '#/components/schemas/Project'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Projects are turned off (feature_not_configured)'),
            new OA\Response(response: 422, description: 'The name is empty or too long'),
        ]
    )]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user)) {
            return $denied;
        }
        \assert($user instanceof User);
        $name = $this->body($request)['name'] ?? null;

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'project' => $this->views->project($this->projects->create((int) $user->getId(), \is_string($name) ? $name : ''), (int) $user->getId()),
        ], Response::HTTP_CREATED));
    }

    #[Route('/{uuid}', name: 'get', methods: ['GET'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}',
        summary: 'One project',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The project', content: new OA\JsonContent(
                required: ['success', 'project'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'project', ref: '#/components/schemas/Project'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
        ]
    )]
    public function get(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json(['success' => true, 'project' => $this->views->project($this->entered($uuid, $user), (int) $user->getId())]));
    }

    #[Route('/{uuid}', name: 'update', methods: ['PATCH'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Patch(
        path: '/api/v1/projects/{uuid}',
        summary: 'Change a project\'s name, description, instructions, pin, time zone or currency',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 120),
            new OA\Property(property: 'description', type: 'string', maxLength: 500, nullable: true),
            new OA\Property(property: 'instructions', type: 'string', nullable: true, description: 'Goes into the system prompt of the project\'s chats. Cut at PROJECTS.INSTRUCTIONS_MAX_CHARS.'),
            new OA\Property(property: 'pinned', type: 'boolean', description: 'Pinned projects are listed first.'),
            new OA\Property(property: 'timezone', type: 'string', nullable: true, example: 'Europe/Berlin', description: 'IANA zone for board times without a zone; null falls back to the owner\'s zone.'),
            new OA\Property(property: 'currency', type: 'string', nullable: true, example: 'EUR', description: 'ISO 4217 code of the board\'s costs.'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The changed project', content: new OA\JsonContent(
                required: ['success', 'project'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'project', ref: '#/components/schemas/Project'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
            new OA\Response(response: 422, description: 'A field is too long or not text'),
        ]
    )]
    public function update(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'project' => $this->views->project($this->projects->update($this->owned($uuid, $user), $this->body($request)), (int) $user->getId()),
        ]));
    }

    #[Route('/{uuid}', name: 'delete', methods: ['DELETE'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Delete(
        path: '/api/v1/projects/{uuid}',
        summary: 'Delete a project and its sources',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'chats', in: 'query', required: false, description: '`keep` (default): the chats stay as plain chats and lose the sources. `delete`: they are deleted too.', schema: new OA\Schema(type: 'string', enum: ['keep', 'delete'], default: 'keep')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Deleted', content: new OA\JsonContent(required: ['success'], properties: [new OA\Property(property: 'success', type: 'boolean', example: true)])),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
            new OA\Response(response: 422, description: '`chats` is neither keep nor delete'),
        ]
    )]
    public function delete(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $chats = (string) $request->query->get('chats', ProjectService::CHATS_KEEP);

        return $this->respond(function () use ($uuid, $user, $chats): JsonResponse {
            $this->projects->delete($this->owned($uuid, $user), $chats);

            return $this->json(['success' => true]);
        });
    }

    #[Route('/{uuid}/sources', name: 'sources_list', methods: ['GET'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/sources',
        summary: 'The sources of a project and where each stands',
        description: 'In parts of at most 1000 sources, because a project has no limit.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `next` of the part before; without it, the first part.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            // `next` is not required: an app can be newer than the server it talks to.
            new OA\Response(response: 200, description: 'One part of the sources, newest first', content: new OA\JsonContent(
                required: ['success', 'sources'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'sources', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectSource')),
                    new OA\Property(property: 'next', type: 'string', nullable: true, example: null, description: 'What to send as `after` for the next part; null when this is the last'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
            new OA\Response(response: 422, description: 'Unknown after'),
        ]
    )]
    public function sourcesList(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $after = $request->query->get('after');

        return $this->respond(function () use ($uuid, $user, $after): JsonResponse {
            $project = $this->entered($uuid, $user);
            $sources = $this->sources->list($project, \is_string($after) ? ProjectSourcePresenter::before($after) : null, $this->views->files($project, (int) $user->getId()));

            return $this->json([
                'success' => true,
                'sources' => $this->sourceViews->of($project, (int) $user->getId(), $sources),
                'next' => ProjectSourcePresenter::next($sources),
            ]);
        });
    }

    #[Route('/{uuid}/sources', name: 'sources_add', methods: ['POST'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/sources',
        summary: 'Add sources: files (multipart `files[]`), or JSON `{type: "link", url}`, or `{type: "text", title, text}`',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: [
            new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(properties: [
                new OA\Property(property: 'files[]', type: 'array', items: new OA\Items(type: 'string', format: 'binary')),
            ])),
            new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(properties: [
                new OA\Property(property: 'type', type: 'string', enum: ['link', 'text']),
                new OA\Property(property: 'url', type: 'string', format: 'uri'),
                new OA\Property(property: 'title', type: 'string', maxLength: 200),
                new OA\Property(property: 'text', type: 'string'),
            ])),
        ]),
        responses: [
            new OA\Response(response: 201, description: 'The sources that were added; a link that could not be read comes back with state `failed` and a reason', content: new OA\JsonContent(
                required: ['success', 'sources', 'errors'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'sources', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectSource')),
                    new OA\Property(property: 'errors', type: 'array', items: new OA\Items(properties: [
                        new OA\Property(property: 'filename', type: 'string'),
                        new OA\Property(property: 'error', type: 'string'),
                        new OA\Property(property: 'code', type: 'string', enum: ['type_refused', 'too_large', 'empty', 'rate_limited', 'storage_full', 'failed'], example: 'type_refused'),
                        new OA\Property(property: 'resetAt', type: 'integer', description: 'Only with `rate_limited`: Unix time at which the next file may be read. Missing when the limit never frees again by itself', example: 1767225600),
                    ], type: 'object')),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
            new OA\Response(response: 409, description: 'A limit was reached: the project holds PROJECTS.MAX_SOURCES files (code `project_full`), or the storage of the account is full (code `storage_full`)'),
            new FileReadingRefused('The limit for reading files is used up (code `rate_limited`); nothing was added'),
            new OA\Response(response: 422, description: 'The request names no valid source, or the text is too long (code `text_too_long`)'),
        ]
    )]
    public function sourcesAdd(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $request, $user): JsonResponse {
            $project = $this->entered($uuid, $user);
            $files = array_values(array_filter((array) $request->files->get('files', []), static fn ($f): bool => $f instanceof UploadedFile));
            if ([] !== $files) {
                $result = $this->sources->addFiles($project, $user, $files);

                return $this->json(['success' => true, 'sources' => $this->sourceViews->of($project, (int) $user->getId(), $result['added']), 'errors' => $result['errors']], Response::HTTP_CREATED);
            }
            $body = $this->body($request);
            $source = match ($body['type'] ?? null) {
                'link' => $this->sources->addLink($project, $user, \is_string($body['url'] ?? null) ? $body['url'] : ''),
                'text' => $this->sources->addText($project, $user, \is_string($body['title'] ?? null) ? $body['title'] : '', \is_string($body['text'] ?? null) ? $body['text'] : ''),
                default => throw ProjectException::invalid('Send files, or type "link" with url, or type "text" with title and text'),
            };

            return $this->json(['success' => true, 'sources' => $this->sourceViews->of($project, (int) $user->getId(), [$source]), 'errors' => []], Response::HTTP_CREATED);
        });
    }

    #[Route('/{uuid}/sources/{fileId}/refresh', name: 'sources_refresh', methods: ['POST'], requirements: ['uuid' => '[0-9a-fA-F-]{36}', 'fileId' => '\d+'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/sources/{fileId}/refresh',
        summary: 'Read a source again: fetch a link again, or read a file that is unread or could not be read',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'fileId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The source after reading; a file that still could not be read is failed with its reason', content: new OA\JsonContent(
                required: ['success', 'source'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'source', ref: '#/components/schemas/ProjectSource'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The source of somebody else, and the account does not own the project'),
            new OA\Response(response: 404, description: 'No such project or source, or the feature is off'),
            new OA\Response(response: 409, description: 'The storage of the account is full (code `storage_full`); the earlier snapshot stays'),
            new OA\Response(response: 422, description: 'Pasted text, or a file that is already read or being read'),
            new FileReadingRefused('The limit for reading files (code `rate_limited`) or the monthly budget (code `budget_used_up`) is used up; the file stays as it was'),
            new OA\Response(response: 502, description: 'The page could not be read; the earlier snapshot stays'),
        ]
    )]
    public function sourcesRefresh(string $uuid, int $fileId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $fileId, $user): JsonResponse {
            $project = $this->entered($uuid, $user);

            return $this->source($project, $user, $this->sources->refresh($project, $user, $fileId));
        });
    }

    #[Route('/{uuid}/sources/read', name: 'sources_read', methods: ['POST'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/sources/read',
        summary: 'Read every picture, film or recording that waits unread, one after another in the background',
        description: 'For a member their own files, for the owner every one they see. Whoever asks pays.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'The unread files went to the background reader; their rows show reading', content: new OA\JsonContent(
                required: ['success', 'queued'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'queued', type: 'integer', minimum: 0, example: 12),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
            new FileReadingRefused('The limit for reading files (code `rate_limited`) or the monthly budget (code `budget_used_up`) is used up; nothing changed'),
        ]
    )]
    public function sourcesRead(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'queued' => $this->sources->readAll($this->entered($uuid, $user), $user),
        ], Response::HTTP_ACCEPTED));
    }

    #[Route('/{uuid}/sources/{fileId}', name: 'sources_remove', methods: ['DELETE'], requirements: ['uuid' => '[0-9a-fA-F-]{36}', 'fileId' => '\d+'])]
    #[OA\Delete(
        path: '/api/v1/projects/{uuid}/sources/{fileId}',
        summary: 'Remove a source and its index entries',
        description: 'The own file is deleted for good. A file of a member the owner removes only leaves the project and stays in the member\'s library.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'fileId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Removed', content: new OA\JsonContent(required: ['success'], properties: [new OA\Property(property: 'success', type: 'boolean', example: true)])),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The source of somebody else, and the account does not own the project'),
            new OA\Response(response: 404, description: 'No such project or source, or the feature is off'),
        ]
    )]
    public function sourcesRemove(string $uuid, int $fileId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $fileId, $user): JsonResponse {
            $this->removal->remove($this->entered($uuid, $user), $fileId, (int) $user->getId());

            return $this->json(['success' => true]);
        });
    }

    #[Route('/{uuid}/sources/{fileId}', name: 'sources_move', methods: ['PATCH'], requirements: ['uuid' => '[0-9a-fA-F-]{36}', 'fileId' => '\d+'])]
    #[OA\Patch(
        path: '/api/v1/projects/{uuid}/sources/{fileId}',
        summary: 'Move a file into a group, or out of every group with `null`; the sorter never changes it again',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'fileId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['group'],
            properties: [new OA\Property(property: 'group', type: 'string', maxLength: 64, nullable: true, example: 'Offers')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'The file after the move', content: new OA\JsonContent(
                required: ['success', 'source'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'source', ref: '#/components/schemas/ProjectSource'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The file of somebody else, and the account does not own the project'),
            new OA\Response(response: 404, description: 'No such project or file, or the feature is off'),
            new OA\Response(response: 422, description: 'The group is not one line of 1 to 64 characters'),
        ]
    )]
    public function sourcesMove(string $uuid, int $fileId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $fileId, $request, $user): JsonResponse {
            $project = $this->entered($uuid, $user);

            return $this->source($project, $user, $this->groups->move($project, $fileId, $this->body($request), (int) $user->getId()));
        });
    }

    #[Route('/{uuid}/groups/rename', name: 'groups_rename', methods: ['POST'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/groups/rename',
        summary: 'Rename a group of files; onto an existing name the two groups merge',
        description: 'A member can while every file they see in the group is their own.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['from', 'to'],
            properties: [
                new OA\Property(property: 'from', type: 'string', maxLength: 64, example: 'Offers'),
                new OA\Property(property: 'to', type: 'string', maxLength: 64, example: 'Quotes'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'How many files moved', content: new OA\JsonContent(
                required: ['success', 'moved'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'moved', type: 'integer', example: 4),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The group has files of others, and the account does not own the project'),
            new OA\Response(response: 404, description: 'No such project or group, or the feature is off'),
            new OA\Response(response: 422, description: 'A name is not one line of 1 to 64 characters'),
        ]
    )]
    public function groupsRename(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $request, $user): JsonResponse {
            $body = $this->body($request);

            return $this->json(['success' => true, 'moved' => $this->groups->rename($this->entered($uuid, $user), $body['from'] ?? null, $body['to'] ?? null, (int) $user->getId())]);
        });
    }

    #[Route('/{uuid}/chats', name: 'chats_list', methods: ['GET'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/chats',
        summary: 'The chats in a project',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Chats, most recently changed first', content: new OA\JsonContent(
                required: ['success', 'chats'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'chats', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectChat')),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
        ]
    )]
    public function chatsList(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'chats' => $this->views->chats($this->entered($uuid, $user), (int) $user->getId()),
        ]));
    }

    #[Route('/{uuid}/chats', name: 'chats_create', methods: ['POST'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/chats',
        summary: 'Start a new chat inside a project',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'title', type: 'string', maxLength: 255, example: 'Tiles and grout')])),
        responses: [
            new OA\Response(response: 201, description: 'The new chat', content: new OA\JsonContent(
                required: ['success', 'chat'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'chat', ref: '#/components/schemas/ProjectChat'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
        ]
    )]
    public function chatsCreate(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $request, $user): JsonResponse {
            $title = $this->body($request)['title'] ?? null;
            $chat = $this->membership->start($this->entered($uuid, $user), (int) $user->getId(), \is_string($title) ? $title : null);

            return $this->json(['success' => true, 'chat' => $this->views->chat($chat, (int) $user->getId())], Response::HTTP_CREATED);
        });
    }

    #[Route('/{uuid}/chats/{chatId}', name: 'chats_join', methods: ['PUT'], requirements: ['uuid' => '[0-9a-fA-F-]{36}', 'chatId' => '\d+'])]
    #[OA\Put(
        path: '/api/v1/projects/{uuid}/chats/{chatId}',
        summary: 'Move one of the account\'s chats into the project',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'chatId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The chat is in the project; its later turns search the sources', content: new OA\JsonContent(required: ['success'], properties: [new OA\Property(property: 'success', type: 'boolean', example: true)])),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project or chat, or the feature is off'),
            new OA\Response(response: 422, description: 'The chat is not a web chat'),
        ]
    )]
    public function chatsJoin(string $uuid, int $chatId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $chatId, $user): JsonResponse {
            $project = $this->entered($uuid, $user);
            $this->membership->move($this->ownChat($chatId, $user), $project->getUuid());

            return $this->json(['success' => true]);
        });
    }

    #[Route('/{uuid}/chats/{chatId}', name: 'chats_leave', methods: ['DELETE'], requirements: ['uuid' => '[0-9a-fA-F-]{36}', 'chatId' => '\d+'])]
    #[OA\Delete(
        path: '/api/v1/projects/{uuid}/chats/{chatId}',
        summary: 'Take a chat out of the project; its later turns no longer see the sources',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'chatId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The chat is a plain chat again', content: new OA\JsonContent(required: ['success'], properties: [new OA\Property(property: 'success', type: 'boolean', example: true)])),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project or chat, or the feature is off'),
        ]
    )]
    public function chatsLeave(string $uuid, int $chatId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $chatId, $user): JsonResponse {
            $project = $this->entered($uuid, $user);
            $chat = $this->ownChat($chatId, $user);
            if ($chat->getProjectId() !== $project->getId()) {
                throw ProjectException::notFound('Chat');
            }
            $this->membership->move($chat, null);

            return $this->json(['success' => true]);
        });
    }

    /** The project for its owner alone; a member gets 403. */
    private function owned(string $uuid, User $user): Project
    {
        return $this->door->own($uuid, (int) $user->getId());
    }

    /** The project for its owner or a member. */
    private function entered(string $uuid, User $user): Project
    {
        return $this->door->enter($uuid, (int) $user->getId());
    }

    private function source(Project $project, User $user, ProjectSource $source): JsonResponse
    {
        return $this->json(['success' => true, 'source' => $this->sourceViews->of($project, (int) $user->getId(), [$source])[0]]);
    }

    private function ownChat(int $chatId, User $user): Chat
    {
        $chat = $this->chats->find($chatId);
        if (!$chat instanceof Chat || $chat->getUserId() !== $user->getId()) {
            throw ProjectException::notFound('Chat');
        }

        return $chat;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent(), true);

        return \is_array($body) ? $body : [];
    }

    /**
     * @param callable(): JsonResponse $action
     */
    private function respond(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (ProjectException $e) {
            $body = ['error' => $e->getMessage(), 'code' => $e->reason, 'resetAt' => $e->resetAt];

            return $this->json(array_filter($body, static fn (mixed $value): bool => null !== $value), $e->getCode());
        }
    }

    /**
     * The flag is checked here as well as by the module gate: an install
     * whose gate row is missing must still answer 404 while projects are off.
     * While projects are for admins only, everyone else gets the same 404.
     */
    private function deny(?User $user, ?string $uuid = null): ?JsonResponse
    {
        if (!$this->access->exists()) {
            return $this->unavailable();
        }
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->door->opens($user, ProjectFeature::Projects, $uuid) ? null : $this->unavailable();
    }

    private function unavailable(): JsonResponse
    {
        return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
