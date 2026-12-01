<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\McpServerConfigRepository;
use App\Service\OAuth\BrowserBoundState;
use App\Service\OAuth\OAuthClient;
use App\Service\OAuth\OAuthException;
use App\Service\OAuth\OAuthProviderConfig;
use App\Service\Security\EncryptionService;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

/**
 * Interactive OAuth for an outbound MCP server (Notion, Higgsfield, …).
 *
 * Mirrors {@see \App\Service\OAuth\OAuthConsentService}: the PKCE verifier
 * stays on the server, and the signed state carries `owner_id` + `server_id`
 * so the callback does not need the SameSite=Strict auth cookie, and only the
 * browser that started the sign-in can finish it.
 */
final readonly class McpOAuthConsentService
{
    public const PROVIDER = 'mcp';

    private const VERIFIER_CACHE_PREFIX = 'mcp_oauth_pkce_';
    private const VERIFIER_TTL_SECONDS = 600;
    private const ADDRESS_CHANGED = 'The server address changed during sign-in. Please start again.';

    /** Where the browser returns when the caller does not name a page. */
    public const DEFAULT_RETURN = '/channels/mcp';

    /** @var list<string> */
    public const ALLOWED_RETURN_TO = ['/apps/notion', '/apps/mcp'];

    public function __construct(
        private McpClientConfig $config,
        private McpOAuthDiscovery $discovery,
        private McpOAuthRegistration $registration,
        private OAuthClient $oauth,
        private BrowserBoundState $state,
        private McpServerConfigRepository $servers,
        private EncryptionService $encryption,
        private CacheItemPoolInterface $cache,
        private LoggerInterface $logger,
        private string $appUrl,
    ) {
    }

    public function redirectUri(): string
    {
        return rtrim($this->appUrl, '/').'/api/v1/mcp-servers/oauth/callback';
    }

    /**
     * Discover + register (idempotent) and return the consent URL.
     *
     * @throws McpOAuthException
     */
    public function start(McpServerConfig $server, int $ownerId, ?string $returnTo = null): string
    {
        if (!$this->config->isOAuthConnectorsEnabled()) {
            throw new McpOAuthException('Connecting with a sign-in is disabled by an administrator', McpOAuthFailure::Disabled);
        }
        if ($server->getUserId() !== $ownerId) {
            throw new McpOAuthException('Server not found');
        }
        // The built-in server of the paired cloud signs in with the person's
        // identity provider token. A consent would turn it into another kind of row.
        if ($server->isOidc()) {
            throw new McpOAuthException('This connection is set up by your administrator and needs no sign-in');
        }
        if (!$this->config->isClientEnabled($ownerId)) {
            throw new McpOAuthException('Calls to MCP servers are turned off', McpOAuthFailure::CallsOff);
        }

        $startUrl = $server->getUrl();
        $discovered = $this->discovery->discover($startUrl);
        $existing = $server->getDecryptedOAuthState($this->encryption);

        // A server that now names another resource or authorization server
        // starts from scratch: tokens from the old one never carry over.
        if ($existing->resource !== $discovered->resource
            || $existing->authorizationEndpoint !== $discovered->authorizationEndpoint
            || $existing->tokenEndpoint !== $discovered->tokenEndpoint
        ) {
            $existing = new McpOAuthState();
        }

        $clientId = $existing->clientId;
        $supportsRefresh = $existing->supportsRefresh;
        $needsRegister = '' === $clientId;

        if ($needsRegister) {
            $registered = $this->registration->register(
                $discovered->registrationEndpoint,
                $this->redirectUri(),
                rtrim($this->appUrl, '/'),
                $discovered->scopes,
            );
            $clientId = $registered['client_id'];
            $supportsRefresh = $discovered->supportsRefreshGrant && $registered['supports_refresh'];
        }

        $state = new McpOAuthState(
            resource: $discovered->resource,
            authorizationEndpoint: $discovered->authorizationEndpoint,
            tokenEndpoint: $discovered->tokenEndpoint,
            registrationEndpoint: $discovered->registrationEndpoint,
            clientId: $clientId,
            scopes: $discovered->scopes,
            accessToken: $existing->accessToken,
            refreshToken: $existing->refreshToken,
            expiresAt: $existing->expiresAt,
            status: $existing->status,
            supportsRefresh: $supportsRefresh,
        );
        $encrypted = McpServerConfig::encryptOAuthState($state, $this->encryption, $server->getUserId());
        if (!$this->servers->storeOAuthStateAt($server, $startUrl, $encrypted, startingSignIn: true)) {
            throw new McpOAuthException(self::ADDRESS_CHANGED, McpOAuthFailure::ServerChanged);
        }

        $verifier = $this->oauth->generateCodeVerifier();
        $nonce = bin2hex(random_bytes(16));

        $item = $this->cache->getItem($this->verifierKey($nonce));
        $item->set([
            'verifier' => $verifier,
            'owner_id' => $ownerId,
            'server_id' => $server->getId(),
            'server_url' => $startUrl,
            'issuer' => $discovered->issuer,
        ]);
        $item->expiresAfter(self::VERIFIER_TTL_SECONDS);
        $this->cache->save($item);

        $extra = [
            'owner_id' => $ownerId,
            'server_id' => $server->getId(),
            'pkce_nonce' => $nonce,
        ];
        if (in_array($returnTo, self::ALLOWED_RETURN_TO, true)) {
            $extra['return_to'] = $returnTo;
        }

        $signed = $this->state->generateState(self::PROVIDER, $extra);

        $provider = $this->toProviderConfig($state);

        return $this->oauth->authorizationUrl($provider, $signed, $this->oauth->codeChallenge($verifier));
    }

    /**
     * @throws McpOAuthException
     * @throws OAuthException
     */
    public function complete(string $code, string $stateToken, ?string $issuer = null): McpServerConfig
    {
        if (!$this->config->isOAuthConnectorsEnabled()) {
            throw new McpOAuthException('Connecting with a sign-in is disabled by an administrator', McpOAuthFailure::Disabled);
        }

        $payload = $this->state->validateState($stateToken, self::PROVIDER);
        if (null === $payload) {
            throw new McpOAuthException('The sign-in link is invalid or has expired. Please start again.', McpOAuthFailure::Expired);
        }

        $ownerId = is_numeric($payload['owner_id'] ?? null) ? (int) $payload['owner_id'] : 0;
        $serverId = is_numeric($payload['server_id'] ?? null) ? (int) $payload['server_id'] : 0;
        $nonce = is_string($payload['pkce_nonce'] ?? null) ? $payload['pkce_nonce'] : '';
        if ($ownerId <= 0 || $serverId <= 0 || '' === $nonce) {
            throw new McpOAuthException('The sign-in link is incomplete. Please start again.', McpOAuthFailure::Expired);
        }

        $pending = $this->consumeVerifier($nonce, $ownerId, $serverId);
        $server = $this->servers->findByIdAndUser($serverId, $ownerId);
        if (null === $server) {
            throw new McpOAuthException('Server not found');
        }
        if (!$server->isOAuth()) {
            throw new McpOAuthException('This server no longer uses sign-in. Please start again.', McpOAuthFailure::ServerChanged);
        }
        if (!$server->hasAddress($pending['server_url'])) {
            throw new McpOAuthException(self::ADDRESS_CHANGED, McpOAuthFailure::ServerChanged);
        }
        $verifier = $pending['verifier'];

        $oauthState = $server->getDecryptedOAuthState($this->encryption);
        // RFC 9207: an answer that names another issuer is not ours to redeem.
        if (null !== $issuer && $issuer !== $pending['issuer']) {
            throw new McpOAuthException('The sign-in answer came from a different authorization server. Please start again.', McpOAuthFailure::ExchangeFailed);
        }
        $tokens = $this->oauth->exchangeCode($this->toProviderConfig($oauthState), $code, $verifier);

        $status = McpOAuthState::STATUS_CONNECTED;
        $updated = $oauthState->withTokens(
            $tokens->accessToken,
            $tokens->refreshToken,
            $tokens->expiresAt,
            $status,
        );
        if ('' === $tokens->refreshToken && !$updated->supportsRefresh) {
            // Higgsfield-style: a working access token now, reconnect later.
            $updated = $updated->withStatus(McpOAuthState::STATUS_CONNECTED);
        }

        // The exchange is a network call: an edit that landed meanwhile wins.
        $encrypted = McpServerConfig::encryptOAuthState($updated, $this->encryption, $server->getUserId());
        if (!$this->servers->storeOAuthStateAt($server, $pending['server_url'], $encrypted)) {
            throw new McpOAuthException(self::ADDRESS_CHANGED, McpOAuthFailure::ServerChanged);
        }

        $this->logger->info('MCP OAuth consent completed', [
            'server_id' => $server->getId(),
            'owner_id' => $ownerId,
            'has_refresh' => '' !== $tokens->refreshToken,
        ]);

        return $server;
    }

    /**
     * Page path to send the browser to after consent. Anything outside the
     * whitelist, including a full URL, falls back to the MCP servers page.
     */
    public function returnPath(?string $stateToken): string
    {
        if (!is_string($stateToken) || '' === $stateToken) {
            return self::DEFAULT_RETURN;
        }

        $payload = $this->state->peek($stateToken, self::PROVIDER);
        $path = is_array($payload) && is_string($payload['return_to'] ?? null) ? $payload['return_to'] : '';

        return in_array($path, self::ALLOWED_RETURN_TO, true) ? $path : self::DEFAULT_RETURN;
    }

    public function disconnect(McpServerConfig $server): void
    {
        $state = $server->getDecryptedOAuthState($this->encryption)->withoutTokens();
        $server->setDecryptedOAuthState($state, $this->encryption);
        $this->servers->save($server);
    }

    private function toProviderConfig(McpOAuthState $state): OAuthProviderConfig
    {
        return new OAuthProviderConfig(
            provider: self::PROVIDER,
            authorizeUrl: $state->authorizationEndpoint,
            tokenUrl: $state->tokenEndpoint,
            clientId: $state->clientId,
            clientSecret: '',
            redirectUri: $this->redirectUri(),
            scopes: $state->scopes,
            extraAuthorizeParams: ['prompt' => 'consent'] + self::resourceParam($state),
            includeScopeInTokenRequests: false,
            extraTokenParams: self::resourceParam($state),
        );
    }

    /**
     * RFC 8707: the token is issued for this MCP server only.
     *
     * @return array<string, string>
     */
    public static function resourceParam(McpOAuthState $state): array
    {
        return '' === $state->resource ? [] : ['resource' => $state->resource];
    }

    /**
     * @return array{verifier: string, server_url: string, issuer: string}
     */
    private function consumeVerifier(string $nonce, int $ownerId, int $serverId): array
    {
        $key = $this->verifierKey($nonce);
        $item = $this->cache->getItem($key);

        if (!$item->isHit()) {
            throw new McpOAuthException('The sign-in attempt has expired or was already used. Please start again.', McpOAuthFailure::Expired);
        }

        $stored = $item->get();
        $this->cache->deleteItem($key);

        if (!is_array($stored)
            || !is_string($stored['verifier'] ?? null)
            || !is_string($stored['server_url'] ?? null)
            || ($stored['owner_id'] ?? null) !== $ownerId
            || ($stored['server_id'] ?? null) !== $serverId
        ) {
            throw new McpOAuthException('The sign-in attempt could not be verified. Please start again.', McpOAuthFailure::Expired);
        }

        return [
            'verifier' => $stored['verifier'],
            'server_url' => $stored['server_url'],
            'issuer' => is_string($stored['issuer'] ?? null) ? $stored['issuer'] : '',
        ];
    }

    private function verifierKey(string $nonce): string
    {
        return self::VERIFIER_CACHE_PREFIX.hash('sha256', $nonce);
    }
}
