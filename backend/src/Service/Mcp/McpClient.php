<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Service\Egress\EgressCall;
use App\Service\Mcp\Notion\NotionActivityLog;
use App\Service\Mcp\Notion\NotionWriteGuard;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Outbound MCP client over Streamable HTTP (release-4.0 plan 09 §3.2; locked
 * transport decision — SSE-only transport is deprecated).
 *
 * One short-lived session per operation: `initialize` →
 * `notifications/initialized` → the actual request → best-effort session
 * DELETE. Servers that answer with `text/event-stream` are supported by
 * parsing the JSON-RPC response out of the SSE `data:` events.
 *
 * Guard rails (plan 09 §2): every target is {@see SsrfGuard}-checked, every
 * call is timeout-bounded ({@see McpClientConfig::nodeTimeoutSeconds}),
 * responses are size-capped, and every expected failure surfaces as
 * {@see McpClientException} — callers degrade gracefully, nothing hangs a
 * user turn.
 *
 * The one exception to the address guard is the built-in server of the
 * paired cloud ({@see OidcCloudMcp}): its address comes from this
 * installation's configuration, so it is checked under the operator rule and
 * the connection is pinned to the address that check accepted.
 */
final readonly class McpClient
{
    public const PROTOCOL_VERSION = '2025-11-25';

    /** Cap on a single JSON-RPC response body (tool results can be huge). */
    private const MAX_RESPONSE_BYTES = 524288; // 512 KiB

    /** Atlassian returns tools in pages of 50; the page reader is not on page one. */
    private const MAX_TOOL_LIST_PAGES = 20;

    private const MAX_ERROR_DETAIL_CHARS = 500;

    public function __construct(
        private HttpClientInterface $httpClient,
        private SsrfGuard $ssrfGuard,
        private EncryptionService $encryptionService,
        private McpClientConfig $config,
        private LoggerInterface $logger,
        private ?McpOAuthTokenProvider $oauthTokens = null,
        private ?NotionActivityLog $notionActivity = null,
        private ?OidcCloudMcp $oidcCloud = null,
        private ?HttpClientInterface $operatorHttpClient = null,
    ) {
    }

    /**
     * Discover the server's tools.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}>
     */
    public function listTools(McpServerConfig $server): array
    {
        $tools = [];
        $this->withSession($server, function (string $url, array $headers, array $pin) use (&$tools): array {
            $seen = [];
            $cursor = null;
            for ($page = 0; $page < self::MAX_TOOL_LIST_PAGES; ++$page) {
                $params = null !== $cursor ? ['cursor' => $cursor] : [];
                $listed = $this->request($url, $headers, 'tools/list', $params, $pin);
                foreach ((array) ($listed['tools'] ?? []) as $tool) {
                    if (!is_array($tool) || !is_string($tool['name'] ?? null) || isset($seen[$tool['name']])) {
                        continue;
                    }
                    $seen[$tool['name']] = true;
                    $tools[] = [
                        'name' => $tool['name'],
                        'description' => is_string($tool['description'] ?? null) ? $tool['description'] : '',
                        'inputSchema' => is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [],
                        // Spec tool annotations (readOnlyHint/destructiveHint/…) — the
                        // pull-only guard in McpFetchRunner refuses tools that declare
                        // themselves mutating (plan 09 §2.4).
                        'annotations' => is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [],
                    ];
                }
                $next = $listed['nextCursor'] ?? null;
                if (!is_string($next) || '' === $next || $next === $cursor) {
                    break;
                }
                $cursor = $next;
            }

            return ['tools' => $tools];
        });

        return $tools;
    }

    /**
     * Call one tool and return its result block.
     *
     * @param bool                 $contentDeletionApproved true only when a person approved this call
     *                                                      and its arguments delete content
     * @param array<string, mixed> $arguments
     *
     * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<mixed>}
     */
    public function callTool(McpServerConfig $server, string $tool, array $arguments, bool $contentDeletionApproved = false): array
    {
        // Last line of defence for every caller, also those outside the gate
        // (Notion app actions, linked-page readers): a tool the owner set to
        // Block never leaves.
        if ((new McpToolPermissions())->isBlockedByOwner($server, $tool)) {
            throw new McpClientException(sprintf('The tool "%s" is blocked in the permissions of %s. Nothing was sent.', $tool, $server->getName()));
        }
        $arguments = NotionWriteGuard::normalize($server->getUrl(), $tool, $arguments);
        // Arguments that delete content only leave after a person approved
        // this exact call.
        $deletion = NotionWriteGuard::contentDeletion($server->getUrl(), $tool, $arguments);
        if (null !== $deletion && !$contentDeletionApproved) {
            throw new McpClientException($deletion);
        }

        $result = $this->withSession(
            $server,
            fn (string $url, array $headers, array $pin): array => $this->request($url, $headers, 'tools/call', [
                'name' => $tool,
                'arguments' => (object) $arguments,
            ], $pin),
        );

        $content = [];
        foreach ((array) ($result['content'] ?? []) as $block) {
            if (is_array($block)) {
                $content[] = $block;
            }
        }

        $answer = [
            'content' => $content,
            'isError' => (bool) ($result['isError'] ?? false),
        ];
        $this->notionActivity?->recordToolCall($server, $tool, $arguments, $answer);
        // A tool with an output schema may put its data here and only a
        // summary into the text.
        if (is_array($result['structuredContent'] ?? null)) {
            $answer['structuredContent'] = $result['structuredContent'];
        }

        return $answer;
    }

    /**
     * Run one operation inside a fresh MCP session.
     *
     * @param callable(string, array<string, string>, array<string, string>): array<string, mixed> $operation
     *
     * @return array<string, mixed>
     */
    private function withSession(McpServerConfig $server, callable $operation): array
    {
        $url = trim($server->getUrl());
        if ($server->isOidc()) {
            return $this->withOidcSession($server, $url, $operation);
        }
        if ($this->ssrfGuard->isBlockedUrl($url)) {
            throw new McpClientException('MCP server URL is not allowed (private or invalid target)');
        }

        try {
            return $this->runSession($url, $this->requestHeaders($server), $operation);
        } catch (McpClientException $e) {
            if (401 !== $e->httpStatus || !$server->isOAuth() || null === $this->oauthTokens) {
                throw $e;
            }

            $this->oauthTokens->accessToken($server, forceRefresh: true);

            return $this->runSession($url, $this->requestHeaders($server), $operation);
        }
    }

    /**
     * The built-in server of the paired cloud: the operator's address, the
     * owner's own identity provider token. A refused token is renewed once;
     * no other credential is ever tried.
     *
     * @param callable(string, array<string, string>, array<string, string>): array<string, mixed> $operation
     *
     * @return array<string, mixed>
     */
    private function withOidcSession(McpServerConfig $server, string $url, callable $operation): array
    {
        $address = $this->oidcCloud?->pinnedAddress($server);
        if (null === $this->oidcCloud || null === $this->operatorHttpClient || null === $address) {
            throw new McpClientException(sprintf('%s is not set up on this installation, or its address is not allowed.', $server->getName()));
        }
        $host = strtolower(trim((string) parse_url($url, \PHP_URL_HOST), '[]'));
        $pin = [$host => $address];

        try {
            return $this->runSession($url, $this->oidcHeaders($this->oidcCloud->bearer($server)), $operation, $pin);
        } catch (McpClientException $e) {
            if (401 !== $e->httpStatus) {
                throw $e;
            }
        }

        try {
            return $this->runSession($url, $this->oidcHeaders($this->oidcCloud->bearer($server, renew: true)), $operation, $pin);
        } catch (McpClientException $e) {
            if (401 !== $e->httpStatus) {
                throw $e;
            }

            // For the operator: a token that is fresh and still refused usually
            // lacks the MCP server's resource address in its audience.
            $this->logger->warning('McpClient: the paired cloud MCP server refused a renewed identity provider token', [
                'server_id' => $server->getId(),
            ]);

            throw new McpClientException(sprintf('%s did not accept your sign-in. Sign in again and repeat the request.', $server->getName()), 0, $e, 401);
        }
    }

    /**
     * $pin is host => address for the operator's own server and empty for an
     * address a person typed ({@see send()}).
     *
     * @param array<string, string>                                                                $headers
     * @param callable(string, array<string, string>, array<string, string>): array<string, mixed> $operation
     * @param array<string, string>                                                                $pin
     *
     * @return array<string, mixed>
     */
    private function runSession(string $url, array $headers, callable $operation, array $pin = []): array
    {
        // 1. initialize — negotiates the session; the server may hand back a
        //    session id header every subsequent request must carry.
        $initResponse = $this->post($url, $headers, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'synaplan-mcp-client', 'version' => '1.0'],
            ],
        ], $pin);
        $this->decodeRpcResult($initResponse);

        $sessionId = $initResponse->getHeaders(false)['mcp-session-id'][0] ?? null;
        if (is_string($sessionId) && '' !== $sessionId) {
            $headers['Mcp-Session-Id'] = $sessionId;
        }

        try {
            // 2. initialized notification (no response expected).
            $this->post($url, $headers, [
                'jsonrpc' => '2.0',
                'method' => 'notifications/initialized',
            ], $pin)->getStatusCode();

            // 3. The actual operation.
            return $operation($url, $headers, $pin);
        } finally {
            // 4. Best-effort session teardown.
            if (isset($headers['Mcp-Session-Id'])) {
                try {
                    $this->send('DELETE', $url, ['headers' => $headers, 'timeout' => 5], $pin)->getStatusCode();
                } catch (\Throwable) {
                    // Session cleanup is cosmetic — the server expires it anyway.
                }
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function requestHeaders(McpServerConfig $server): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => self::PROTOCOL_VERSION,
        ];

        if ($server->isOAuth()) {
            if (null === $this->oauthTokens) {
                throw new McpClientException('OAuth sign-in is not available');
            }
            $headers['Authorization'] = 'Bearer '.$this->oauthTokens->accessToken($server);

            return $headers;
        }

        if (McpServerConfig::AUTH_MODE_NONE === $server->getAuthMode()) {
            return $headers;
        }

        $authHeader = trim($server->getAuthHeader());
        if ('' !== $authHeader && $server->hasAuthToken()) {
            $headers[$authHeader] = $server->getDecryptedAuthToken($this->encryptionService);
        }

        return $headers;
    }

    /**
     * @return array<string, string>
     */
    private function oidcHeaders(string $bearer): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => self::PROTOCOL_VERSION,
            'Authorization' => 'Bearer '.$bearer,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $params
     * @param array<string, string> $pin
     *
     * @return array<string, mixed>
     */
    private function request(string $url, array $headers, string $method, array $params, array $pin = []): array
    {
        $response = $this->post($url, $headers, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => $method,
            'params' => [] === $params ? new \stdClass() : $params,
        ], $pin);

        return $this->decodeRpcResult($response);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $payload
     * @param array<string, string> $pin
     */
    private function post(string $url, array $headers, array $payload, array $pin = []): ResponseInterface
    {
        try {
            return $this->send('POST', $url, [
                'headers' => $headers,
                'json' => $payload,
                'timeout' => $this->config->nodeTimeoutSeconds(),
                'max_redirects' => 0,
            ], $pin);
        } catch (\Throwable $e) {
            throw new McpClientException('MCP request failed: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * An address a person typed goes through the client that refuses private
     * networks and is marked as typed for the egress policy. The operator's
     * own server (a pin is given) goes through the plain client, pinned to
     * the address {@see OidcCloudMcp::pinnedAddress()} accepted.
     *
     * @param array<string, mixed>  $options
     * @param array<string, string> $pin
     */
    private function send(string $method, string $url, array $options, array $pin): ResponseInterface
    {
        if ([] === $pin || null === $this->operatorHttpClient) {
            return $this->httpClient->request($method, $url, EgressCall::typed($options));
        }
        // A host that is its own address needs no pin.
        $resolve = array_filter($pin, static fn (string $address, string $host): bool => $address !== $host, \ARRAY_FILTER_USE_BOTH);

        return $this->operatorHttpClient->request($method, $url, $options + ['max_redirects' => 0, 'resolve' => $resolve]);
    }

    /**
     * Decode a JSON-RPC response body (plain JSON or SSE-framed) into its
     * `result` object; JSON-RPC errors become exceptions.
     *
     * @return array<string, mixed>
     */
    private function decodeRpcResult(ResponseInterface $response): array
    {
        try {
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (\Throwable $e) {
            throw new McpClientException('MCP response could not be read: '.$e->getMessage(), 0, $e);
        }

        if ($status >= 400) {
            throw new McpClientException($this->httpErrorMessage($status, $body), httpStatus: $status);
        }
        if ('' === trim($body)) {
            // Notifications legitimately return 202/empty bodies.
            return [];
        }
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new McpClientException('MCP response exceeds the size limit');
        }

        $contentType = strtolower($response->getHeaders(false)['content-type'][0] ?? '');
        if (str_contains($contentType, 'text/event-stream')) {
            $body = $this->extractLastSseData($body);
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new McpClientException('MCP server returned invalid JSON');
        }

        if (isset($decoded['error']) && is_array($decoded['error'])) {
            $error = $decoded['error'];
            $message = is_string($error['message'] ?? null) ? $error['message'] : 'unknown error';
            // A server that refuses arguments often names the field in `data`.
            $data = $error['data'] ?? null;
            $detail = is_string($data) ? trim($data) : (is_array($data) && [] !== $data ? (string) json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) : '');
            if ('' !== $detail && !str_contains($message, $detail)) {
                $message .= ': '.mb_substr($detail, 0, self::MAX_ERROR_DETAIL_CHARS);
            }
            $this->logger->info('McpClient: JSON-RPC error from server', ['error' => $error]);
            $code = is_int($error['code'] ?? null) ? $error['code'] : null;
            // Refused arguments reach the model as the server worded them.
            throw new McpClientException(McpClientException::INVALID_PARAMS === $code ? $message : 'MCP server error: '.$message, rpcCode: $code);
        }

        $result = $decoded['result'] ?? [];

        return is_array($result) ? $result : [];
    }

    /**
     * Pull the last JSON payload out of an SSE-framed response — the
     * Streamable HTTP transport delivers the JSON-RPC response as the final
     * `data:` event of the stream.
     */
    private function extractLastSseData(string $body): string
    {
        $last = '';
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $last = trim(substr($line, 5));
            }
        }

        if ('' === $last) {
            throw new McpClientException('MCP server returned an empty event stream');
        }

        return $last;
    }

    private function httpErrorMessage(int $status, string $body): string
    {
        $excerpt = '';
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $err = is_string($decoded['error'] ?? null) ? $decoded['error'] : '';
            $desc = is_string($decoded['error_description'] ?? null) ? $decoded['error_description'] : '';
            if ('' === $desc && is_string($decoded['message'] ?? null)) {
                $desc = $decoded['message'];
            }
            $excerpt = trim('' !== $err && '' !== $desc ? $err.': '.$desc : ($err.$desc));
        }
        if ('' === $excerpt && '' !== trim($body)) {
            $excerpt = mb_substr(preg_replace('/\s+/', ' ', trim($body)) ?? trim($body), 0, 180);
        }

        return '' !== $excerpt
            ? sprintf('MCP server answered HTTP %d (%s)', $status, $excerpt)
            : sprintf('MCP server answered HTTP %d', $status);
    }
}
