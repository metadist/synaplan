<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Model\AccountLanguage;
use App\Module\Chat\ProjectsModule;
use App\Service\Project\Board\ProjectBoardChanges;
use App\Service\Project\Board\ProjectBoardFileCatchUp;
use App\Service\Project\Board\ProjectBoardUndo;
use App\Service\Project\Board\ProjectBoardUsage;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use App\Service\Project\Status\ProjectStatusRefresh;
use App\Service\Project\Status\ProjectStatusView;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * What the AI wrote on a project's board after an answer, and the way
 * back: HTTP only, the rules live in `App\Service\Project\Board`. Every
 * route answers 404 `feature_not_configured` while the board is off for
 * the person.
 */
#[Route('/api/v1/projects/{uuid}', name: 'api_projects_board_', requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
#[OA\Tag(name: 'Projects')]
final class ProjectBoardController extends AbstractController
{
    public function __construct(
        private readonly ProjectDoor $door,
        private readonly ProjectBoardChanges $changes,
        private readonly ProjectBoardUndo $undo,
        private readonly ProjectStatusView $status,
        private readonly ProjectStatusRefresh $refresh,
        private readonly ProjectBoardFileCatchUp $files,
        private readonly ProjectBoardUsage $usage,
        private readonly ProjectsAccess $access,
    ) {
    }

