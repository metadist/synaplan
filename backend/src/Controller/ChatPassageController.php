<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Chat\ChatPassageReader;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/chats', name: 'api_chats_')]
final class ChatPassageController extends AbstractController
{
    public function __construct(
        private readonly ChatPassageReader $passageReader,
    ) {
    }

    /**
     * Passage for a source this chat cites, for its owner and for the
     * accounts it is shared with. A missing chat, a chat the caller may not
     * read and an uncited chunk id are the same not-found.
     */
    #[Route('/{id}/rag/chunks/{chunkId}', name: 'rag_chunk', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/chats/{id}/rag/chunks/{chunkId}',
        operationId: 'getChatRagChunk',
        summary: 'Load a knowledge passage this chat cites',
        description: 'Returns the passage when the caller owns the chat or it is shared with them, and a message of that chat cites the chunk id. The passage comes from the chat owner\'s knowledge.',
        security: [['Bearer' => []]],
        tags: ['Chats', 'IAM Sharing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'chunkId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Passage text',
                content: new OA\JsonContent(
                    required: ['success', 'chunkId', 'fileId', 'text', 'startLine', 'endLine'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'chunkId', type: 'string', example: 'doc_2_24_0'),
                        new OA\Property(property: 'fileId', type: 'integer', example: 24),
                        new OA\Property(property: 'fileName', type: 'string', nullable: true, example: 'contract.pdf'),
                        new OA\Property(property: 'groupKey', type: 'string', example: 'project-files'),
                        new OA\Property(property: 'text', type: 'string', example: 'Section 14.3 lets the customer end the contract.'),
                        new OA\Property(property: 'startLine', type: 'integer', example: 112),
                        new OA\Property(property: 'endLine', type: 'integer', example: 119),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Chat or cited passage not found'),
        ]
    )]
    public function chunk(int $id, string $chunkId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $passage = $this->passageReader->read($user, $id, $chunkId);
        if (null === $passage) {
            return $this->json(['success' => false, 'error' => 'Passage not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['success' => true] + $passage);
    }
}
