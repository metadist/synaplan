<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\Tool\SkillOverview;
use App\Entity\User;
use App\Service\Tool\Policy\SkillSettings;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/skills', name: 'api_skills_')]
#[OA\Tag(name: 'Skills')]
final class SkillController extends AbstractController
{
    public function __construct(
        private SkillSettings $skills,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/skills',
        summary: 'List the skills of the current account and what its owner decided for each',
        tags: ['Skills'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The skills',
                content: new OA\JsonContent(ref: new Model(type: SkillOverview::class))
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function list(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['success' => false, 'error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json(['success' => true] + $this->skills->overview($user));
    }

    #[Route('', name: 'choose', methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/skills',
        summary: 'Decide whether a skill asks first, always runs, or is off',
        tags: ['Skills'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['skill', 'choice'],
            properties: [
                new OA\Property(property: 'skill', type: 'string', example: 'calendar_event'),
                new OA\Property(property: 'choice', type: 'string', enum: ['ask', 'always', 'off'], example: 'always'),
            ]
        )),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The skills after the change',
                content: new OA\JsonContent(ref: new Model(type: SkillOverview::class))
            ),
            new OA\Response(response: 400, description: 'The skill has no such choice for this account'),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function choose(#[CurrentUser] ?User $user, Request $request): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['success' => false, 'error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        $skill = is_array($payload) && is_string($payload['skill'] ?? null) ? $payload['skill'] : '';
        $choice = is_array($payload) && is_string($payload['choice'] ?? null) ? $payload['choice'] : '';
        try {
            $this->skills->choose($user, $skill, $choice);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json(['success' => true] + $this->skills->overview($user));
    }
}
