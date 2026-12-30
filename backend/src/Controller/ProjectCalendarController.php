<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Module\Chat\ProjectsModule;
use App\Service\Project\Calendar\ProjectCalendarFiles;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The dates of a project as calendar files. Every route answers 404
 * `feature_not_configured` while projects, the board or
 * `PROJECTS.CALENDAR_FEED_ENABLED` is off for the caller.
 */
#[Route('/api/v1/projects/{uuid}', name: 'api_projects_calendar_', requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
#[OA\Tag(name: 'Projects')]
final class ProjectCalendarController extends AbstractController
{
    public function __construct(
        private readonly ProjectDoor $door,
        private readonly ProjectCalendarFiles $files,
        private readonly ProjectsAccess $access,
    ) {
    }

    #[Route('/items/{itemId}.ics', name: 'date', methods: ['GET'], requirements: ['itemId' => '[0-9a-fA-F-]{36}'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/items/{itemId}.ics',
        summary: 'One date of a project\'s board as a calendar file',
        description: 'An iCalendar file (RFC 5545) with one event. Its UID is the id of the item, so a calendar that gets a later file of the same date replaces the earlier one.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'itemId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'timezone', in: 'query', required: false, description: 'IANA zone of the person\'s screen, for a repeating date of a project without a zone of its own; an unknown one is ignored', schema: new OA\Schema(type: 'string', example: 'Europe/Berlin')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The date as a file, sent as an attachment',
                headers: [
                    new OA\Header(header: 'Content-Disposition', description: 'attachment with the file name taken from the title', schema: new OA\Schema(type: 'string', example: 'attachment; filename=Menu-tasting.ics')),
                ],
                content: new OA\MediaType(mediaType: 'text/calendar', schema: new OA\Schema(type: 'string', example: "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n…")),
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project or date, the item is not a date or was removed, or calendar files are off'),
        ]
    )]
    public function date(string $uuid, string $itemId, Request $request, #[CurrentUser] ?User $user): Response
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

        $viewerId = (int) $user->getId();
        try {
            $file = $this->files->ofDate($this->door->enter($uuid, $viewerId), $itemId, $viewerId, $request->query->getString('timezone'));
        } catch (ProjectException $e) {
            return $this->json(array_filter(['error' => $e->getMessage(), 'code' => $e->reason], \is_string(...)), $e->getCode());
        }

        return new Response($file->content, Response::HTTP_OK, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file->name, $file->asciiName),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function unavailable(): Response
    {
        return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
