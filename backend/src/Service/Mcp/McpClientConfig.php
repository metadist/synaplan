<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Repository\ConfigRepository;

/**
 * Feature flags for the OUTBOUND MCP client (release-4.0 plan 09 §6).
 *
 * BCONFIG group `MCP`:
 *   - CLIENT_ENABLED — master switch for any outbound MCP traffic
 *     (per-user row overrides global row overrides built-in default OFF).
 *   - OAUTH_CONNECTORS_ENABLED — admin gate for OAuth consent (Notion,
 *     Higgsfield, any RFC-9728 remote MCP). Seeded OFF.
 *   - NODE_TIMEOUT   — the quiet time one call may have, in seconds
 *     (global only, 3–300; a slow server degrades one call, never the turn).
 *   - OIDC_CLOUD_MCP_URL — the paired cloud's MCP address, used when
 *     PLATFORM_LINKS_OIDC_CLOUD_MCP_URL is empty. Read on each call.
 */
final readonly class McpClientConfig
{
    public const CONFIG_GROUP = 'MCP';

    public const KEY_CLIENT_ENABLED = 'CLIENT_ENABLED';
    public const KEY_OAUTH_CONNECTORS_ENABLED = 'OAUTH_CONNECTORS_ENABLED';
    public const KEY_NODE_TIMEOUT = 'NODE_TIMEOUT';
    public const KEY_OIDC_CLOUD_MCP_URL = 'OIDC_CLOUD_MCP_URL';

    /** Pins the paired-cloud address. A non-empty value wins over the saved one. */
    public const ENV_OIDC_CLOUD_MCP_URL = 'PLATFORM_LINKS_OIDC_CLOUD_MCP_URL';

    /** The admin field that stores {@see self::KEY_OIDC_CLOUD_MCP_URL}. */
    public const FIELD_OIDC_CLOUD_MCP_URL = 'PLATFORM_LINKS_OIDC_CLOUD_MCP_URL';

    private const DEFAULT_CLIENT_ENABLED = false;
    private const DEFAULT_OAUTH_CONNECTORS_ENABLED = false;
    /**
     * A tool call of a chat runs in a worker, not in the request a person
     * waits on, and a server that thinks before it answers (a wiki that writes its answer)
     * sends nothing for half a minute. The timeout is the quiet time a call
     * may have, so it only cuts off a server that stopped answering.
     */
    private const DEFAULT_NODE_TIMEOUT = 60;
    private const MIN_NODE_TIMEOUT = 3;
    private const MAX_NODE_TIMEOUT = 300;

    public function __construct(
        private ConfigRepository $configRepository,
    ) {
    }

    public function isClientEnabled(?int $userId): bool
    {
        if (null !== $userId && $userId > 0) {
            $perUser = $this->configRepository->getValue($userId, self::CONFIG_GROUP, self::KEY_CLIENT_ENABLED);
            if (null !== $perUser) {
                return $this->toBool($perUser);
            }
        }

        $global = $this->configRepository->getValue(0, self::CONFIG_GROUP, self::KEY_CLIENT_ENABLED);
        if (null !== $global) {
            return $this->toBool($global);
        }

        return self::DEFAULT_CLIENT_ENABLED;
    }

    /**
     * Install-wide only (no per-user override): may users start an OAuth
     * consent flow against a remote MCP server. The operator kill switch.
     */
    public function isOAuthConnectorsEnabled(): bool
    {
        $global = $this->configRepository->getValue(0, self::CONFIG_GROUP, self::KEY_OAUTH_CONNECTORS_ENABLED);
        if (null !== $global) {
            return filter_var($global, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? self::DEFAULT_OAUTH_CONNECTORS_ENABLED;
        }

        return self::DEFAULT_OAUTH_CONNECTORS_ENABLED;
    }

    /**
     * The paired-cloud address from the environment, or null when it is unset
     * or blank. Read on each call, so a process that started without it does
     * not keep a stale pin.
     */
    public static function pinnedOidcCloudMcpUrl(): ?string
    {
        $raw = $_ENV[self::ENV_OIDC_CLOUD_MCP_URL] ?? getenv(self::ENV_OIDC_CLOUD_MCP_URL);
        if (!\is_string($raw)) {
            return null;
        }
        $raw = trim($raw);

        return '' === $raw ? null : $raw;
    }

    /**
     * Why $value cannot be saved for the paired-cloud address, or null when
     * it can. An empty value clears the saved address.
     */
    public static function problemWith(string $key, string $value): ?string
    {
        if (self::FIELD_OIDC_CLOUD_MCP_URL !== $key) {
            return null;
        }
        if (null !== self::pinnedOidcCloudMcpUrl()) {
            return self::ENV_OIDC_CLOUD_MCP_URL.' is set in the environment, so this page cannot change it. Remove that variable and restart, then save the address here.';
        }
        $value = trim($value);
        if ('' === $value) {
            return null;
        }
        $parts = parse_url($value);
        $scheme = strtolower((string) (is_array($parts) ? ($parts['scheme'] ?? '') : ''));
        $host = (string) (is_array($parts) ? ($parts['host'] ?? '') : '');
        if (!in_array($scheme, ['http', 'https'], true) || '' === $host) {
            return 'Enter an http or https address, for example http://opencloud-mcp:8090/mcp.';
        }

        return null;
    }

    public function nodeTimeoutSeconds(): int
    {
        $value = $this->configRepository->getValue(0, self::CONFIG_GROUP, self::KEY_NODE_TIMEOUT);
        // A value that is no whole number ("1m", "abc") is no timeout: read as 0 or 1 it would cut every call off.
        $n = null !== $value && ctype_digit(trim($value)) ? (int) trim($value) : self::DEFAULT_NODE_TIMEOUT;

        return max(self::MIN_NODE_TIMEOUT, min(self::MAX_NODE_TIMEOUT, $n));
    }

    private function toBool(string $value): bool
    {
        return filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? self::DEFAULT_CLIENT_ENABLED;
    }
}
