<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Module\Chat\ProjectsModule;
use App\Service\Project\Export\ProjectExport;
use App\Service\Project\Export\ProjectExportHeldTurn;
use App\Service\Project\Export\ProjectExportNames;
use App\Service\Project\Export\ProjectExportPlaces;
use App\Service\Project\Export\ProjectExportTurn;
use App\Service\Project\Export\ProjectExportZip;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectDoor;
use App\Service\Project\Sharing\ProjectFeature;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Taking a project along as one ZIP: HTTP only, what goes into it lives in
 * `App\Service\Project\Export`. Both routes answer 404
 * `feature_not_configured` while `PROJECTS.EXPORT_ENABLED` is off.
 */
#[Route('/api/v1/projects/{uuid}/export', name: 'api_projects_export_', requirements: ['uuid' => '[0-9a-fA-F-]{36}'])]
#[OA\Tag(name: 'Projects')]
final class ProjectExportController extends AbstractController
{
    private const KEEP_TURN_SECONDS = 60;
    /** For collecting, and then anew for every piece sent: a single "no limit" does not hold in a FrankenPHP worker. */
    private const PIECE_SECONDS = 600;
    /** What a client waits before it asks again while this server sends as many exports as it may. */
    private const BUSY_RETRY_SECONDS = 60;

