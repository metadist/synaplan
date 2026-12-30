<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Module\Chat\ProjectsModule;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Search\ProjectSearch;
use App\Service\Project\Search\ProjectSearchWords;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The search field of a project. HTTP only: what is found and who may see
 * it is decided in `App\Service\Project\Search`.
 */
#[OA\Tag(name: 'Projects')]
final class ProjectSearchController extends AbstractController
{
    public function __construct(
        private readonly ProjectDoor $door,
        private readonly ProjectSearch $search,
        private readonly ProjectsAccess $access,
        private readonly RateLimiterFactoryInterface $smartSearchLimiter,
    ) {
    }

    #[Route('/api/v1/projects/{uuid}/search', name: 'api_projects_search', methods: ['GET'], requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/search',
        summary: 'Search the chats, the board and the file names of a project',
        description: 'Finds words, not meanings. Function words of a whole question are left out; a rare word counts more than a common one, and equal hits come newest first. Only what the signed-in person may see is searched: their own chats and chats shared with the project, and no private item of another member. `items` is empty while the board is off for the person. File contents are not searched. `chats`, `items` and `files` come with the first page only.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'q', in: 'query', required: true, description: 'Words or a whole question', schema: new OA\Schema(type: 'string', maxLength: ProjectSearchWords::MAX_QUERY_CHARS, example: 'Where did we talk about the tiles?')),
            new OA\Parameter(name: 'offset', in: 'query', required: false, description: 'The `next` of the page before', schema: new OA\Schema(type: 'integer', minimum: 0, default: 0)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'What was found, the best first', content: new OA\JsonContent(
                required: ['success', 'chats', 'messages', 'next', 'items', 'files'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'chats', type: 'array', description: 'Chats whose title matches', items: new OA\Items(ref: '#/components/schemas/ProjectSearchChat')),
                    new OA\Property(property: 'messages', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectSearchMessage')),
                    new OA\Property(property: 'next', type: 'integer', nullable: true, example: 20, description: 'The offset of the next page of messages; null after the last one'),
                    new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectSearchItem')),
                    new OA\Property(property: 'files', type: 'array', items: new OA\Items(ref: '#/components/schemas/ProjectSearchFile')),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the feature is off'),
            new OA\Response(response: 429, description: 'Too many searches in the last minute'),
        ]
    )]
    public function search(string $uuid, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$this->access->exists()) {
            return $this->unavailable();
        }
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->door->opens($user, ProjectFeature::Projects, $uuid)) {
            return $this->unavailable();
        }

        try {
            $project = $this->door->enter($uuid, (int) $user->getId());
        } catch (ProjectException $e) {
            return $this->json(['error' => $e->getMessage()], $e->getCode());
        }
        if (!$this->smartSearchLimiter->create('project:'.$user->getId())->consume()->isAccepted()) {
            return $this->json(['error' => 'Too many searches. Try again in a minute.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->json(['success' => true, ...$this->search->search(
            $project,
            $user,
            (string) $request->query->get('q', ''),
            max(0, (int) $request->query->get('offset', '0')),
        )]);
    }

    private function unavailable(): JsonResponse
    {
        return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
