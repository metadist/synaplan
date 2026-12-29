<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\ChatRun;
use App\Entity\User;
use App\Service\Chat\Loop\ChatLoopOff;
use App\Service\Chat\Loop\ChatRunAsking;
use App\Service\Chat\Loop\ChatRunContinuation;
use App\Service\Chat\Loop\ChatRunInvalidAnswers;
use App\Service\Chat\Loop\ChatRunNotAsking;
use App\Service\Chat\Loop\ChatRunNotContinuable;
use App\Service\Chat\Loop\ChatRunView;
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
 * A chat run by its id: where it stands, its events, the steps it keeps, Stop,
 * "Keep going", and which chats work or wait. Only the person who started a
 * run gets it.
 */
#[Route('/api/v1/runs')]
#[OA\Tag(name: 'Chat')]
final class ChatRunController extends AbstractController
{
    private const ID = '[0-9A-HJKMNP-TV-Z]{26}';

    public function __construct(
        private readonly ChatRunView $view,
        private readonly ChatRunContinuation $continuation,
        private readonly ChatRunAsking $asking,
    ) {
    }

    #[Route('', name: 'chat_run_list', methods: ['GET'])]
    #[OA\Get(path: '/api/v1/runs', summary: 'The chat runs the caller started in one chat, newest first', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'chatId', in: 'query', required: true, schema: new OA\Schema(type: 'integer', minimum: 1), example: 42)]
    #[OA\Response(response: 200, description: 'The runs', content: new OA\JsonContent(
        required: ['runs'],
        properties: [new OA\Property(property: 'runs', type: 'array', items: new OA\Items(ref: new Model(type: ChatRun::class)))],
        type: 'object'
    ))]
    #[OA\Response(response: 400, description: 'chatId is missing')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    public function list(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->unauthorized();
        }
        $chatId = $request->query->getInt('chatId');
        if ($chatId < 1) {
            return $this->json(['error' => 'chatId is required'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['runs' => $this->view->ofChat($chatId, (int) $user->getId())]);
    }

    #[Route('', name: 'chat_run_continue', methods: ['POST'])]
    #[OA\Post(path: '/api/v1/runs', summary: 'Keep going: start a run that goes on where an ended one stopped', description: 'The new run starts from the notes, the plan and the transcript of the ended run, writes into the same chat message below what is already there, and is paid from the monthly budget like any other run. Only a run that was stopped, was interrupted or gave up can go on, once, and only while its answer is still the last one in the chat.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['continueFrom'],
        properties: [new OA\Property(property: 'continueFrom', type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$', example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', description: 'The id of the ended run')],
        type: 'object'
    ))]
    #[OA\Response(response: 201, description: 'The run that goes on', content: new OA\JsonContent(ref: new Model(type: ChatRun::class)))]
    #[OA\Response(response: 400, description: 'continueFrom is missing or not a run id')]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of the caller')]
    #[OA\Response(response: 409, description: 'The run cannot go on: it still works, ended with an answer or on the budget, was continued already, is too old, or the chat moved on', content: new OA\JsonContent(
        required: ['error'],
        properties: [new OA\Property(property: 'error', type: 'string', example: 'This answer cannot be continued any more. Send a new message instead.')],
        type: 'object'
    ))]
    public function continue(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->unauthorized();
        }
        $from = $request->getPayload()->get('continueFrom');
        if (!\is_string($from) || 1 !== preg_match('/^'.self::ID.'$/D', $from)) {
            return $this->json(['error' => 'continueFrom is required'], Response::HTTP_BAD_REQUEST);
        }
        $callerId = (int) $user->getId();
        try {
            return $this->json($this->view->show($this->continuation->open($from, $callerId), $callerId), Response::HTTP_CREATED);
        } catch (RunNotFound) {
            return $this->json(['error' => 'Run not found'], Response::HTTP_NOT_FOUND);
        } catch (ChatRunNotContinuable|ChatLoopOff $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    #[Route('/active', name: 'chat_run_active', methods: ['GET'])]
    #[OA\Get(path: '/api/v1/runs/active', summary: 'The chats in which a run of the caller works or waits for them', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Response(response: 200, description: 'Chat ids', content: new OA\JsonContent(
        required: ['working', 'needsYou'],
        properties: [
            new OA\Property(property: 'working', type: 'array', items: new OA\Items(type: 'integer'), example: [42]),
            new OA\Property(property: 'needsYou', type: 'array', items: new OA\Items(type: 'integer'), example: [57]),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    public function active(#[CurrentUser] ?User $user): JsonResponse
    {
        return $user instanceof User ? $this->json($this->view->marks((int) $user->getId())) : $this->unauthorized();
    }

    #[Route('/{id}', name: 'chat_run_show', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/runs/{id}', summary: 'Where a chat run stands', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Response(response: 200, description: 'The run', content: new OA\JsonContent(ref: new Model(type: ChatRun::class)))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of the caller')]
    public function show(string $id, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($user, fn (int $callerId): array => $this->view->show($id, $callerId));
    }

    #[Route('/{id}/events', name: 'chat_run_events', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/runs/{id}/events', summary: 'The events of a chat run after a cursor', description: 'Events are kept for 48 hours after a run ends; later the list is empty and the status still answers.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Parameter(name: 'after', in: 'query', required: false, description: 'The seq of the last event already read', schema: new OA\Schema(type: 'integer', minimum: 0, default: 0), example: 12)]
    #[OA\Response(response: 200, description: 'The status and the events after the cursor, oldest first', content: new OA\JsonContent(
        required: ['status', 'events'],
        properties: [
            new OA\Property(property: 'status', type: 'string', enum: ['queued', 'running', 'waiting_for_you', 'completed', 'stopped', 'budget_used', 'interrupted', 'failed'], example: 'running'),
            new OA\Property(property: 'events', type: 'array', items: new OA\Items(
                required: ['seq', 'event', 'data'],
                properties: [
                    new OA\Property(property: 'seq', type: 'integer', example: 13),
                    new OA\Property(property: 'event', type: 'string', enum: ['run.started', 'step', 'text.delta', 'tool.call', 'tool.result', 'plan.updated', 'run.waiting', 'run.resumed', 'run.ended', 'run.checked', 'run.circling', 'run.wrap_up', 'notes.compacted', 'thought', 'said'], example: 'tool.call'),
                    new OA\Property(property: 'data', type: 'object', additionalProperties: true, example: ['tool' => 'knowledge_search']),
                ],
                type: 'object'
            )),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of the caller')]
    public function events(string $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $after = $request->query->getInt('after');

        return $this->answer($user, fn (int $callerId): array => $this->view->events($id, $callerId, $after));
    }

    #[Route('/{id}/steps', name: 'chat_run_steps', requirements: ['id' => self::ID], methods: ['GET'])]
    #[OA\Get(path: '/api/v1/runs/{id}/steps', summary: 'The steps a chat run keeps in the chat', description: 'What the run thought, said and called, oldest first. Unlike the events, the steps stay after the run ended. Arguments and results are cut to a fixed length and carry no credentials. A call its person declined has an empty result; `note` holds what they wrote about it.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Response(response: 200, description: 'The status and the kept steps', content: new OA\JsonContent(
        required: ['status', 'steps'],
        properties: [
            new OA\Property(property: 'status', type: 'string', enum: ['queued', 'running', 'waiting_for_you', 'completed', 'stopped', 'budget_used', 'interrupted', 'failed'], example: 'completed'),
            new OA\Property(property: 'steps', type: 'array', items: new OA\Items(
                required: ['seq', 'event', 'data', 'at'],
                properties: [
                    new OA\Property(property: 'seq', type: 'integer', example: 13),
                    new OA\Property(property: 'event', type: 'string', enum: ['thought', 'said', 'tool.result', 'plan.updated', 'notes.compacted', 'run.waiting', 'run.resumed', 'run.wrap_up', 'run.circling', 'run.ended'], example: 'tool.result'),
                    new OA\Property(property: 'data', type: 'object', additionalProperties: true, example: ['tool' => 'web_search', 'id' => 'call_1', 'chars' => 5120, 'failed' => false, 'declined' => false, 'ms' => 840, 'args' => "{\n    \"query\": \"release notes\"\n}", 'result' => '1. Release notes …', 'truncated' => true]),
                    new OA\Property(property: 'at', type: 'integer', format: 'int64', description: 'When the step happened, in Unix milliseconds', example: 1765270812345),
                ],
                type: 'object'
            )),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of the caller')]
    public function steps(string $id, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($user, fn (int $callerId): array => $this->view->steps($id, $callerId));
    }

    #[Route('/{id}/answer', name: 'chat_run_answer', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/runs/{id}/answer', summary: 'Answer the questions a chat run asked', description: 'The run waits until its person answers; there is no deadline. One entry per question: the index of one of its options, the indexes of several where the question takes several, a typed text where the question takes one, or skipped to leave it to the run. A question without an entry counts as skipped. Only the person who started the run may answer, once; the run then goes on.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['answers'],
        properties: [new OA\Property(property: 'answers', type: 'array', items: new OA\Items(
            required: ['id'],
            properties: [
                new OA\Property(property: 'id', type: 'string', example: 'budget', description: 'The id of the question'),
                new OA\Property(property: 'option', type: 'integer', nullable: true, example: 1, description: 'Index of the chosen option'),
                new OA\Property(property: 'options', type: 'array', items: new OA\Items(type: 'integer'), example: [0, 2], description: 'Indexes of the ticked options, for a question that takes several'),
                new OA\Property(property: 'text', type: 'string', nullable: true, example: '78 cm', description: 'A typed answer; it wins over option, and stands beside options'),
                new OA\Property(property: 'skipped', type: 'boolean', example: false, description: 'Leave this question to the run'),
            ],
            type: 'object'
        ))],
        type: 'object'
    ))]
    #[OA\Response(response: 200, description: 'The run, working again', content: new OA\JsonContent(ref: new Model(type: ChatRun::class)))]
    #[OA\Response(response: 400, description: 'The answers do not fit the questions', content: new OA\JsonContent(
        required: ['error'],
        properties: [new OA\Property(property: 'error', type: 'string', example: 'answers must hold one entry per question: an option of that question, a text where it allows one, or skipped.')],
        type: 'object'
    ))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of the caller')]
    #[OA\Response(response: 409, description: 'The run asks nothing: it works, ended, waits for an approval, or was answered already', content: new OA\JsonContent(
        required: ['error'],
        properties: [new OA\Property(property: 'error', type: 'string', example: 'This question was answered already or is no longer open.')],
        type: 'object'
    ))]
    public function reply(string $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->unauthorized();
        }
        $callerId = (int) $user->getId();
        try {
            $this->asking->answer($id, $callerId, $request->getPayload()->all()['answers'] ?? null);

            return $this->json($this->view->show($id, $callerId));
        } catch (RunNotFound) {
            return $this->json(['error' => 'Run not found'], Response::HTTP_NOT_FOUND);
        } catch (ChatRunInvalidAnswers $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (ChatRunNotAsking $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    #[Route('/{id}/stop', name: 'chat_run_stop', requirements: ['id' => self::ID], methods: ['POST'])]
    #[OA\Post(path: '/api/v1/runs/{id}/stop', summary: 'Ask a chat run to stop', description: 'What the run wrote so far stays in the chat. A run that already ended is left as it is.', security: [['Bearer' => []]], tags: ['Chat'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', pattern: '^[0-9A-HJKMNP-TV-Z]{26}$'), example: '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P')]
    #[OA\Response(response: 200, description: 'The status when asked, and whether a stop was requested', content: new OA\JsonContent(
        required: ['status', 'stopping'],
        properties: [
            new OA\Property(property: 'status', type: 'string', example: 'running'),
            new OA\Property(property: 'stopping', type: 'boolean', example: true),
        ],
        type: 'object'
    ))]
    #[OA\Response(response: 401, description: 'Authentication required')]
    #[OA\Response(response: 404, description: 'No such run of the caller')]
    public function stop(string $id, #[CurrentUser] ?User $user): JsonResponse
    {
        return $this->answer($user, fn (int $callerId): array => $this->view->stop($id, $callerId));
    }

    /**
     * @param \Closure(int): array<string, mixed> $read
     */
    private function answer(?User $user, \Closure $read): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->unauthorized();
        }
        try {
            return $this->json($read((int) $user->getId()));
        } catch (RunNotFound) {
            return $this->json(['error' => 'Run not found'], Response::HTTP_NOT_FOUND);
        }
    }

    private function unauthorized(): JsonResponse
    {
        return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
    }
}
