<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\ChatRun;
use App\Entity\GuestSession;
use App\Service\Chat\GuestSessionService;
use App\Service\Chat\Loop\ChatLoopOff;
use App\Service\Chat\Loop\ChatRunInvalidAnswers;
use App\Service\Chat\Loop\ChatRunNotAsking;
use App\Service\Chat\Loop\ChatRunNotContinuable;
use App\Service\Chat\Loop\GuestChatRuns;
use App\Service\Chat\Loop\GuestTrialUsedUp;
use App\Service\Run\RunNotFound;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * The runs of a guest's chat (PJ84), for the signed-out page.
 *
 * The guest's session id travels in a header, never in the address. A
 * missing, unknown or expired session, a run of another chat and a run
 * that does not exist all answer the same 404: nothing tells a stranger
 * which runs exist. No route answers 401, so a guest is never sent to the
 * sign-in page.
 */
#[Route('/api/v1/guest/runs')]
#[OA\Tag(name: 'Guest')]
final class GuestRunController extends AbstractController
{
    public const HEADER = 'X-Guest-Session';

    private const ID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly GuestSessionService $guests,
        private readonly GuestChatRuns $runs,
    ) {
    }

    #[Route('', name: 'guest_run_list', methods: ['GET'])]
    #[OA\Get(path: '/api/v1/guest/runs', summary: 'The runs of the guest\'s chat, newest first', tags: ['Guest'])]
    #[OA\Parameter(name: 'X-Guest-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890')]
    #[OA\Response(response: 200, description: 'The runs; empty while the guest has no chat', content: new OA\JsonContent(
        required: ['runs'],
        properties: [new OA\Property(property: 'runs', type: 'array', items: new OA\Items(ref: new Model(type: ChatRun::class)))],
        type: 'object'
    ))]
    #[OA\Response(response: 404, description: 'No such guest session')]
    public function list(Request $request): JsonResponse
    {
        return $this->answer($request, fn (GuestSession $session): array => ['runs' => $this->runs->ofChat($session)]);
    }

    #[Route('/{id}', name: 'guest_run_show', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/guest/runs/{id}', summary: 'Where a run of the guest\'s chat stands', tags: ['Guest'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Guest-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890')]
    #[OA\Response(response: 200, description: 'The run', content: new OA\JsonContent(ref: new Model(type: ChatRun::class)))]
    #[OA\Response(response: 404, description: 'No such run of the guest\'s chat')]
    public function show(string $id, Request $request): JsonResponse
    {
        return $this->answer($request, fn (GuestSession $session): array => $this->runs->show($id, $session));
    }

    #[Route('/{id}/events', name: 'guest_run_events', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/guest/runs/{id}/events', summary: 'The events of a run of the guest\'s chat after a cursor', tags: ['Guest'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Guest-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890')]
    #[OA\Parameter(name: 'after', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 0, default: 0), example: 12)]
    #[OA\Response(response: 200, description: 'The status and the events after the cursor, oldest first', content: new OA\JsonContent(
        required: ['status', 'events'],
        properties: [
            new OA\Property(property: 'status', type: 'string', enum: ['queued', 'running', 'waiting_for_you', 'completed', 'stopped', 'budget_used', 'interrupted', 'failed'], example: 'running'),
            new OA\Property(property: 'events', type: 'array', items: new OA\Items(
                required: ['seq', 'event', 'data'],
                properties: [
                    new OA\Property(property: 'seq', type: 'integer', example: 13),
                    new OA\Property(property: 'event', type: 'string', enum: ['run.started', 'step', 'text.delta', 'tool.call', 'tool.result', 'plan.updated', 'run.waiting', 'run.resumed', 'run.ended', 'run.checked', 'run.circling', 'run.wrap_up', 'notes.compacted', 'thought', 'said'], example: 'tool.call'),
                    new OA\Property(property: 'data', type: 'object', additionalProperties: true, example: ['tool' => 'web_search']),
                ],
                type: 'object'
            )),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 404, description: 'No such run of the guest\'s chat')]
    public function events(string $id, Request $request): JsonResponse
    {
        $after = $request->query->getInt('after');

        return $this->answer($request, fn (GuestSession $session): array => $this->runs->events($id, $session, $after));
    }

    #[Route('/{id}/steps', name: 'guest_run_steps', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/guest/runs/{id}/steps', summary: 'The steps a run of the guest\'s chat keeps', tags: ['Guest'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Guest-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890')]
    #[OA\Response(response: 200, description: 'The status and the kept steps', content: new OA\JsonContent(
        required: ['status', 'steps'],
        properties: [
            new OA\Property(property: 'status', type: 'string', enum: ['queued', 'running', 'waiting_for_you', 'completed', 'stopped', 'budget_used', 'interrupted', 'failed'], example: 'completed'),
            new OA\Property(property: 'steps', type: 'array', items: new OA\Items(
                required: ['seq', 'event', 'data', 'at'],
                properties: [
                    new OA\Property(property: 'seq', type: 'integer', example: 13),
                    new OA\Property(property: 'event', type: 'string', enum: ['thought', 'said', 'tool.result', 'plan.updated', 'notes.compacted', 'run.waiting', 'run.resumed', 'run.wrap_up', 'run.circling', 'run.ended'], example: 'tool.result'),
                    new OA\Property(property: 'data', type: 'object', additionalProperties: true, example: ['tool' => 'web_search', 'id' => 'call_1']),
                    new OA\Property(property: 'at', type: 'integer', format: 'int64', description: 'When the step happened, in Unix milliseconds', example: 1765270812345),
                ],
                type: 'object'
            )),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 404, description: 'No such run of the guest\'s chat')]
    public function steps(string $id, Request $request): JsonResponse
    {
        return $this->answer($request, fn (GuestSession $session): array => $this->runs->steps($id, $session));
    }

    #[Route('/{id}/stop', name: 'guest_run_stop', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/guest/runs/{id}/stop', summary: 'Stop a run of the guest\'s chat; what it wrote so far stays', tags: ['Guest'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Guest-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890')]
    #[OA\Response(response: 200, description: 'Whether the run was asked to stop', content: new OA\JsonContent(
        required: ['status', 'stopping'],
        properties: [
            new OA\Property(property: 'status', type: 'string', example: 'running'),
            new OA\Property(property: 'stopping', type: 'boolean', example: true),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 404, description: 'No such run of the guest\'s chat')]
    public function stop(string $id, Request $request): JsonResponse
    {
        return $this->answer($request, fn (GuestSession $session): array => $this->runs->stop($id, $session));
    }

    #[Route('/{id}/answer', name: 'guest_run_answer', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/guest/runs/{id}/answer', summary: 'Answer the questions a run of the guest\'s chat asked', description: 'Same body as POST /api/v1/runs/{id}/answer.', tags: ['Guest'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Guest-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['answers'],
        properties: [new OA\Property(property: 'answers', type: 'array', items: new OA\Items(
            required: ['id'],
            properties: [
                new OA\Property(property: 'id', type: 'string', example: 'budget'),
                new OA\Property(property: 'option', type: 'integer', nullable: true, example: 1),
                new OA\Property(property: 'options', type: 'array', items: new OA\Items(type: 'integer'), example: [0, 2]),
                new OA\Property(property: 'text', type: 'string', nullable: true, example: '78 cm'),
                new OA\Property(property: 'skipped', type: 'boolean', example: false),
            ],
            type: 'object'
        ))],
        type: 'object'
    ))]
    #[OA\Response(response: 200, description: 'The run, working again', content: new OA\JsonContent(ref: new Model(type: ChatRun::class)))]
    #[OA\Response(response: 400, description: 'The answers do not fit the questions', content: new OA\JsonContent(required: ['error'], properties: [new OA\Property(property: 'error', type: 'string', example: 'answers must hold one entry per question.')], type: 'object'))]
    #[OA\Response(response: 404, description: 'No such run of the guest\'s chat')]
    #[OA\Response(response: 409, description: 'The run asks nothing', content: new OA\JsonContent(required: ['error'], properties: [new OA\Property(property: 'error', type: 'string', example: 'This question was answered already or is no longer open.')], type: 'object'))]
    public function reply(string $id, Request $request): JsonResponse
    {
        $answers = $request->getPayload()->all()['answers'] ?? null;
        try {
            return $this->answer($request, fn (GuestSession $session): array => $this->runs->answer($id, $session, $answers));
        } catch (ChatRunInvalidAnswers $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (ChatRunNotAsking $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    #[Route('/{id}/continue', name: 'guest_run_continue', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/guest/runs/{id}/continue', summary: 'Keep going: a run of the guest\'s chat goes on where it stopped', description: 'Costs the guest one of the trial\'s messages, like a new message.', tags: ['Guest'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Guest-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: 'a1b2c3d4-e5f6-4890-abcd-ef1234567890')]
    #[OA\Response(response: 201, description: 'The run that goes on', content: new OA\JsonContent(ref: new Model(type: ChatRun::class)))]
    #[OA\Response(response: 404, description: 'No such run of the guest\'s chat')]
    #[OA\Response(response: 409, description: 'The run cannot go on', content: new OA\JsonContent(required: ['error'], properties: [new OA\Property(property: 'error', type: 'string', example: 'This answer cannot be continued any more. Send a new message instead.')], type: 'object'))]
    #[OA\Response(response: 429, description: 'The trial\'s messages are used up', content: new OA\JsonContent(required: ['error', 'code'], properties: [
        new OA\Property(property: 'error', type: 'string', example: 'Your free messages are used up. Sign up to keep going.'),
        new OA\Property(property: 'code', type: 'string', enum: [GuestTrialUsedUp::CODE], example: GuestTrialUsedUp::CODE),
    ], type: 'object'))]
    public function continue(string $id, Request $request): JsonResponse
    {
        try {
            $response = $this->answer($request, fn (GuestSession $session): array => $this->runs->continue($id, $session));
        } catch (GuestTrialUsedUp $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => GuestTrialUsedUp::CODE], Response::HTTP_TOO_MANY_REQUESTS);
        } catch (ChatRunNotContinuable|ChatLoopOff $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return Response::HTTP_OK === $response->getStatusCode() ? $response->setStatusCode(Response::HTTP_CREATED) : $response;
    }

    /**
     * @param \Closure(GuestSession): array<string, mixed> $read
     */
    private function answer(Request $request, \Closure $read): JsonResponse
    {
        $id = $request->headers->get(self::HEADER);
        $session = \is_string($id) && Uuid::isValid($id) ? $this->guests->getSession($id) : null;
        try {
            // A session that ran out is no session: nothing of its chat is read any more.
            if (null === $session || $session->isExpired()) {
                throw new RunNotFound('');
            }

            return $this->json($read($session));
        } catch (RunNotFound) {
            return $this->json(['error' => 'Run not found'], Response::HTTP_NOT_FOUND);
        }
    }
}
