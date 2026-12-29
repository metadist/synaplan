<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\AgentService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/agents', name: 'api_agents_')]
#[OA\Tag(name: 'Agents')]
final class AgentGalleryController extends AbstractController
{
    public function __construct(
        private readonly AgentConfig $config,
        private readonly AgentService $service,
    ) {
    }

    #[Route('/gallery', name: 'gallery', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/agents/gallery',
        summary: 'Gallery cards for the current user\'s assistants',
        description: 'Mine plus assistants shared with the caller (origin=shared). Cards never include the draft JSON.',
        tags: ['Agents'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Gallery cards',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'cards', type: 'array', items: new OA\Items(
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'id', type: 'integer', example: 1),
                                new OA\Property(property: 'slug', type: 'string', example: 'contract-review'),
                                new OA\Property(property: 'name', type: 'string', example: 'Contract review'),
                                new OA\Property(property: 'description', type: 'string', nullable: true),
                                new OA\Property(property: 'icon', type: 'string', example: ''),
                                new OA\Property(property: 'status', type: 'string', example: 'draft'),
                                new OA\Property(property: 'origin', type: 'string', enum: ['mine', 'shared', 'plugin'], example: 'mine'),
                                new OA\Property(property: 'ownerName', type: 'string', example: 'Ada'),
                                new OA\Property(property: 'version', type: 'integer', nullable: true, example: null),
                                new OA\Property(property: 'updatedAt', type: 'integer', example: 1757232000),
                                new OA\Property(property: 'starterPrompts', type: 'array', items: new OA\Items(type: 'string'), example: ['Review this NDA']),
                                new OA\Property(property: 'sharedVia', type: 'object', nullable: true, properties: [
                                    new OA\Property(property: 'type', type: 'string', example: 'group'),
                                    new OA\Property(property: 'name', type: 'string', example: 'Legal'),
                                ]),
                                new OA\Property(property: 'canEdit', type: 'boolean', example: true),
                                new OA\Property(property: 'canStartChat', type: 'boolean', example: true),
                                new OA\Property(property: 'canClone', type: 'boolean', example: true),
                                new OA\Property(property: 'templateId', type: 'string', nullable: true, example: 'offer-writer'),
                                new OA\Property(
                                    property: 'summary',
                                    type: 'object',
                                    description: 'Language-neutral card sentence. Draft, paused and archived agents use assistants.cardSummary.draft, .paused and .archived without params; a published one uses assistants.cardSummary.sentence with when, reads and saves codes, and with task (off or paused_auto) when a saved task should run and none does.',
                                    properties: [
                                        new OA\Property(property: 'key', type: 'string', example: 'assistants.cardSummary.sentence'),
                                        new OA\Property(
                                            property: 'params',
                                            type: 'object',
                                            example: ['when' => 'chat', 'reads' => 'knowledge', 'saves' => 'reply'],
                                        ),
                                    ],
                                ),
                            ]
                        )),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'Feature disabled'),
        ]
    )]
    public function gallery(#[CurrentUser] ?User $user): JsonResponse
    {
        $denied = $this->guard($user);
        if (null !== $denied) {
            return $denied;
        }
        \assert($user instanceof User);

        // JsonResponse, not $this->json(): the Symfony serializer turns an empty
        // params object into [], which the gallery schema rejects.
        return new JsonResponse(['success' => true, 'cards' => $this->service->galleryCards($user)]);
    }

    private function guard(?User $user): ?JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->config->isEnabled((int) $user->getId())) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return null;
    }
}
