<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\IncognitoChatRun;
use App\Entity\User;
use App\Service\Chat\Incognito\IncognitoSecret;
use App\Service\Chat\Loop\ChatLoopOff;
use App\Service\Chat\Loop\ChatRunInvalidAnswers;
use App\Service\Chat\Loop\ChatRunNotAsking;
use App\Service\Chat\Loop\ChatRunNotContinuable;
use App\Service\Chat\Loop\IncognitoChatRuns;
use App\Service\Chat\Loop\IncognitoSessionKeeper;
use App\Service\Run\RunNotFound;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The incognito session of a tab and its runs. Every call names the session
 * by its secret in the `X-Incognito-Session` header, which only the tab
 * holds; the server keeps no more than its hash, and only in Redis.
 */
#[Route('/api/v1/incognito')]
#[OA\Tag(name: 'Chat')]
final class IncognitoController extends AbstractController
{
    private const ID = '[0-9A-HJKMNP-TV-Z]{26}';

    /** The most file ids one sign of life names; a tab makes far fewer between two. */
    private const MAX_CLAIMED_FILES = 200;

    public function __construct(
        private readonly IncognitoChatRuns $runs,
        private readonly IncognitoSessionKeeper $keeper,
    ) {
    }

    #[Route('/session', name: 'incognito_session_touch', methods: ['POST'])]
    #[OA\Post(path: '/api/v1/incognito/session', summary: 'A sign of life of an incognito tab', description: 'Opens the session or keeps it, its runs and its files alive for 30 more minutes.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'X-Incognito-Session', in: 'header', required: true, description: 'The tab\'s session secret: 43 characters of base64url', schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))]
    #[OA\RequestBody(required: false, content: new OA\JsonContent(
        properties: [
            new OA\Property(property: 'files', type: 'array', items: new OA\Items(type: 'integer'), example: [42], description: 'Files the tab made in the session outside a run; only the caller\'s own short-lived files join it'),
            new OA\Property(property: 'resume', type: 'boolean', example: false, description: 'The tab comes back after a reload: 404 when its session has ended, instead of opening it again, and 200 with its runs while it lives'),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 200, description: 'A tab that came back (resume): the session lives on, with the runs it holds, so the tab finds a run it had not heard of before the reload', content: new OA\JsonContent(
        required: ['runs'],
        properties: [
            new OA\Property(property: 'runs', type: 'array', items: new OA\Items(type: 'string'), example: ['01J9Z3Q4W5E6R7T8Y9U0I1O2P3']),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 204, description: 'The session lives on')]
    #[OA\Response(response: 400, description: 'No valid session secret')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'The session belongs to another account, or ended before the tab came back')]
    public function touch(Request $request, #[CurrentUser] ?User $user): Response
    {
        if (!$user instanceof User) {
            return $this->unauthorized();
        }
        $session = IncognitoSecret::fromHeader($request->headers->get(IncognitoSecret::HEADER));
        if (null === $session) {
            return $this->json(['error' => 'Incognito session required'], Response::HTTP_BAD_REQUEST);
        }

        $body = json_decode($request->getContent(), true);
        $resume = \is_array($body) && true === ($body['resume'] ?? false);

        if (!$this->keeper->touch((int) $user->getId(), $session->hash, $this->claimedFiles($body), $resume)) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }

        return $resume
            ? $this->json(['runs' => $this->keeper->runIds($session->hash)])
            : new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/session/leave', name: 'incognito_session_leave', methods: ['POST'])]
    #[OA\Post(path: '/api/v1/incognito/session/leave', summary: 'The incognito tab leaves', description: 'Deletes the session with its runs and files: at once, or after 60 seconds for a closing tab, which a reload of the same tab calls back. A closing tab sends the secret in the body, since a request sent while the page unloads cannot carry the header.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'X-Incognito-Session', in: 'header', required: false, description: 'The tab\'s session secret, unless the body has it', schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))]
    #[OA\RequestBody(required: false, content: new OA\JsonContent(
        properties: [
            new OA\Property(property: 'now', type: 'boolean', example: true, description: 'Delete at once; false waits for a reload'),
            new OA\Property(property: 'session', type: 'string', pattern: '^[A-Za-z0-9_-]{43}$', description: 'The session secret, for a closing tab'),
            new OA\Property(property: 'files', type: 'array', items: new OA\Items(type: 'integer'), example: [42], description: 'Files the tab made since its last sign of life; the caller\'s own short-lived files are deleted with the session'),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 204, description: 'Deleted, or the delete is queued')]
    #[OA\Response(response: 400, description: 'No valid session secret')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    public function leave(Request $request, #[CurrentUser] ?User $user): Response
    {
        if (!$user instanceof User) {
            return $this->unauthorized();
        }
        $body = json_decode($request->getContent(), true);
        $body = \is_array($body) ? $body : [];
        $session = IncognitoSecret::fromHeader($request->headers->get(IncognitoSecret::HEADER)) ?? IncognitoSecret::fromHeader($body['session'] ?? null);
        if (null === $session) {
            return $this->json(['error' => 'Incognito session required'], Response::HTTP_BAD_REQUEST);
        }
        $this->keeper->leave((int) $user->getId(), $session->hash, true === ($body['now'] ?? false), $this->claimedFiles($body));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/runs/{id}', name: 'incognito_run_show', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/incognito/runs/{id}', summary: 'Where a run of the incognito session stands, with its answer once it ended', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Incognito-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))]
    #[OA\Response(response: 200, description: 'The run', content: new OA\JsonContent(ref: new Model(type: IncognitoChatRun::class)))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of this session')]
    public function show(string $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($user, $request, fn (int $callerId, string $session): array => $this->runs->show($id, $callerId, $session));
    }

    #[Route('/runs/{id}/events', name: 'incognito_run_events', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/incognito/runs/{id}/events', summary: 'The events of a run of the incognito session after a cursor', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Incognito-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))]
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
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of this session')]
    public function events(string $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $after = $request->query->getInt('after');

        return $this->answer($user, $request, fn (int $callerId, string $session): array => $this->runs->events($id, $callerId, $session, $after));
    }

    #[Route('/runs/{id}/stop', name: 'incognito_run_stop', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/incognito/runs/{id}/stop', summary: 'Ask a run of the incognito session to stop', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Incognito-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))]
    #[OA\Response(response: 200, description: 'The status when asked, and whether a stop was requested', content: new OA\JsonContent(
        required: ['status', 'stopping'],
        properties: [
            new OA\Property(property: 'status', type: 'string', example: 'running'),
            new OA\Property(property: 'stopping', type: 'boolean', example: true),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of this session')]
    public function stop(string $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($user, $request, fn (int $callerId, string $session): array => $this->runs->stop($id, $callerId, $session));
    }

    #[Route('/runs/{id}/answer', name: 'incognito_run_answer', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/incognito/runs/{id}/answer', summary: 'Answer the questions a run of the incognito session asked', description: 'The same answers as for a stored chat run.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Incognito-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))]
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
    #[OA\Response(response: 200, description: 'The run, working again', content: new OA\JsonContent(ref: new Model(type: IncognitoChatRun::class)))]
    #[OA\Response(response: 400, description: 'The answers do not fit the questions', content: new OA\JsonContent(required: ['error'], properties: [new OA\Property(property: 'error', type: 'string', example: 'answers must hold one entry per question.')], type: 'object'))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of this session')]
    #[OA\Response(response: 409, description: 'The run asks nothing', content: new OA\JsonContent(required: ['error'], properties: [new OA\Property(property: 'error', type: 'string', example: 'This question was answered already or is no longer open.')], type: 'object'))]
    public function reply(string $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $answers = $request->getPayload()->all()['answers'] ?? null;
        try {
            return $this->answer($user, $request, function (int $callerId, string $session) use ($id, $answers): array {
                $this->runs->answer($id, $callerId, $session, $answers);

                return $this->runs->show($id, $callerId, $session);
            });
        } catch (ChatRunInvalidAnswers $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (ChatRunNotAsking $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    #[Route('/runs/{id}/continue', name: 'incognito_run_continue', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/incognito/runs/{id}/continue', summary: '"Keep going" for a run of the incognito session', description: 'A new run of the same session goes on where this one stopped. Only the latest run of the session, and only once.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'X-Incognito-Session', in: 'header', required: true, schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))]
    #[OA\Response(response: 201, description: 'The run that goes on', content: new OA\JsonContent(ref: new Model(type: IncognitoChatRun::class)))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of this session')]
    #[OA\Response(response: 409, description: 'This run cannot go on', content: new OA\JsonContent(required: ['error'], properties: [new OA\Property(property: 'error', type: 'string', example: 'This run cannot go on.')], type: 'object'))]
    public function continue(string $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        try {
            $response = $this->answer($user, $request, fn (int $callerId, string $session): array => $this->runs->show($this->runs->continue($id, $callerId, $session), $callerId, $session));
        } catch (ChatRunNotContinuable|ChatLoopOff $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return Response::HTTP_OK === $response->getStatusCode() ? $response->setStatusCode(Response::HTTP_CREATED) : $response;
    }

    /**
     * @param \Closure(int, string): array<string, mixed> $read
     */
    private function answer(?User $user, Request $request, \Closure $read): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->unauthorized();
        }
        // A request without a valid secret names no session: the same "not found" as a stranger.
        $session = IncognitoSecret::fromHeader($request->headers->get(IncognitoSecret::HEADER));
        try {
            if (null === $session) {
                throw new RunNotFound('');
            }

            return $this->json($read((int) $user->getId(), $session->hash));
        } catch (RunNotFound) {
            return $this->json(['error' => 'Run not found'], Response::HTTP_NOT_FOUND);
        }
    }

    /** @return list<int> */
    private function claimedFiles(mixed $body): array
    {
        $files = \is_array($body) && \is_array($body['files'] ?? null) ? $body['files'] : [];
        $ids = [];
        foreach (\array_slice($files, 0, self::MAX_CLAIMED_FILES) as $id) {
            if (\is_int($id) && $id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function unauthorized(): JsonResponse
    {
        return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
    }
}
