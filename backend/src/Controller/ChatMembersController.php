<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Chat\Shared\ChatMembers;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/chats', name: 'api_chats_')]
final class ChatMembersController extends AbstractController
{
    public function __construct(private readonly ChatMembers $members)
    {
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
}
