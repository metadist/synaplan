<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\OpenApi\Hub\HubApprovalResponse;
use App\Attribute\OpenApi\Hub\HubCallResponse;
use App\Attribute\OpenApi\Hub\HubErrorResponse;
use App\Attribute\OpenApi\Hub\HubServicesResponse;
use App\Attribute\OpenApi\Hub\HubToolsResponse;
use App\Entity\User;
use App\Service\Hub\HubAccess;
use App\Service\Hub\HubAccessResolver;
use App\Service\Hub\HubApprovals;
use App\Service\Hub\HubCallResult;
use App\Service\Hub\HubCallService;
use App\Service\Hub\HubCatalog;
use App\Service\Hub\HubLevel;
use App\Service\Hub\HubServiceNotFoundException;
use App\Service\Hub\HubServiceNotShareableException;
use App\Service\Hub\HubServices;
use App\Service\Hub\HubTool;
use App\Service\Tool\ToolsConfig;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

/**
 * The hub: the services a person shared, reached through Synaplan as that
 * person (docs/HUB.md). Tools, calls and approvals answer a key with a hub
 * scope, a Synaplan access token with one, an identity provider token issued
 * for Synaplan, or the browser session. What is shared is chosen in the
 * browser session only.
 */
#[Route('/api/v1/hub', name: 'api_hub_')]
#[OA\Tag(name: 'Hub')]
final class HubController extends AbstractController
{
    /** Schemas, hints and results carry empty JSON objects; the serializer must not turn them into lists. */
    private const KEEP_EMPTY_MAPS = [AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true];

    public function __construct(
        private readonly HubCatalog $catalog,
        private readonly HubCallService $calls,
        private readonly HubApprovals $approvals,
        private readonly HubServices $services,
        private readonly HubAccessResolver $access,
        private readonly ToolsConfig $toolsConfig,
        private readonly RateLimiterFactoryInterface $hubDiscoveryLimiter,
    ) {
    }

