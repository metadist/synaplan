<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Http\LimitWindow;
use App\Service\Project\Calendar\ProjectCalendarFeed;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves a project's dates to a calendar app. The token in the address is
 * the only key: no session is read here (firewall `project_calendar_feed`),
 * and whatever is wrong with an address, the answer is the same 404.
 */
#[OA\Tag(name: 'Projects')]
final class ProjectCalendarSubscriptionController extends AbstractController
{
    /** Said on every answer: the address is a secret and belongs in no index and no referrer. */
    private const PRIVATE_HEADERS = ['X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'];
    /** Asked again every time (304 while nothing changed): a moved date shows at the next refresh, and a renewed address ends for a cache too. */
    private const CACHE = 'private, no-cache';

    public function __construct(
        private readonly ProjectCalendarFeed $feed,
        #[Autowire(service: 'app.limit_window.project_calendar_feed')]
        private readonly LimitWindow $limit,
    ) {
    }

    #[Route('/api/v1/projects/feed/{token}.ics', name: 'api_projects_feed_read', methods: ['GET'], requirements: ['token' => '[^/]+'])]
    #[OA\Get(
        path: '/api/v1/projects/feed/{token}.ics',
        summary: 'The dates of a project for a calendar app that subscribed to them',
        description: 'An iCalendar file (RFC 5545): the open and done dates from 90 days back on, and the open tasks with a due day as all-day events. Send the `ETag` back as `If-None-Match` to get 304 while nothing changed.',
        security: [],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'token', in: 'path', required: true, description: 'The secret of the address', schema: new OA\Schema(type: 'string', pattern: '^[A-Za-z0-9_-]{43}$'))],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The dates',
                headers: [new OA\Header(header: 'ETag', description: 'Changes when the file does', schema: new OA\Schema(type: 'string'))],
                content: new OA\MediaType(mediaType: 'text/calendar', schema: new OA\Schema(type: 'string', example: "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n…")),
            ),
            new OA\Response(response: 304, description: 'Nothing changed'),
            new OA\Response(response: 404, description: 'Nothing behind this address'),
            new OA\Response(response: 429, description: 'Asked too often; `Retry-After` says when to ask again'),
        ]
    )]
    public function read(#[\SensitiveParameter] string $token, Request $request): Response
    {
        $source = $this->feed->open($token);
        if (null === $source) {
            return $this->json(['error' => 'Not found'], Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store'] + self::PRIVATE_HEADERS);
        }
        // Per address: a renewed one starts anew, whoever wore out the one before.
        $wait = $this->limit->take('feed_'.$source->feed->getTokenHash());
        if (null !== $wait) {
            return $this->json(['error' => 'Too many requests'], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) $wait, 'Cache-Control' => 'no-store'] + self::PRIVATE_HEADERS);
        }
        $this->feed->noteRead($source);

        $response = new Response(headers: ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'inline; filename="calendar.ics"', 'Cache-Control' => self::CACHE] + self::PRIVATE_HEADERS);
        $response->setEtag($this->feed->etag($source));
        if (!$response->isNotModified($request)) {
            $response->setContent($this->feed->write($source));
        }

        return $response;
    }
}
