<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Module\Chat\ProjectsModule;
use App\Service\Project\Calendar\ProjectFeedAddress;
use App\Service\Project\Calendar\ProjectFeedAddresses;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The caller's own calendar subscription address of a project. No route
 * takes a person: somebody else's address can be neither seen nor changed.
 * What the address gives is {@see ProjectCalendarSubscriptionController}.
 */
#[Route('/api/v1/projects/{uuid}/calendar-feed', name: 'api_projects_calendar_feed_', requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
#[OA\Tag(name: 'Projects')]
final class ProjectCalendarFeedController extends AbstractController
{
    public function __construct(
        private readonly ProjectDoor $door,
        private readonly ProjectFeedAddresses $addresses,
        private readonly ProjectsAccess $access,
    ) {
    }

    #[Route('', name: 'get', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/calendar-feed',
        summary: 'The caller\'s calendar subscription address of a project',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The address, or null', content: new OA\JsonContent(ref: '#/components/schemas/ProjectCalendarFeedAnswer')),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the calendar subscription is off'),
        ]
    )]
    public function show(string $uuid, #[CurrentUser] ?User $user): Response
    {
        return $this->answer($uuid, $user, fn (int $userId): ?ProjectFeedAddress => $this->addresses->of($this->door->enter($uuid, $userId), $userId));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/calendar-feed',
        summary: 'Make the caller\'s calendar subscription address of a project',
        description: 'An address that exists stays as it is and is returned.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'timezone', type: 'string', nullable: true, description: 'IANA zone of the person\'s screen, for a project without a zone of its own; an unknown one is ignored', example: 'Europe/Berlin'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The address', content: new OA\JsonContent(ref: '#/components/schemas/ProjectCalendarFeedAnswer')),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the calendar subscription is off'),
        ]
    )]
    public function create(string $uuid, Request $request, #[CurrentUser] ?User $user): Response
    {
        return $this->answer($uuid, $user, fn (int $userId): ?ProjectFeedAddress => $this->addresses->create($this->door->enter($uuid, $userId), $userId, self::zone($request)));
    }

    #[Route('/renew', name: 'renew', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/projects/{uuid}/calendar-feed/renew',
        summary: 'Replace the caller\'s calendar subscription address of a project',
        description: 'The address before answers 404 from now on, so every calendar that reads it has to be connected again.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'timezone', type: 'string', nullable: true, description: 'IANA zone of the person\'s screen; without a known one the stored zone stays', example: 'Europe/Berlin'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The new address', content: new OA\JsonContent(ref: '#/components/schemas/ProjectCalendarFeedAnswer')),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the calendar subscription is off'),
        ]
    )]
    public function renew(string $uuid, Request $request, #[CurrentUser] ?User $user): Response
    {
        return $this->answer($uuid, $user, fn (int $userId): ?ProjectFeedAddress => $this->addresses->renew($this->door->enter($uuid, $userId), $userId, self::zone($request)));
    }

    #[Route('', name: 'remove', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/projects/{uuid}/calendar-feed',
        summary: 'Switch off the caller\'s calendar subscription address of a project',
        description: 'The address answers 404 from now on. Without an address nothing happens.',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'There is no address any more', content: new OA\JsonContent(ref: '#/components/schemas/ProjectCalendarFeedAnswer')),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the calendar subscription is off'),
        ]
    )]
    public function remove(string $uuid, #[CurrentUser] ?User $user): Response
    {
        return $this->answer($uuid, $user, function (int $userId) use ($uuid): null {
            $this->addresses->remove($this->door->enter($uuid, $userId), $userId);

            return null;
        });
    }

    /**
     * @param \Closure(int): ?ProjectFeedAddress $act what the signed-in person asked for
     */
    private function answer(string $uuid, ?User $user, \Closure $act): Response
    {
        if (!$this->access->calendarExists()) {
            return $this->unavailable();
        }
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->door->opens($user, ProjectFeature::Calendar, $uuid)) {
            return $this->unavailable();
        }
        try {
            $feed = $act((int) $user->getId());
        } catch (ProjectException $e) {
            return $this->json(array_filter(['error' => $e->getMessage(), 'code' => $e->reason], \is_string(...)), $e->getCode());
        }

        return $this->json(['success' => true, 'feed' => $feed?->toArray()], Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    private static function zone(Request $request): ?string
    {
        $body = json_decode($request->getContent(), true);
        $zone = \is_array($body) ? ($body['timezone'] ?? null) : null;

        return \is_string($zone) ? $zone : null;
    }

    private function unavailable(): Response
    {
        return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