    #[Route('/tools', name: 'tools', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/hub/tools',
        summary: 'List the tools this client may call through the hub',
        description: 'The tools of the services the person shared (Apps → Hub), as far as the sharing level and the client\'s grant reach: a key with hub:read sees read-only tools, hub:write all of them. Tools the person blocked are left out.',
        tags: ['Hub'],
        responses: [
            new HubToolsResponse(),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The key has no hub scope (insufficient_scope)'),
            new OA\Response(response: 404, description: 'The hub is switched off on this installation'),
            new HubErrorResponse(429, 'Too many requests (Retry-After)'),
        ],
    )]
    public function tools(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $refused = $this->refused($user);
        if (null !== $refused || !$user instanceof User) {
            return $refused ?? $this->unauthenticated();
        }
        // Listing asks the shared connections for their tools.
        $limit = $this->hubDiscoveryLimiter->create('user:'.(int) $user->getId())->consume();
        if (!$limit->isAccepted()) {
            $response = $this->json(['success' => false, 'error' => 'Too many requests. Try again shortly.'], Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }
        $tools = $this->catalog->toolsFor($user, $this->access->resolve($request, HubAccess::VIA_API));

        return $this->json(['success' => true, 'tools' => array_map(static fn (HubTool $tool): array => $tool->toArray(), $tools)], context: self::KEEP_EMPTY_MAPS);
    }

    #[Route('/call', name: 'call', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/hub/call',
        summary: 'Call a tool of a shared service',
        description: 'Runs one tool as the person, with their permissions. 202: the person approves the call in Synaplan first; call again with the same tool and arguments once it is approved (GET /api/v1/hub/approvals/{id} tells when).',
        tags: ['Hub'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['tool'],
            properties: [
                new OA\Property(property: 'tool', type: 'string', example: 'mcp__95__search'),
                new OA\Property(property: 'arguments', type: 'object', additionalProperties: true, example: ['query' => 'invoice 2026']),
            ],
        )),
        responses: [
            new HubCallResponse(200, 'The tool ran; isError tells whether the service reported an error'),
            new HubCallResponse(202, 'The call waits for the person\'s approval'),
            new HubCallResponse(403, 'Refused by the tool\'s permission, or the person rejected the call'),
            new HubCallResponse(404, 'No such tool for this client'),
            new HubCallResponse(422, 'Arguments too large'),
            new HubCallResponse(429, 'Too many calls (Retry-After)'),
            new HubCallResponse(502, 'The service could not be reached'),
            new HubCallResponse(504, 'The service did not answer in time'),
            new HubErrorResponse(400, 'The body is not a JSON object with a tool name and an arguments object'),
        ],
    )]
    public function call(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $refused = $this->refused($user);
        if (null !== $refused || !$user instanceof User) {
            return $refused ?? $this->unauthenticated();
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        $tool = is_array($payload) ? ($payload['tool'] ?? null) : null;
        $arguments = is_array($payload) ? ($payload['arguments'] ?? []) : null;
        if (!is_string($tool) || '' === trim($tool) || !is_array($arguments) || ([] !== $arguments && array_is_list($arguments))) {
            return $this->json(['success' => false, 'error' => 'Send {"tool": "<name>", "arguments": {…}}.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var array<string, mixed> $arguments */
        $result = $this->calls->call($user, $this->access->resolve($request, HubAccess::VIA_API), trim($tool), $arguments);
        $response = $this->json($result->toArray(), $result->httpStatus(), context: self::KEEP_EMPTY_MAPS);
        if (HubCallResult::RATE_LIMITED === $result->status) {
            $response->headers->set('Retry-After', (string) $result->retryAfter);
        }

        return $response;
    }

    #[Route('/approvals/{id}', name: 'approval', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/hub/approvals/{id}',
        summary: 'State of an approval a hub call asked for',
        tags: ['Hub'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer', example: 41))],
        responses: [
            new HubApprovalResponse(),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new HubErrorResponse(404, 'No hub approval with this id for this person, or the hub is switched off'),
        ],
    )]
    public function approval(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $refused = $this->refused($user);
        if (null !== $refused || !$user instanceof User) {
            return $refused ?? $this->unauthenticated();
        }
        $approval = $this->access->resolve($request, HubAccess::VIA_API)->any() ? $this->approvals->forOwner((int) $user->getId(), $id) : null;
        if (null === $approval) {
            return $this->json(['success' => false, 'error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(['success' => true, 'approval' => HubCallResult::approvalArray($approval)]);
    }

    #[Route('/sharing', name: 'sharing', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/hub/sharing',
        summary: 'The services the signed-in person may share through the hub',
        description: 'Browser session only: no API key or access token reaches it.',
        tags: ['Hub'],
        responses: [
            new HubServicesResponse(),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new HubErrorResponse(403, 'Not the browser session'),
            new HubErrorResponse(404, 'The hub is switched off on this installation'),
        ],
    )]
    public function sharing(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $refused = $this->refused($user) ?? $this->outsideSession($request);
        if (null !== $refused || !$user instanceof User) {
            return $refused ?? $this->unauthenticated();
        }

        return $this->json(['success' => true, 'services' => $this->services->list($user)]);
    }

    #[Route('/sharing/{kind}/{id}', name: 'share', requirements: ['kind' => 'mcp|custom', 'id' => '\d+'], methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/hub/sharing/{kind}/{id}',
        summary: 'Choose how much of one service the hub shares',
        description: 'off (default): not reachable. read: the tools the service declares read-only. all: every tool, each with its permission (auto, approve, block). Browser session only.',
        tags: ['Hub'],
        parameters: [
            new OA\Parameter(name: 'kind', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['mcp', 'custom'])),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer', example: 95)),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['level'],
            properties: [new OA\Property(property: 'level', type: 'string', enum: ['off', 'read', 'all'], example: 'read')],
        )),
        responses: [
            new HubServicesResponse(one: true),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new HubErrorResponse(403, 'Not the browser session'),
            new HubErrorResponse(404, 'Not one of the person\'s services, or the hub is switched off'),
            new HubErrorResponse(409, 'This service cannot be shared through the hub'),
            new HubErrorResponse(422, 'level must be off, read or all'),
        ],
    )]
    public function share(string $kind, int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        $refused = $this->refused($user) ?? $this->outsideSession($request);
        if (null !== $refused || !$user instanceof User) {
            return $refused ?? $this->unauthenticated();
        }
        $payload = json_decode($request->getContent() ?: '{}', true);
        $level = is_array($payload) && is_string($payload['level'] ?? null) ? HubLevel::tryFrom($payload['level']) : null;
        if (null === $level) {
            return $this->json(['success' => false, 'error' => 'level must be off, read or all'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            return $this->json(['success' => true, 'service' => $this->services->share($user, $kind, $id, $level)]);
        } catch (HubServiceNotFoundException) {
            return $this->json(['success' => false, 'error' => 'Not found'], Response::HTTP_NOT_FOUND);
        } catch (HubServiceNotShareableException $e) {
            return $this->json(['success' => false, 'error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    private function refused(?User $user): ?JsonResponse
    {
        if (!$user instanceof User) {
            return $this->unauthenticated();
        }

        return $this->toolsConfig->isHubEnabled((int) $user->getId())
            ? null
            : $this->json(['success' => false, 'error' => 'Not found'], Response::HTTP_NOT_FOUND);
    }

    /**
     * Choosing what is shared stays with the person in the browser, never a
     * client (defence in depth: no API key reaches these routes at all).
     */
    private function outsideSession(Request $request): ?JsonResponse
    {
        return $this->access->isBrowserSession($request)
            ? null
            : $this->json(['success' => false, 'error' => 'Choose what the hub shares in Synaplan itself.'], Response::HTTP_FORBIDDEN);
    }

    private function unauthenticated(): JsonResponse
    {
        return $this->json(['success' => false, 'error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
    }
}