    #[Route('/board', name: 'board', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/board',
        summary: 'The written status of a project\'s board and how far its tasks are',
        description: 'For the top of the Overview. `statusText` is written by a model after the board changed and holds markers the page renders: `[[item:{uuid}|words]]` for words that name an item, `[[since:YYYY-MM-DD]]` for a day something waits since, `[[on:YYYY-MM-DD]]` for a day and `[[on:YYYY-MM-DDTHH:MM:SSZ]]` for a moment. It starts with `[[lang:xx]]`, the language it is written in: the page puts the time words into that language. It is null until the first status is written and while nothing is open.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The status and the task counts', content: new OA\JsonContent(
                required: ['success', 'statusText', 'statusAt', 'done', 'total'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'statusText', type: 'string', nullable: true, example: '[[lang:en]]The [[item:0b0f6f0e-6c1d-4a59-9d0f-3f1f5f0a7a11|notary date]] is next, [[on:2026-11-30T09:00:00Z]].'),
                    new OA\Property(property: 'statusAt', type: 'string', format: 'date-time', nullable: true, example: '2026-11-26T14:05:00+00:00', description: 'When the status was written'),
                    new OA\Property(property: 'done', type: 'integer', example: 4, description: 'Tasks that are done'),
                    new OA\Property(property: 'total', type: 'integer', example: 11, description: 'Tasks that are open or done'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
        ]
    )]
    public function board(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            ...$this->status->of($this->door->enter($uuid, (int) $user->getId()), (int) $user->getId()),
        ]));
    }

    #[Route('/board/opened', name: 'opened', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/board/opened',
        summary: 'Count that the board of a project came on screen',
        description: 'Adds one to the count of this project and day (UTC). Neither the person nor any content is stored. The page calls it once per visit and day; administrators read the sums under Admin, Usage.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Counted', content: new OA\JsonContent(
                required: ['success'],
                properties: [new OA\Property(property: 'success', type: 'boolean', example: true)]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
        ]
    )]
    public function opened(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(function () use ($uuid, $user): JsonResponse {
            $this->usage->opened($this->door->enter($uuid, (int) $user->getId()));

            return $this->json(['success' => true]);
        });
    }

    #[Route('/board/refresh', name: 'refresh', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/board/refresh',
        summary: 'Ask for the status of a project\'s board to be written anew',
        description: 'For a page that opens a project and finds its status of an earlier day, or none although something is open, or whose language is not the one the status is written in. The status is written in the background and announced on the user channel (`project.status`); the model call is counted to the signed-in person. Nothing is queued while the status is younger than five minutes and in the language of the page, while a change of the last minute still waits for its own status, when no task or date is open, or when it was asked for within the last five minutes (within the last minute for another language).',
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'language', type: 'string', enum: AccountLanguage::SUPPORTED, example: 'de', description: 'The language of the page: the status is written in it. Without it the status keeps its language.'),
            ]
        )),
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'Whether a new status is under way', content: new OA\JsonContent(
                required: ['success', 'queued'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'queued', type: 'boolean', example: true, description: 'False when nothing was asked for'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
        ]
    )]
    public function refresh(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'queued' => $this->refresh->ask(
                $this->door->enter($uuid, (int) $user->getId()),
                (int) $user->getId(),
                AccountLanguage::normalize($request->getPayload()->all()['language'] ?? null),
            ),
        ]));
    }

    #[Route('/board/files', name: 'files', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/board/files',
        summary: 'Have the board read the files of the project it has not read yet',
        description: 'For a page that opens a project: files from before the board was on are read too. Every indexed file the board has not read is queued once; what it says is only ever proposed. Asked again it queues nothing twice, but a file whose obstacle is gone does not wait any longer. The answer says how many files are still open and what they wait for.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The files that are not read to their end', content: new OA\JsonContent(
                required: ['success', 'reading', 'waiting', 'waitsFor'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'reading', type: 'integer', example: 3, description: 'Files that are being read or whose turn comes'),
                    new OA\Property(property: 'waiting', type: 'integer', example: 1, description: 'Files that cannot be read right now; they go on by themselves'),
                    new OA\Property(property: 'waitsFor', type: 'string', nullable: true, enum: ['budget', 'full', 'model'], example: 'budget', description: 'Why files wait: the usage limit is reached, the project holds as many items as it may, or the model gives no answer. Null when none waits.'),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
        ]
    )]
    public function files(string $uuid, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            ...$this->files->opened($this->door->enter($uuid, (int) $user->getId()), (int) $user->getId()),
        ]));
    }

    #[Route('/changes', name: 'changes', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/changes',
        summary: 'What the AI wrote on the board after the given answers',
        description: 'For the line under an answer: the items added, changed or proposed from the signed-in person\'s message before it. Answers that wrote nothing are left out.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'messageIds', in: 'query', required: true, description: 'Ids of answers, comma-separated, at most 100', schema: new OA\Schema(type: 'string', example: '4711,4713')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The changes per answer', content: new OA\JsonContent(
                required: ['success', 'answers'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'answers', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectBoardAnswerChanges')),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
        ]
    )]
    public function changes(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $ids = [];
        foreach (explode(',', (string) $request->query->get('messageIds', '')) as $id) {
            if (ctype_digit($id) && \strlen($id) < 19 && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return $this->respond(fn (): JsonResponse => $this->json([
            'success' => true,
            'answers' => $this->changes->ofAnswers($this->door->enter($uuid, (int) $user->getId()), (int) $user->getId(), array_values(array_unique($ids))),
        ]));
    }

    #[Route('/undo', name: 'undo', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/undo',
        summary: 'Take back what the AI wrote on the board after one answer',
        description: 'An item that answer added is dropped, an item it changed gets its fields back, a change it proposed is taken away. An item that was changed since stays as it is and is counted in `kept`. A second call changes nothing.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['messageId'],
            properties: [new OA\Property(property: 'messageId', type: 'integer', example: 4711, description: 'The answer whose changes are taken back')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'What was put back', content: new OA\JsonContent(
                required: ['success', 'restored', 'kept', 'answers'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'restored', type: 'integer', example: 2, description: 'Items put back'),
                    new OA\Property(property: 'kept', type: 'integer', example: 0, description: 'Items left as they are because they were changed since'),
                    new OA\Property(property: 'answers', type: 'array', description: 'The answer\'s changes as they stand now', items: new OA\Items(ref: '#/components/schemas/ProjectBoardAnswerChanges')),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the board is off (feature_not_configured)'),
            new OA\Response(response: 422, description: 'messageId is missing or not a positive integer'),
        ]
    )]
    public function undo(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null !== $denied = $this->deny($user, $uuid)) {
            return $denied;
        }
        \assert($user instanceof User);
        $body = json_decode($request->getContent(), true);
        $messageId = \is_array($body) ? ($body['messageId'] ?? null) : null;

        return $this->respond(function () use ($uuid, $user, $messageId): JsonResponse {
            $project = $this->door->enter($uuid, (int) $user->getId());
            if (!\is_int($messageId) || $messageId < 1) {
                throw ProjectException::invalid('messageId must be a positive integer');
            }
            $result = $this->undo->ofAnswer($project, (int) $user->getId(), $messageId);

            return $this->json(['success' => true, ...$result, 'answers' => $this->changes->ofAnswers($project, (int) $user->getId(), [$messageId])]);
        });
    }

    /**
     * @param callable(): JsonResponse $action
     */
    private function respond(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (ProjectException $e) {
            return $this->json(['error' => $e->getMessage()], $e->getCode());
        }
    }

    /** While the board is for admins only, everyone else gets the 404 of a board that is off. */
    private function deny(?User $user, string $uuid): ?JsonResponse
    {
        if (!$this->access->boardExists()) {
            return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
        }
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->door->opens($user, ProjectFeature::Board, $uuid) ? null : $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
