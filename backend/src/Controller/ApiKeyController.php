<?php

namespace App\Controller;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Exception\ApiKeyLimitReachedException;
use App\Exception\ApiKeyPlanRequiredException;
use App\Exception\InvalidApiKeyInputException;
use App\Repository\ApiKeyRepository;
use App\Service\ApiKey\ManualApiKeyService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\PlatformLink\PlatformLinkExchangeService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * API Key Management.
 *
 * Allows users to create, list, and revoke API keys for external integrations
 */
#[Route('/api/v1/apikeys', name: 'api_keys_')]
class ApiKeyController extends AbstractController
{
    public function __construct(
        private ApiKeyRepository $apiKeyRepository,
        private PlatformLinkExchangeService $platformLinkExchangeService,
        private PremiumFeatureGate $premiumFeatureGate,
        private ManualApiKeyService $manualApiKeyService,
    ) {
    }

    /**
     * List all API keys for current user.
     *
     * GET /api/v1/apikeys
     */
    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/apikeys',
        summary: 'List all API keys for current user',
        tags: ['API Keys'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of API keys',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(
                            property: 'api_keys',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'id', type: 'integer'),
                                    new OA\Property(property: 'name', type: 'string'),
                                    new OA\Property(property: 'key_prefix', type: 'string', example: 'sk_1234...'),
                                    new OA\Property(property: 'status', type: 'string', enum: ['active', 'revoked']),
                                    new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string')),
                                    new OA\Property(property: 'last_used', type: 'string', format: 'date-time', nullable: true),
                                    new OA\Property(property: 'created', type: 'string', format: 'date-time'),
                                    new OA\Property(
                                        property: 'linked_platform',
                                        type: 'object',
                                        nullable: true,
                                        properties: [
                                            new OA\Property(property: 'client', type: 'string', example: 'nextcloud'),
                                            new OA\Property(property: 'host', type: 'string', example: 'files.example.org'),
                                        ]
                                    ),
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

        $apiKeys = $this->apiKeyRepository->findByOwner($user->getId());
        $linkedPlatforms = $this->platformLinkExchangeService->linkedPlatformsForKeys(
            array_map(static fn (ApiKey $key): int => (int) $key->getId(), $apiKeys),
        );

