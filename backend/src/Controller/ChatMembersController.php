<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Chat\Shared\ChatMembers;
use App\Service\Chat\Shared\LiveChat;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/chats', name: 'api_chats_')]
final class ChatMembersController extends AbstractController
{
    public function __construct(
        private readonly ChatMembers $members,
        private readonly LiveChat $live,
    ) {
    }

    /**
     * A missing chat, a chat the caller may not read and an account without
     * writing together are the same not-found.
     */
    #[Route('/{id}/members', name: 'members', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats/{id}/members',
        operationId: 'getChatMembers',
        summary: 'List the people of a chat',
        description: 'The owner first, then everybody who may write in the chat, then everybody who wrote in it and no longer may. Who may only view the chat sees the owner and the people who wrote. A deleted account is not listed. No mail address is returned.',
        security: [['Bearer' => []]],
        tags: ['Chats', 'IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The people of the chat',
                content: new OA\JsonContent(
                    required: ['members'],
                    properties: [
                        new OA\Property(
                            property: 'members',
                            type: 'array',
                            items: new OA\Items(
                                required: ['userId', 'name', 'initials', 'colorIndex', 'role'],
                                properties: [
                                    new OA\Property(property: 'userId', type: 'integer', example: 12, description: '`authorId` and `replyTo` of a message name this person'),
                                    new OA\Property(property: 'name', type: 'string', example: 'Ana Keller'),
                                    new OA\Property(property: 'initials', type: 'string', example: 'AK'),
                                    new OA\Property(property: 'colorIndex', type: 'integer', minimum: 0, maximum: 7, example: 4),
                                    new OA\Property(property: 'role', type: 'string', enum: ['owner', 'member', 'former'], example: 'owner'),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat not found, or writing together is off'),
        ]
    )]
    public function members(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $members = $this->members->of($user, $id);

        return null === $members
            ? $this->json(['error' => 'Chat not found'], Response::HTTP_NOT_FOUND)
            : $this->json(['members' => $members]);
    }

    /**
     * Asked every few seconds by each page that has the chat open, so it
     * answers at once and holds no connection.
     */
    #[Route('/{id}/live', name: 'live', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats/{id}/live',
        operationId: 'getLiveChat',
        summary: 'What is new in a chat several people write in',
        description: 'For a page that has the chat open. `mark` changes with every message, status, text and file at the end of the chat: load the messages again when it does. `answer` is what is being answered right now, as far as it is written: the words of the answer and nothing else. Send its `turn` and `seq` with the next call and `text` holds only what came after them. The person who asked follows their own answer in their own stream. The right to read is asked again on every call.',
        security: [['Bearer' => []]],
        tags: ['Chats', 'IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'turn', in: 'query', required: false, description: 'The answer the page already has a part of', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `seq` of the last call', schema: new OA\Schema(type: 'integer', default: 0, minimum: 0)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The state of the chat',
                content: new OA\JsonContent(
                    required: ['access', 'mark', 'answer'],
                    properties: [
                        new OA\Property(property: 'access', type: 'string', enum: ['owner', 'edit', 'use', 'read'], example: 'edit', description: 'What the caller may do in the chat right now'),
                        new OA\Property(property: 'mark', type: 'string', example: '6f1ed002ab5595859014ebf0951522d9'),
                        new OA\Property(
                            property: 'answer',
                            type: 'object',
                            nullable: true,
                            required: ['turn', 'questionId', 'messageId', 'replyTo', 'mine', 'paused', 'from', 'seq', 'text'],
                            properties: [
                                new OA\Property(property: 'turn', type: 'string', example: '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0'),
                                new OA\Property(property: 'questionId', type: 'integer', nullable: true, example: 811, description: 'The message that is answered; null when the answer has a row of its own'),
                                new OA\Property(property: 'messageId', type: 'integer', nullable: true, example: null, description: 'The row `text` belongs into, when there is one already: `text` is then the whole answer, with what the row holds'),
                                new OA\Property(property: 'replyTo', type: 'integer', example: 12, description: 'The person this answer is for'),
                                new OA\Property(property: 'mine', type: 'boolean', example: false, description: 'True for the person who asked: `text` is then empty, their own stream has it'),
                                new OA\Property(property: 'paused', type: 'boolean', example: false, description: 'True while the answer waits for that person, for example with a question'),
                                new OA\Property(property: 'from', type: 'integer', example: 0, description: '`text` follows what the page has up to here; 0 when it is everything so far'),
                                new OA\Property(property: 'seq', type: 'integer', example: 42),
                                new OA\Property(property: 'text', type: 'string', example: 'Two metres'),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat not found, one person writes in it, or writing together is off'),
        ]
    )]
    public function live(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $live = $this->live->of($user, $id, $request->query->getString('turn'), max(0, $request->query->getInt('after')));

        return null === $live
            ? $this->json(['error' => 'Chat not found'], Response::HTTP_NOT_FOUND)
            : $this->json($live);
    }
}
