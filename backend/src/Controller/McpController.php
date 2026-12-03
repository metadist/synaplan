<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ApiKey;
use App\Entity\DesktopDevice;
use App\Entity\User;
use App\Mcp\McpAnonymousAccess;
use App\Mcp\McpHubTools;
use App\Mcp\McpServerFactory;
use App\Repository\DesktopDeviceRepository;
use App\Service\Http\ClientAddress;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtocolVersionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Model Context Protocol (MCP) server endpoint.
 *
 * Exposes Synaplan capabilities to external MCP hosts (Claude, Cursor, …) over
 * the spec's Streamable HTTP transport. API key or OIDC bearer authenticates
 * a user when one is presented. `initialize` and `tools/list` are public so a
 * registry can read the tool catalog (rate limited per client IP); every
 * other method without a user is rejected with 401 and the RFC 9728 challenge.
 *
 * @see https://modelcontextprotocol.io/specification/2025-11-25/basic/transports/streamable-http
 */
class McpController extends AbstractController
{
    /** @var list<string> */
    private array $extraAllowedHosts;

    public function __construct(
        private readonly McpServerFactory $serverFactory,
        private readonly DesktopDeviceRepository $desktopDeviceRepository,
        private readonly LoggerInterface $logger,
        private readonly string $appUrl,
        private readonly string $oidcDiscoveryUrl,
        private readonly McpAnonymousAccess $anonymousAccess,
        private readonly RateLimiterFactoryInterface $mcpDiscoveryAnonLimiter,
        string $mcpAllowedHosts,
        private readonly McpHubTools $hubTools,
    ) {
        $this->extraAllowedHosts = array_values(array_filter(array_map(
            'trim',
            explode(',', $mcpAllowedHosts),
        )));
    }

    #[Route('/mcp', name: 'mcp_endpoint', methods: ['POST', 'DELETE', 'OPTIONS'])]
    public function endpoint(Request $request, #[CurrentUser] ?User $user): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return new Response('', Response::HTTP_NO_CONTENT, ['Allow' => 'POST, DELETE, OPTIONS']);
        }

        if (!$user instanceof User) {
            if (!$this->anonymousAccess->allows($request)) {
                return $this->unauthorized();
            }

            $limit = $this->mcpDiscoveryAnonLimiter->create(ClientAddress::resolve($request) ?? 'unknown')->consume();
            if (!$limit->isAccepted()) {
                return $this->tooManyRequests($limit->getRetryAfter());
            }
        }

        $transport = new StreamableHttpTransport(
            $this->toPsrRequest($request),
            null,
            null,
            $this->logger,
            [
                new ProtocolVersionMiddleware(),
                new DnsRebindingProtectionMiddleware($this->allowedHosts()),
            ],
        );

        try {
            $psrResponse = $this->serverFor($user, $request)->run($transport);
        } catch (\InvalidArgumentException $e) {
            // A malformed / unknown `Mcp-Session-Id` makes the SDK throw while
            // parsing the header (Uuid::fromString) instead of producing a
            // JSON-RPC response. Mirror the SDK's expired-session behaviour and
            // return a clean -32600 error rather than a raw 500. Only convert
            // when a session header is actually present so genuine failures
            // still surface as errors.
            if ('' === $request->headers->get('Mcp-Session-Id', '')) {
                throw $e;
            }

            $this->logger->info('MCP request rejected: invalid or unknown session id.', ['exception' => $e]);

            return $this->sessionErrorResponse();
        }