        return $this->json([
            'success' => true,
            'api_keys' => array_map(function (ApiKey $key) use ($linkedPlatforms) {
                return [
                    'id' => $key->getId(),
                    'name' => $key->getName(),
                    'key_prefix' => substr($key->getKey(), 0, 8).'...',
                    'status' => $key->getStatus(),
                    'scopes' => $key->getScopes(),
                    'last_used' => $key->getLastUsed(),
                    'created' => $key->getCreated(),
                    'linked_platform' => $linkedPlatforms[(int) $key->getId()] ?? null,
                ];
            }, $apiKeys),
        ]);
    }

    /**
     * Create new API key.
     *
     * POST /api/v1/apikeys
     * Body: {
     *   "name": "News batch jobs",
     *   "scopes": ["api"]
     * }
     */
    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/apikeys',
        summary: 'Create a new API key',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 128, example: 'News batch jobs'),
                    new OA\Property(
                        property: 'scopes',
                        type: 'array',
                        description: 'Known scopes only, at least one. Omitted: ["api"], the model gateway (/v1/chat/completions, /v1/models, /v1/embeddings, /v1/images/generations, /v1/messages). "*" is full access to the account; no key manages keys.',
                        items: new OA\Items(type: 'string'),
                        example: ['api']
                    ),
                ]
            )
        ),
        tags: ['API Keys'],
        responses: [
            new OA\Response(
                response: 201,
                description: 'API key created successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean'),
                        new OA\Property(
                            property: 'api_key',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'name', type: 'string'),
                                new OA\Property(property: 'key', type: 'string', description: 'Full API key - only shown once!'),
                                new OA\Property(property: 'status', type: 'string'),
                                new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string')),
                                new OA\Property(property: 'created', type: 'string', format: 'date-time'),
                            ]
                        ),
                    ]
                )
            ),
            new OA\Response(
                response: 400,
                description: 'Invalid name or scopes',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: false),
                        new OA\Property(property: 'error', type: 'string', example: 'Unknown scope "admin".'),
                        new OA\Property(property: 'code', type: 'string', example: 'INVALID_INPUT'),
                        new OA\Property(property: 'param', type: 'string', example: 'scopes'),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(
                response: 409,
                description: 'The account already has the maximum number of active keys',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: false),
                        new OA\Property(property: 'error', type: 'string'),
                        new OA\Property(property: 'code', type: 'string', example: 'API_KEY_LIMIT_REACHED'),
                        new OA\Property(property: 'limit', type: 'integer', example: 50),
                    ]
                )
            ),
            new OA\Response(
                response: 403,
                description: 'The account is not on a paid plan (API_PLAN_REQUIRED), its email address is not verified yet (API_ADDRESS_UNVERIFIED), or this sign-in started before the address was confirmed (API_SESSION_ENDED)',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: false),
                        new OA\Property(property: 'error', type: 'string', example: 'API keys are part of a paid plan.'),
                        new OA\Property(property: 'code', type: 'string', example: 'API_PLAN_REQUIRED'),
                        new OA\Property(property: 'message', type: 'string', example: 'API keys are part of a paid plan.'),
                    ]
                )
            ),
        ]
    )]
    public function create(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        // A refusal (free plan, unverified address) becomes a 403 in ApiKeyPlanExceptionListener.
        $this->premiumFeatureGate->assertApiKeysAllowed($user);

        $data = json_decode($request->getContent(), true);

        try {
            $created = $this->manualApiKeyService->create($user, is_array($data) ? $data : []);
        } catch (InvalidApiKeyInputException|ApiKeyLimitReachedException $e) {
            return $this->inputError($e);
        }
        $apiKey = $created['entity'];

        return $this->json([
            'success' => true,
            'api_key' => [
                'id' => $apiKey->getId(),
                'name' => $apiKey->getName(),
                'key' => $created['plainKey'], // Only shown once!
                'scopes' => $apiKey->getScopes(),
                'created' => $apiKey->getCreated(),
            ],
            'message' => 'API key created successfully. Store it securely - it will not be shown again!',
        ], Response::HTTP_CREATED);
    }

    /**
     * Revoke (delete) API key.
     *
     * DELETE /api/v1/apikeys/{id}
     */
    #[Route('/{id}', name: 'revoke', methods: ['DELETE'])]
    public function revoke(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $apiKey = $this->apiKeyRepository->find($id);

        if (!$apiKey) {
            return $this->json([
                'success' => false,
                'error' => 'API key not found',
            ], Response::HTTP_NOT_FOUND);
        }

        // Check ownership
        if ($apiKey->getOwnerId() !== $user->getId()) {
            return $this->json([
                'success' => false,
                'error' => 'Access denied',
            ], Response::HTTP_FORBIDDEN);
        }

        // The key goes first: its revocation must not depend on the link's bookkeeping.
        $this->apiKeyRepository->remove($apiKey);
        $this->platformLinkExchangeService->endLinkOfKey((int) $user->getId(), $id, $request->getClientIp() ?? '');

        return $this->json([
            'success' => true,
            'message' => 'API key revoked successfully',
        ]);
    }

    /**
     * Update API key (e.g., deactivate).
     *
     * PATCH /api/v1/apikeys/{id}
     * Body: { "status": "inactive", "scopes": [...] }
     */
    #[Route('/{id}', name: 'update', methods: ['PATCH'])]
    public function update(
        int $id,
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $apiKey = $this->apiKeyRepository->find($id);

        if (!$apiKey) {
            return $this->json([
                'success' => false,
                'error' => 'API key not found',
            ], Response::HTTP_NOT_FOUND);
        }

        // Check ownership
        if ($apiKey->getOwnerId() !== $user->getId()) {
            return $this->json([
                'success' => false,
                'error' => 'Access denied',
            ], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];

        // Turning a key off stays available. Creating one, or switching it
        // back on, is the paid-plan action.
        if (!$this->premiumFeatureGate->isUnlockedFor($user) && 'inactive' !== ($data['status'] ?? null)) {
            return $this->json(ApiKeyPlanRequiredException::responseBody(), Response::HTTP_FORBIDDEN);
        }

        try {
            $this->manualApiKeyService->update($apiKey, $data);
        } catch (InvalidApiKeyInputException|ApiKeyLimitReachedException $e) {
            return $this->inputError($e);
        }

        return $this->json(['success' => true, 'api_key' => $this->summary($apiKey)]);
    }

    private function inputError(InvalidApiKeyInputException|ApiKeyLimitReachedException $e): JsonResponse
    {
        if ($e instanceof ApiKeyLimitReachedException) {
            return $this->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'API_KEY_LIMIT_REACHED',
                'limit' => $e->limit,
            ], Response::HTTP_CONFLICT);
        }

        return $this->json([
            'success' => false,
            'error' => $e->getMessage(),
            'code' => 'INVALID_INPUT',
            'param' => $e->param,
        ], Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return array{id: ?int, name: string, key_prefix: string, status: string, scopes: array<mixed>, last_used: int}
     */
    private function summary(ApiKey $apiKey): array
    {
        return [
            'id' => $apiKey->getId(),
            'name' => $apiKey->getName(),
            'key_prefix' => substr($apiKey->getKey(), 0, 8).'...',
            'status' => $apiKey->getStatus(),
            'scopes' => $apiKey->getScopes(),
            'last_used' => $apiKey->getLastUsed(),
        ];
    }
}
