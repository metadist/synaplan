<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Chat\Guest\GuestChatHandover;
use App\Service\Chat\Guest\GuestChatNotFound;
use App\Service\Chat\Guest\GuestChatStillAnswering;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * A guest who signs in keeps the guest chat (§0 #210).
 */
final class GuestChatHandoverController extends AbstractController
{
    public function __construct(
        private readonly GuestChatHandover $handover,
    ) {
    }

    #[Route('/api/v1/chats/guest-claim', name: 'api_chats_guest_claim', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/chats/guest-claim',
        operationId: 'claimGuestChat',
        description: 'Moves the chat of the guest session this browser used before signing in into the signed-in account, with its answers, the files they made and its runs. Only the first account that brings the session gets the chat; afterwards the session leads to nothing.',
        summary: 'Keep the guest chat after signing in',
        security: [['Bearer' => []]],
        tags: ['Chats']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['sessionId'],
            properties: [
                new OA\Property(property: 'sessionId', type: 'string', format: 'uuid', example: '3f1c2a4e-8b7d-4e21-9f3a-1c2b3d4e5f60'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'The chat is now the account\'s',
        content: new OA\JsonContent(
            required: ['success', 'chatId'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'chatId', type: 'integer', example: 4711),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'sessionId is missing or not a UUID')]
    #[OA\Response(response: 401, description: 'Not signed in')]
    #[OA\Response(response: 404, description: 'No open guest chat behind the session: unknown, expired, empty, or already kept')]
    #[OA\Response(response: 409, description: 'A turn of the guest chat is still being written; try again once it has answered')]
    public function claim(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (null === $user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        $sessionId = is_array($data) ? ($data['sessionId'] ?? null) : null;
        if (!is_string($sessionId) || !Uuid::isValid($sessionId)) {
            return $this->json(['error' => 'Valid sessionId is required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $chatId = $this->handover->keep($user, $sessionId);
        } catch (GuestChatNotFound $notFound) {
            return $this->json(['error' => $notFound->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (GuestChatStillAnswering $busy) {
            return $this->json(['error' => $busy->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(['success' => true, 'chatId' => $chatId]);
    }
}
