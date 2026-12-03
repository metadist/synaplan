<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Entity\PlatformInstance;
use App\Repository\ConfigRepository;
use App\Service\Auth\OidcRequestToken;
use App\Service\PlatformLink\DeliveryOriginPolicy;
use App\Service\PlatformLink\OidcCloud;
use App\Service\Security\SsrfGuard;

/**
 * The MCP server of the cloud that shares this installation's identity
 * provider ({@see OidcCloud}), offered to every person signed in through that
 * provider as a built-in server (auth mode `oidc`). The address is read on
 * each call, so a change applies without a restart:
 *
 * - PLATFORM_LINKS_OIDC_CLOUD_MCP_URL, when it is non-empty, pins the
 *   endpoint. The admin page shows it and cannot change it.
 * - Otherwise the address saved under Admin → System settings (BCONFIG
 *   group MCP, setting OIDC_CLOUD_MCP_URL).
 *
 * Empty is off. It only counts while the cloud itself is configured.
 *
 * Sign-in: the bearer is the person's own identity provider access token of
 * the running request ({@see OidcRequestToken}). Nothing is stored and no
 * other credential stands in for it.
 *
 * Address: the operator named it, so it may be plain http and may sit in a
 * private network (same cluster, private ingress), like the cloud's inbound
 * address. Loopback and link-local (cloud metadata) stay refused, and the
 * trust covers exactly this address: a built-in row with any other address is
 * not called at all.
 */
final readonly class OidcCloudMcp
{
    private const NAMES = [
        PlatformInstance::CLIENT_OPENCLOUD => 'OpenCloud',
        PlatformInstance::CLIENT_NEXTCLOUD => 'Nextcloud',
    ];

    private string $compiledUrl;

    public function __construct(
        private OidcCloud $cloud,
        private SsrfGuard $ssrfGuard,
        private OidcRequestToken $tokens,
        string $mcpUrl,
        private ?ConfigRepository $config = null,
    ) {
        $this->compiledUrl = trim($mcpUrl);
    }

    public function isEnabled(): bool
    {
        if ('' === $this->url() || !$this->cloud->isEnabled()) {
            return false;
        }
        $parts = parse_url($this->url());

        return is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && '' !== (string) ($parts['host'] ?? '');
    }

    /**
     * The address Synaplan calls right now. The environment wins, then the
     * address an administrator saved, then the value compiled at start.
     */
    public function url(): string
    {
        if (null !== $this->config) {
            $pinned = McpClientConfig::pinnedOidcCloudMcpUrl();
            if (null !== $pinned) {
                return $pinned;
            }
            $stored = trim((string) $this->config->getValue(
                0,
                McpClientConfig::CONFIG_GROUP,
                McpClientConfig::KEY_OIDC_CLOUD_MCP_URL,
            ));
            if ('' !== $stored) {
                return $stored;
            }
        }

        return $this->compiledUrl;
    }

    /** The address people know the cloud by. The MCP address may be an internal one. */
    public function publicUrl(): string
    {
        return $this->cloud->url;
    }

    public function name(): string
    {
        return self::NAMES[$this->cloud->client] ?? 'Cloud';
    }

    /** True for a built-in row that points at the configured address, and only then. */
    public function manages(McpServerConfig $server): bool
    {
        return $this->isEnabled() && $server->isOidc() && $server->getUrl() === $this->url();
    }

    /**
     * True when this built-in row can be called right now: it is the
     * configured one and the running request carries its owner's sign-in.
     */
    public function isUsable(McpServerConfig $server): bool
    {
        return $this->manages($server) && null !== $this->tokens->accessTokenFor($server->getUserId());
    }

    /**
     * The owner's identity provider access token for this call.
     *
     * @param bool $renew true after the server refused the current token
     *
     * @throws McpClientException when the row is not the configured one or no sign-in is at hand
     */
    public function bearer(McpServerConfig $server, bool $renew = false): string
    {
        if (!$this->manages($server)) {
            throw new McpClientException(sprintf('%s is not set up on this installation.', $server->getName()));
        }
        $token = $this->tokens->accessTokenFor($server->getUserId(), $renew);
        if (null === $token) {
            throw new McpClientException(sprintf('%s is only available while you are signed in in the browser. Sign in again and repeat the request.', $server->getName()));
        }

        return $token;
    }

    /**
     * The one address the connection goes to, resolved under the rule for an
     * address the operator configured: public or private network, never
     * loopback or link-local. The caller pins the connection to it, so the
     * name cannot point somewhere else between this check and the connection.
     * Null when the row is not the configured one or nothing acceptable is
     * left.
     */
    public function pinnedAddress(McpServerConfig $server): ?string
    {
        if (!$this->manages($server)) {
            return null;
        }
        $host = strtolower(trim((string) parse_url($this->url(), \PHP_URL_HOST), '[]'));
        if ('' === $host || 'localhost' === $host || str_ends_with($host, '.localhost')) {
            return null;
        }
        if (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            return $this->accepts($host) ? $host : null;
        }

        $ips = $this->ssrfGuard->resolvedIps($host);
        foreach ($ips as $ip) {
            // One forbidden answer refuses the name: mixed records are how a
            // name is turned against the machine it is resolved on.
            if (!$this->accepts($ip)) {
                return null;
            }
        }

        return $ips[0] ?? null;
    }

    private function accepts(string $ip): bool
    {
        return !$this->ssrfGuard->isBlockedIp($ip, allowOperatorNetwork: true)
            && !DeliveryOriginPolicy::ipIsLoopbackOrLinkLocal($ip);
    }
}
