<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Api\ApiModelDirectory;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The model ids for the API page, so a person can copy the `model` value a
 * client of the OpenAI-compatible API needs. Session only, like every
 * `/api/v1/apikeys` route; a key reads the same ids from `GET /v1/models`.
 */
final class ApiModelIdController extends AbstractController
{
    public function __construct(
        private readonly ApiModelDirectory $directory,
    ) {
    }

    #[Route('/api/v1/apikeys/models', name: 'api_keys_models', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/apikeys/models',
        summary: 'List the model ids the current user can call with an API key',
        description: 'The ids of GET /v1/models, in the same order and filtered by the same group allow-list, with the facts a client asks for when a model is added by hand. Assistants published for the API follow as `assistant:<slug>`.',
        tags: ['API Keys'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Model ids and assistant ids',
                content: new OA\JsonContent(
                    required: ['models', 'assistants'],
                    properties: [
                        new OA\Property(
                            property: 'models',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'kind', 'name', 'provider', 'contextWindow', 'reasoning', 'vision', 'tools'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'string', description: 'The value to send as `model`.', example: 'gpt-oss-120b'),
                                    new OA\Property(property: 'kind', type: 'string', enum: ['chat', 'embedding', 'image', 'video', 'speech', 'transcription'], description: 'The route that takes the model, as `synaplan:kind` in GET /v1/models.', example: 'chat'),
                                    new OA\Property(property: 'name', type: 'string', example: 'GPT OSS 120B'),
                                    new OA\Property(property: 'provider', type: 'string', description: 'The service that answers for this id.', example: 'Cerebras'),
                                    new OA\Property(property: 'contextWindow', type: 'integer', nullable: true, description: 'Tokens in and out together; null when unknown.', example: 131072),
                                    new OA\Property(property: 'reasoning', type: 'boolean', description: 'A chat model that reasons before it answers.', example: true),
                                    new OA\Property(property: 'vision', type: 'boolean', description: 'A chat model that reads images.', example: false),
                                    new OA\Property(property: 'tools', type: 'boolean', description: 'POST /v1/chat/completions passes tool calls through to this model.', example: true),
                                ]
                            )
                        ),
                        new OA\Property(
                            property: 'assistants',
                            type: 'array',
                            items: new OA\Items(
                                required: ['id', 'name'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'string', description: 'The value to send as `model`.', example: 'assistant:support-bot'),
                                    new OA\Property(property: 'name', type: 'string', example: 'Support bot'),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json($this->directory->forUser($user));
    }
}
