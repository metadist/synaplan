<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Model\Mcp\McpToolUi;
use App\Service\Egress\EgressCall;
use App\Service\Mcp\Apps\McpUiResourceParser;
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
 * Views (MCP Apps): with `$views` the server is told, in `initialize` and in
 * the `_meta` of every request, that Synaplan shows its views; otherwise the
 * request says it shows none. A stateless server never sees `initialize`
 * again and reads only the `_meta`.
 *
 * The one exception to the address guard is the built-in server of the
 * paired cloud ({@see OidcCloudMcp}): its address comes from this
 * installation's configuration, so it is checked under the operator rule and
 * the connection is pinned to the address that check accepted.
 */
final readonly class McpClient
{
    public const PROTOCOL_VERSION = '2025-11-25';

    public const UI_EXTENSION = 'io.modelcontextprotocol/ui';
    public const CLIENT_CAPABILITIES_META = 'io.modelcontextprotocol/clientCapabilities';

    /** Atlassian returns tools in pages of 50; the page reader is not on page one. */
    private const MAX_LIST_PAGES = 20;

    /**
     * Values kept from all pages of one list together. OpenCloud's 57 tools
     * keep about 1,400; this leaves room for some 2,000 tools.
     */
    private const MAX_LISTED_VALUES = 50_000;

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
        private McpResponseCap $responseCap = new McpResponseCap(),
    ) {
    }

    /**
     * Discover the server's tools. `ui` is there only for a tool that says
     * something about views.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>, ui?: array{resourceUri: string|null, visibility: list<string>}}>
     */
    public function listTools(McpServerConfig $server, bool $views = false): array
    {
        /** @var list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>, ui?: array{resourceUri: string|null, visibility: list<string>}}> $tools */
        $tools = $this->withSession(
            $server,
            $views,
            fn (string $url, array $headers, array $pin): array => ['items' => $this->listAll($url, $headers, 'tools/list', 'tools', 'name', self::toolEntry(...), $views, $pin)],
        )['items'];

        return $tools;
    }

    /**
     * The server's resources, every page.
     *
     * @return list<array{uri: string, name: string, mimeType: string, meta: array<string, mixed>}>
     */
    public function listResources(McpServerConfig $server, bool $views = false): array
    {
        /** @var list<array{uri: string, name: string, mimeType: string, meta: array<string, mixed>}> $resources */
        $resources = $this->withSession(
            $server,
            $views,
            fn (string $url, array $headers, array $pin): array => ['items' => $this->listAll($url, $headers, 'resources/list', 'resources', 'uri', self::resourceEntry(...), $views, $pin)],
        )['items'];

        return $resources;
    }

    /**
     * Read one resource of this server and return its `contents` unchanged.
     * {@see McpUiResourceParser} reads a view out of them.
     *
     * @return list<array<string, mixed>>
     */
    public function readResource(McpServerConfig $server, string $uri, bool $views = false): array
    {
        if ('' === trim($uri)) {
            throw new McpClientException('A resource address is required.');
        }
        $result = $this->withSession(
            $server,
            $views,
            fn (string $url, array $headers, array $pin): array => $this->request($url, $headers, 'resources/read', ['uri' => $uri], $views, $pin),
        );

        $contents = [];
        foreach ((array) ($result['contents'] ?? []) as $item) {
            if (is_array($item)) {
                $contents[] = $item;
            }
        }

        return $contents;
    }

    /**
     * Call one tool and return its result block.
     *
     * `meta` is the result's `_meta`, for the tool's view only. It never
     * reaches a model.
     *
     * @param bool                 $contentDeletionApproved true only when a person approved this call
     *                                                      and its arguments delete content
     * @param array<string, mixed> $arguments
     *
     * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<mixed>, meta?: array<string, mixed>}
     */
    public function callTool(McpServerConfig $server, string $tool, array $arguments, bool $contentDeletionApproved = false, bool $views = false): array
    {
        // Last line of defence for every caller, also those outside the gate
        // (Notion app actions, linked-page readers): a tool the owner set to
        // Block never leaves.
        if ((new McpToolPermissions())->isBlockedByOwner($server, $tool)) {
            throw new McpClientException(sprintf('The tool "%s" is blocked in the permissions of %s. Nothing was sent.', $tool, $server->getName()));
        }
        // While the MCP client is off for the connection's owner (admin field
        // MCP_CLIENT_ENABLED), no call leaves, also for a caller that still
        // holds a tool list from before.
        if (!$this->config->isClientEnabled($server->getUserId())) {
            throw new McpClientException(sprintf('The MCP client is turned off, so %s was not called. Nothing was sent.', $server->getName()));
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
            $views,
            fn (string $url, array $headers, array $pin): array => $this->request($url, $headers, 'tools/call', [
                'name' => $tool,
                'arguments' => (object) $arguments,
            ], $views, $pin),
        );
        // Callers read a result's text as JSON once more; only media may be
        // larger than the result a view gets.
        if (McpResponseCap::resultTextBytes($result) > $this->responseCap->resultBytes()) {
            throw new McpClientException('MCP tool result exceeds the size limit');
        }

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
        if (is_array($result['_meta'] ?? null) && [] !== $result['_meta']) {
            $answer['meta'] = $result['_meta'];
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
    private function withSession(McpServerConfig $server, bool $views, callable $operation): array
    {
        $url = trim($server->getUrl());
        if ($server->isOidc()) {
            return $this->withOidcSession($server, $url, $views, $operation);
        }
        if ($this->ssrfGuard->isBlockedUrl($url)) {
            throw new McpClientException('MCP server URL is not allowed (private or invalid target)');
        }

        try {
            return $this->runSession($url, $this->requestHeaders($server), $views, $operation);
        } catch (McpClientException $e) {
            if (401 !== $e->httpStatus || !$server->isOAuth() || null === $this->oauthTokens) {
                throw $e;
            }

            $this->oauthTokens->accessToken($server, forceRefresh: true);

            return $this->runSession($url, $this->requestHeaders($server), $views, $operation);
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
    private function withOidcSession(McpServerConfig $server, string $url, bool $views, callable $operation): array
    {
        $address = $this->oidcCloud?->pinnedAddress($server);
        if (null === $this->oidcCloud || null === $this->operatorHttpClient || null === $address) {
            throw new McpClientException(sprintf('%s is not set up on this installation, or its address is not allowed.', $server->getName()));
        }
        $host = strtolower(trim((string) parse_url($url, \PHP_URL_HOST), '[]'));
        $pin = [$host => $address];

        try {
            return $this->runSession($url, $this->oidcHeaders($this->oidcCloud->bearer($server)), $views, $operation, $pin);
        } catch (McpClientException $e) {
            if (401 !== $e->httpStatus) {
                throw $e;
            }
        }

        try {
            return $this->runSession($url, $this->oidcHeaders($this->oidcCloud->bearer($server, renew: true)), $views, $operation, $pin);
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
    private function runSession(string $url, array $headers, bool $views, callable $operation, array $pin = []): array
    {
        // 1. initialize — negotiates the session; the server may hand back a
        //    session id header every subsequent request must carry.
        $initResponse = $this->post($url, $headers, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => $this->capabilities($views),
                'clientInfo' => ['name' => 'synaplan-mcp-client', 'version' => '1.0'],
            ],
        ], $pin);
        $this->decodeRpcResult($initResponse, 'initialize');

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
    private function request(string $url, array $headers, string $method, array $params, bool $views, array $pin = []): array
    {
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $params['_meta'] = [self::CLIENT_CAPABILITIES_META => $this->capabilities($views)] + $meta;
        $response = $this->post($url, $headers, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => $method,
            'params' => $params,
        ], $pin);

        return $this->decodeRpcResult($response, $method);
    }

    /**
     * Every page of a paginated list (`tools/list`, `resources/list`). Each
     * item is mapped as its page arrives, so only what is kept stays in
     * memory, and the list stops at MAX_LISTED_VALUES kept values.
     *
     * @param array<string, string>                                       $headers
     * @param callable(array<string, mixed>): (array<string, mixed>|null) $map     null drops the item
     * @param array<string, string>                                       $pin
     *
     * @return list<array<string, mixed>>
     */
    private function listAll(string $url, array $headers, string $method, string $key, string $idKey, callable $map, bool $views, array $pin): array
    {
        $items = [];
        $seen = [];
        $values = 0;
        $cursor = null;
        for ($page = 0; $page < self::MAX_LIST_PAGES; ++$page) {
            $params = null !== $cursor ? ['cursor' => $cursor] : [];
            $listed = $this->request($url, $headers, $method, $params, $views, $pin);
            foreach ((array) ($listed[$key] ?? []) as $item) {
                $entry = is_array($item) ? $map($item) : null;
                $id = $entry[$idKey] ?? null;
                if (null === $entry || !is_string($id) || isset($seen[$id])) {
                    continue;
                }
                $values += count($entry, \COUNT_RECURSIVE);
                if ($values > self::MAX_LISTED_VALUES) {
                    $this->logger->warning('McpClient: a list kept more values than allowed and was cut', ['method' => $method, 'kept' => count($items)]);

                    return $items;
                }
                $seen[$id] = true;
                $items[] = $entry;
            }
            unset($listed[$key]);
            $next = $listed['nextCursor'] ?? null;
            if (!is_string($next) || '' === $next || $next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $tool
     *
     * @return array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>, ui?: array{resourceUri: string|null, visibility: list<string>}}|null
     */
    private static function toolEntry(array $tool): ?array
    {
        if (!is_string($tool['name'] ?? null)) {
            return null;
        }
        $entry = [
            'name' => $tool['name'],
            'description' => is_string($tool['description'] ?? null) ? $tool['description'] : '',
            'inputSchema' => is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [],
            // Spec tool annotations (readOnlyHint/destructiveHint/…) — the
            // pull-only guard in McpFetchRunner refuses tools that declare
            // themselves mutating (plan 09 §2.4).
            'annotations' => is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [],
        ];
        $ui = McpToolUi::fromToolMeta($tool['_meta'] ?? null);
        if (null !== $ui) {
            $entry['ui'] = $ui->toArray();
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $resource
     *
     * @return array{uri: string, name: string, mimeType: string, meta: array<string, mixed>}|null
     */
    private static function resourceEntry(array $resource): ?array
    {
        if (!is_string($resource['uri'] ?? null)) {
            return null;
        }

        return [
            'uri' => $resource['uri'],
            'name' => is_string($resource['name'] ?? null) ? $resource['name'] : '',
            'mimeType' => is_string($resource['mimeType'] ?? null) ? $resource['mimeType'] : '',
            'meta' => is_array($resource['_meta'] ?? null) ? $resource['_meta'] : [],
        ];
    }

    /**
     * The client capabilities: the views extension, or nothing.
     *
     * @return array{extensions: array<string, array{mimeTypes: list<string>}>}|\stdClass
     */
    private function capabilities(bool $views): array|\stdClass
    {
        if (!$views) {
            return new \stdClass();
        }

        return ['extensions' => [self::UI_EXTENSION => ['mimeTypes' => [McpUiResourceParser::MIME_TYPE]]]];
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
    private function decodeRpcResult(ResponseInterface $response, string $method): array
    {
        $maxBytes = $this->responseCap->bytesFor($method);
        try {
            $status = $response->getStatusCode();
            // A declared length over the cap is refused before the body is read.
            $length = $status < 400 ? ($response->getHeaders(false)['content-length'][0] ?? null) : null;
            if (is_numeric($length) && (int) $length > $maxBytes) {
                throw new McpClientException('MCP response exceeds the size limit');
            }
            $body = $response->getContent(false);
        } catch (McpClientException $e) {
            throw $e;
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
        if (strlen($body) > $maxBytes) {
            throw new McpClientException('MCP response exceeds the size limit');
        }

        $contentType = strtolower($response->getHeaders(false)['content-type'][0] ?? '');
        if (str_contains($contentType, 'text/event-stream')) {
            $body = $this->extractLastSseData($body);
        }
        if (!McpResponseCap::structureWithin($body, $this->responseCap->structureBytesFor($method))) {
            throw new McpClientException('MCP response has too many values to read');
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
        // Searched from the end, so a stream of many short lines is never
        // split into an array.
        $start = strrpos($body, "\ndata:");
        $start = false !== $start ? $start + 1 : (str_starts_with($body, 'data:') ? 0 : null);
        $last = '';
        if (null !== $start) {
            $end = strpos($body, "\n", $start);
            $last = trim(substr($body, $start + 5, false === $end ? null : $end - $start - 5));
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