        return $this->toSymfonyResponse($psrResponse);
    }

    private function serverFor(?User $user, Request $request): Server
    {
        if ($user instanceof User) {
            return $this->serverFactory->build($user, $this->resolveDesktopDevice($request), $this->hubTools->sessionFor($request));
        }

        return $this->serverFactory->buildDiscovery();
    }

    /**
     * If this MCP request was authenticated by an API key that backs a paired
     * computer, resolve that device so the factory can expose the desktop
     * check-in tools. OIDC-bearer and non-desktop key requests resolve to null.
     */
    private function resolveDesktopDevice(Request $request): ?DesktopDevice
    {
        $apiKey = $request->attributes->get('api_key');
        if (!$apiKey instanceof ApiKey || null === $apiKey->getId()) {
            return null;
        }

        return $this->desktopDeviceRepository->findByApiKeyId((int) $apiKey->getId());
    }

    /**
     * JSON-RPC error mirroring the SDK response for an expired/deleted session.
     */
    private function sessionErrorResponse(): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => '',
            'error' => [
                'code' => -32600,
                'message' => 'Session not found or has expired.',
            ],
        ]);
    }

    /**
     * RFC 9728 OAuth 2.0 Protected Resource Metadata.
     *
     * Lets MCP clients discover which authorization server protects this MCP
     * resource. The path-suffix form (`/.well-known/oauth-protected-resource/mcp`)
     * is the canonical one referenced by the `WWW-Authenticate` challenge; the
     * bare form is kept as a convenience fallback.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc9728
     */
    #[Route('/.well-known/oauth-protected-resource/mcp', name: 'mcp_protected_resource_metadata', methods: ['GET'])]
    #[Route('/.well-known/oauth-protected-resource', name: 'mcp_protected_resource_metadata_root', methods: ['GET'])]
    public function protectedResourceMetadata(): JsonResponse
    {
        $metadata = [
            'resource' => rtrim($this->appUrl, '/').'/mcp',
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => ['mcp:tools'],
        ];

        $issuer = $this->oidcIssuer();
        if (null !== $issuer) {
            $metadata['authorization_servers'] = [$issuer];
        }

        return new JsonResponse($metadata);
    }

    private function unauthorized(): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'Authentication required', 'code' => 'UNAUTHENTICATED'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => $this->wwwAuthenticate()],
        );
    }

    private function tooManyRequests(\DateTimeImmutable $retryAfter): JsonResponse
    {
        return new JsonResponse(
            ['error' => 'Too many requests', 'code' => 'RATE_LIMITED'],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) max(1, $retryAfter->getTimestamp() - time())],
        );
    }

    private function wwwAuthenticate(): string
    {
        return \sprintf(
            'Bearer resource_metadata="%s"',
            rtrim($this->appUrl, '/').'/.well-known/oauth-protected-resource/mcp',
        );
    }

    private function toPsrRequest(Request $request): ServerRequest
    {
        return new ServerRequest(
            $request->getMethod(),
            $request->getUri(),
            $this->normalizeHeaders($request->headers->all()),
            $request->getContent(),
            $request->getProtocolVersion() ?? '1.1',
            $request->server->all(),
        );
    }

    private function toSymfonyResponse(ResponseInterface $psrResponse): Response
    {
        $contentType = $psrResponse->getHeaderLine('Content-Type');
        $isEventStream = str_contains(strtolower($contentType), 'text/event-stream');

        $response = $isEventStream
            ? $this->toStreamedResponse($psrResponse)
            : new Response((string) $psrResponse->getBody(), $psrResponse->getStatusCode());

        foreach ($psrResponse->getHeaders() as $name => $values) {
            $response->headers->set($name, $values);
        }

        return $response;
    }

    /**
     * Bridge an SSE PSR-7 response to a Symfony {@see StreamedResponse} so the
     * Streamable HTTP transport keeps streaming instead of buffering the whole
     * `text/event-stream` body (which would block until EOF).
     */
    private function toStreamedResponse(ResponseInterface $psrResponse): StreamedResponse
    {
        return new StreamedResponse(static function () use ($psrResponse): void {
            $body = $psrResponse->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }

            while (!$body->eof()) {
                echo $body->read(8192);
                flush();
            }
        }, $psrResponse->getStatusCode());
    }

    /**
     * @param array<string, array<int, string|null>> $headers
     *
     * @return array<string, list<string>>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $values) {
            $clean = array_values(array_filter(
                $values,
                static fn ($v): bool => null !== $v,
            ));
            if ([] !== $clean) {
                $normalized[$name] = $clean;
            }
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        $hosts = ['localhost', '127.0.0.1', '[::1]'];

        $appHost = parse_url($this->appUrl, \PHP_URL_HOST);
        if (\is_string($appHost) && '' !== $appHost) {
            $hosts[] = $appHost;
        }

        return array_values(array_unique([...$hosts, ...$this->extraAllowedHosts]));
    }

    private function oidcIssuer(): ?string
    {
        $url = trim($this->oidcDiscoveryUrl);
        if ('' === $url) {
            return null;
        }

        $suffix = '/.well-known/openid-configuration';
        if (str_ends_with($url, $suffix)) {
            $url = substr($url, 0, -\strlen($suffix));
        }

        return rtrim($url, '/');
    }
}