    public function __construct(
        private readonly ProjectDoor $door,
        private readonly ProjectsAccess $access,
        private readonly ProjectExport $export,
        private readonly ProjectExportZip $zip,
        private readonly ProjectExportTurn $turn,
        private readonly ProjectExportPlaces $places,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/plan', name: 'plan', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/export/plan',
        summary: 'What the export of a project will hold, before it is downloaded',
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The size of the files, whole and by group', content: new OA\JsonContent(
                required: ['success', 'files', 'bytes', 'tooLarge', 'chatsLeftOut', 'running', 'busy', 'groups'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'files', type: 'integer', example: 42),
                    new OA\Property(property: 'bytes', type: 'integer', format: 'int64', example: 73400320, description: 'The files together; the ZIP is slightly larger'),
                    new OA\Property(property: 'tooLarge', type: 'boolean', example: false, description: 'More than PROJECTS.EXPORT_MAX_MB: only one group at a time can be exported'),
                    new OA\Property(property: 'chatsLeftOut', type: 'boolean', example: false, description: 'The person may not take chats out of Synaplan, so the ZIP comes without them'),
                    new OA\Property(property: 'running', type: 'boolean', example: false, description: 'An export of this person is still running'),
                    new OA\Property(property: 'busy', type: 'boolean', example: false, description: 'This server sends as many exports of other people as it may right now; a download would answer 503 `export_busy`'),
                    new OA\Property(property: 'groups', type: 'array', items: new OA\Items(
                        required: ['group', 'files', 'bytes', 'tooLarge'],
                        properties: [
                            new OA\Property(property: 'group', type: 'string', example: 'Offers', description: 'Empty for the files without a group'),
                            new OA\Property(property: 'files', type: 'integer', example: 4),
                            new OA\Property(property: 'bytes', type: 'integer', format: 'int64', example: 5242880),
                            new OA\Property(property: 'tooLarge', type: 'boolean', example: false),
                        ],
                        type: 'object',
                    )),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project, or the export is off (feature_not_configured)'),
        ]
    )]
    public function plan(string $uuid, #[CurrentUser] ?User $user): Response
    {
        return $this->answer($uuid, $user, fn (Project $project, User $user): Response => $this->json([
            'success' => true,
            ...$this->export->plan($project, $user),
            'running' => $running = $this->turn->isTaken((int) $user->getId()),
            // The person's own export holds one of the places.
            'busy' => !$running && $this->places->areTaken(),
        ]));
    }

    #[Route('', name: 'download', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/projects/{uuid}/export',
        summary: 'Download a project as one ZIP in open formats',
        description: 'The files in their groups, `tasks.csv`, `costs.csv`, `decisions.csv`, `dates.ics` (the dates and the open tasks with a due day as an iCalendar file), `notes.md`, the chats as Markdown, and `project.json` with every item and file (schema: docs/schemas/project-export.schema.json). Only what the signed-in person may see.',
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'group', in: 'query', required: false, description: 'Only the files of this group; empty for the files without one. The other parts of the ZIP stay.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'timezone', in: 'query', required: false, description: 'IANA zone of the person\'s screen, for a project without a zone of its own; an unknown one is ignored', schema: new OA\Schema(type: 'string', example: 'Europe/Berlin')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The ZIP', content: new OA\MediaType(mediaType: 'application/zip', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'No such project or group, or the export is off (feature_not_configured)'),
            new OA\Response(response: 413, description: 'More than PROJECTS.EXPORT_MAX_MB (code `export_too_large`): export one group at a time'),
            new OA\Response(response: 429, description: 'Another export of this person is still running (code `export_running`)'),
            new OA\Response(response: 503, description: 'This server sends as many exports as it may, a quarter of its workers for long answers (code `export_busy`, with `Retry-After`)'),
        ]
    )]
    public function download(string $uuid, Request $request, #[CurrentUser] ?User $user): Response
    {
        return $this->answer($uuid, $user, function (Project $project, User $user) use ($uuid, $request): Response {
            $group = $request->query->has('group') ? $request->query->getString('group') : null;
            $screen = $request->query->getString('timezone');
            $turn = $this->turn->take((int) $user->getId());
            $limit = (int) ini_get('max_execution_time');
            self::allow(self::PIECE_SECONDS);
            try {
                $spool = $this->export->collect($project, $user, $group, $screen);
                $size = $this->zip->size($spool);
            } catch (\Throwable $e) {
                $turn->release();
                self::allow($limit);

                throw $e;
            }
            $name = ProjectExportNames::archive($project->getName(), $group);
            $headers = [
                'Content-Type' => 'application/zip',
                'Content-Length' => (string) $size,
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name.'.zip', self::ascii($name).'.zip'),
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Accel-Buffering' => 'no',
            ];
            if ($request->isMethod('HEAD')) {
                // Nothing is sent, so nothing below would give the turn back.
                $turn->release();
                self::allow($limit);

                return new Response(headers: $headers);
            }
            $turn->keep();

            return new StreamedResponse(function () use ($spool, $turn, $limit, $uuid): void {
                try {
                    $this->zip->send($spool, $this->output($turn));
                } catch (\Throwable $e) {
                    // The browser sees that bytes are missing and reports the download as failed.
                    if (0 === connection_aborted()) {
                        $this->logger->error('Project export broke off', ['project' => $uuid, 'exception' => $e]);
                    }
                } finally {
                    $turn->release();
                    self::allow($limit);
                }
            }, Response::HTTP_OK, $headers);
        });
    }

    /**
     * @return \Closure(string): void
     */
    private function output(ProjectExportHeldTurn $turn): \Closure
    {
        $kept = time();

        return function (string $data) use ($turn, &$kept): void {
            self::allow(self::PIECE_SECONDS);
            echo $data;
            if (ob_get_level() > 0) {
                ob_flush();
            }
            flush();
            if (0 !== connection_aborted()) {
                throw new \RuntimeException('The download was stopped');
            }
            if (time() - $kept >= self::KEEP_TURN_SECONDS) {
                $turn->keep();
                $kept = time();
            }
        };
    }

    /** The web server ends a request after 300 seconds; on a slow line a large project takes longer. */
    private static function allow(int $seconds): void
    {
        set_time_limit($seconds);
    }

    /** For clients that do not read the UTF-8 name. */
    private static function ascii(string $name): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9 ._()-]+/', '_', $name), ' .') ?: 'project';
    }

    /**
     * @param \Closure(Project, User): Response $action
     */
    private function answer(string $uuid, ?User $user, \Closure $action): Response
    {
        if (!$this->access->exportExists()) {
            return $this->unavailable();
        }
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->door->opens($user, ProjectFeature::Export, $uuid)) {
            return $this->unavailable();
        }
        try {
            return $action($this->door->enter($uuid, (int) $user->getId()), $user);
        } catch (ProjectException $e) {
            $headers = ProjectException::EXPORT_BUSY === $e->reason ? ['Retry-After' => (string) self::BUSY_RETRY_SECONDS] : [];

            return $this->json(array_filter(['error' => $e->getMessage(), 'code' => $e->reason], \is_string(...)), $e->getCode(), $headers);
        }
    }

    private function unavailable(): JsonResponse
    {
        return $this->json(ProjectsModule::notConfigured(), Response::HTTP_NOT_FOUND);
    }
}
