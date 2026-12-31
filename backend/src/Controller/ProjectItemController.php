<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Module\Chat\ProjectsModule;
use App\Service\Project\Board\ProjectQuickAdd;
use App\Service\Project\Item\ProjectItemAnswers;
use App\Service\Project\Item\ProjectItemList;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The items of a project's board: HTTP only, the rules live in
 * `App\Service\Project\Item`. Every route answers 404
 * `feature_not_configured` while `PROJECTS.ENABLED` or
 * `PROJECTS.BOARD_ENABLED` is off.
 */
#[Route('/api/v1/projects/{uuid}/items', name: 'api_projects_items_', requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
#[OA\Tag(name: 'Projects')]
final class ProjectItemController extends AbstractController
{
    private const ITEM_ID = '[0-9a-fA-F-]{36}';

    public function __construct(
        private readonly ProjectDoor $door,
        private readonly ProjectItemService $items,
        private readonly ProjectItemList $itemList,
        private readonly ProjectQuickAdd $quickAdd,
        private readonly ProjectItemAnswers $answers,
        private readonly ProjectItemPresenter $presenter,
        private readonly ProjectsAccess $access,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/items',
        summary: 'The items of a project\'s board that the signed-in person may see',
        description: 'In parts of at most 1000 items, because a project has no limit. What is still ahead comes first: what waits for a yes or no, open tasks, and dates that are not over.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'kind', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['task', 'date', 'decision', 'cost', 'note'])),
            new OA\Parameter(name: 'state', in: 'query', required: false, description: 'Without it, dropped items are left out.', schema: new OA\Schema(type: 'string', enum: ['proposed', 'open', 'done', 'dropped'])),
            new OA\Parameter(name: 'waiting', in: 'query', required: false, description: '`1`: only open tasks that wait on someone else ("Waiting on others").', schema: new OA\Schema(type: 'string', enum: ['1'])),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `next` of the part before; without it, the first part.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            // `next` and `openLeft` are not required: an app can be newer than the server it talks to.
            new OA\Response(response: 200, description: 'One part of the items, in plan order, then by time', content: new OA\JsonContent(
                required: ['success', 'items'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectBoardItem')),
                    new OA\Property(property: 'next', type: 'string', nullable: true, example: null, description: 'What to send as `after` for the next part; null when this is the last'),
                    new OA\Property(property: 'openLeft', type: 'boolean', example: false, description: 'Some of what is still ahead is in a part to come'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
            new OA\Response(response: 422, description: 'Unknown kind, state or after'),
        ]
    )]
    public function list(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $kind = $request->query->get('kind');
        $state = $request->query->get('state');
        $waiting = '1' === $request->query->get('waiting');
        $after = $request->query->get('after');

        return $this->respond(function () use ($uuid, $user, $kind, $state, $waiting, $after): JsonResponse {
            $project = $this->entered($uuid, $user);
            $part = $this->itemList->part($project, (int) $user->getId(), \is_string($kind) ? $kind : null, \is_string($state) ? $state : null, $waiting, \is_string($after) ? $after : null);

            return $this->json([
                'success' => true,
                'items' => $this->presenter->items((int) $project->getId(), $part->items, (int) $user->getId()),
                'next' => $part->next,
                'openLeft' => $part->openLeft,
            ]);
        });
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/items',
        summary: 'Add an item to a project\'s board by hand; it is written at once (state open)',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ProjectBoardItemInput')),
        responses: [
            new OA\Response(response: 201, description: 'The item', content: new OA\JsonContent(
                required: ['success', 'item'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'item', ref: '#/components/schemas/ProjectBoardItem'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
            new OA\Response(response: 422, description: 'A field is missing, not allowed for the kind or invalid, or the project holds PROJECTS.MAX_ITEMS items (code `project_full`)'),
        ]
    )]
    public function create(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $body = $this->body($request);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'item' => $this->presenter->item($this->items->create($this->entered($uuid, $user), (int) $user->getId(), $body), (int) $user->getId()),
        ], Response::HTTP_CREATED));
    }

    #[Route('/quick', name: 'quick', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/items/quick',
        summary: 'Add what a person typed in one line to the Tasks or the Calendar tab',
        description: 'The person\'s model reads the line: the day, the time, the repetition and the person in it, and several things in one line become several items. All of them are written at once (state open, source manual), or none. A task whose line could not be read is added as typed (`asTyped`). A date needs a day: without one nothing is written.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['kind', 'text'],
            properties: [
                new OA\Property(property: 'kind', type: 'string', enum: ['task', 'date'], example: 'task'),
                new OA\Property(property: 'text', type: 'string', maxLength: 500, example: 'Call Anna on Friday'),
                new OA\Property(property: 'timezone', type: 'string', nullable: true, example: 'Europe/Berlin', description: 'IANA zone of the person\'s screen, for a project without a zone of its own; an unknown one is ignored'),
            ]
        )),
        responses: [
            new OA\Response(response: 201, description: 'The items the line became', content: new OA\JsonContent(
                required: ['success', 'items', 'asTyped'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'items', type: 'array', minItems: 1, items: new OA\Items(ref: '#/components/schemas/ProjectBoardItem')),
                    new OA\Property(property: 'asTyped', type: 'boolean', example: false, description: 'The line could not be read; the task holds the text as typed'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
            new OA\Response(response: 422, description: 'Nothing was written: the text is empty or too long, the project is full, or a date could not be added', content: new OA\JsonContent(
                required: ['error'],
                properties: [
                    new OA\Property(property: 'error', type: 'string', example: 'The line names no day'),
                    new OA\Property(property: 'code', type: 'string', enum: ['day_missing', 'not_read', 'project_full'], example: 'day_missing', description: '`day_missing`: a date without a day. `not_read`: the line could not be read now, for example with the budget used up. `project_full`: the project holds the most items it can.'),
                ]
            )),
        ]
    )]
    public function quick(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $body = $this->body($request);

        return $this->respond(function () use ($uuid, $user, $body): JsonResponse {
            $project = $this->entered($uuid, $user);
            $added = $this->quickAdd->add($project, $user, $body['kind'] ?? null, $body['text'] ?? null, $body['timezone'] ?? null);
            if (null !== $added->refused) {
                return $this->json(['error' => $added->reason(), 'code' => $added->refused], ProjectException::INVALID);
            }

            return $this->json([
                'success' => true,
                'items' => $this->presenter->items((int) $project->getId(), $added->items, (int) $user->getId()),
                'asTyped' => $added->asTyped,
            ], Response::HTTP_CREATED);
        });
    }

    #[Route('/answer', name: 'answer', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/items/answer',
        summary: 'Answer several proposals of a project\'s board at once, or take such an answer back',
        description: 'A proposal is an item in state proposed, or a change that waits on an item. `accept` adds the item or applies the change, `reject` drops the item or takes the change away, `undo` makes both wait again as before. An item that does not wait any more, changed since the answer, or is not in this project is left as it is and counted in `kept`.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['items', 'answer'],
            properties: [
                new OA\Property(property: 'items', type: 'array', minItems: 1, items: new OA\Items(type: 'string', format: 'uuid')),
                new OA\Property(property: 'answer', type: 'string', enum: ['accept', 'reject', 'undo'], example: 'reject'),
            ]
        )),
        responses: [
            new OA\Response(response: 200, description: 'The items as they are now', content: new OA\JsonContent(
                required: ['success', 'items', 'kept'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'items', type: 'array', description: 'The items the answer changed', items: new OA\Items(ref: '#/components/schemas/ProjectBoardItem')),
                    new OA\Property(property: 'kept', type: 'integer', example: 0, description: 'How many of the items sent were left as they are'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
            new OA\Response(response: 422, description: 'No items, or an unknown answer'),
        ]
    )]
    public function answer(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $body = $this->body($request);

        return $this->respond(function () use ($uuid, $user, $body): JsonResponse {
            $project = $this->entered($uuid, $user);
            $answered = $this->answers->answer($project, (int) $user->getId(), $body);

            return $this->json([
                'success' => true,
                'items' => $this->presenter->items((int) $project->getId(), $answered['items'], (int) $user->getId()),
                'kept' => $answered['kept'],
            ]);
        });
    }

    #[Route('/{itemId}', name: 'get', methods: ['GET'], requirements: ['itemId' => self::ITEM_ID])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/items/{itemId}',
        summary: 'One item of a project\'s board',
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
            new OA\Response(response: 404, description: 'No such project or item, or the board is off'),
        ]
    )]
    public function get(string $uuid, string $itemId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'item' => $this->presenter->item($this->items->get($this->entered($uuid, $user), $itemId, (int) $user->getId()), (int) $user->getId()),
        ]));
    }

    #[Route('/{itemId}', name: 'update', methods: ['PATCH'], requirements: ['itemId' => self::ITEM_ID])]
    #[OA\Patch(
        path: '/api/v1/projects/{uuid}/items/{itemId}',
        summary: 'Change, finish, drop, restore, accept or reject an item',
        description: 'Only the fields sent are changed. `state`: proposed → open (accept) or dropped (reject); open → done or dropped; done → open or dropped; dropped → open. A note is never done. Moving a date moves the tasks that belong to it. The kind cannot be changed.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'itemId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ProjectBoardItemChange')),
        responses: [
            new OA\Response(response: 200, description: 'The changed item', content: new OA\JsonContent(
                required: ['success', 'item'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'item', ref: '#/components/schemas/ProjectBoardItem'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project or item, or the board is off'),
            new OA\Response(response: 422, description: 'A field is not allowed for the kind or invalid, or the state change is not allowed'),
        ]
    )]
    public function update(string $uuid, string $itemId, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $body = $this->body($request);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'item' => $this->presenter->item($this->items->update($this->entered($uuid, $user), $itemId, (int) $user->getId(), $body), (int) $user->getId()),
        ]));
    }

    private function entered(string $uuid, User $user): Project
    {
        return $this->door->enter($uuid, (int) $user->getId());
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
            return $this->json(array_filter(['error' => $e->getMessage(), 'code' => $e->reason], \is_string(...)), $e->getCode());
        }
    }

    /** While projects are for admins only, everyone else gets the 404 of a board that is off. */
    private function deny(?User $user, string $uuid): ?JsonResponse
    {
        if (!$this->access->boardExists()) {
            return $this->unavailable();
        }
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->door->opens($user, ProjectFeature::Board, $uuid) ? null : $this->unavailable();
    }

    private function unavailable(): JsonResponse
    {
        return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
