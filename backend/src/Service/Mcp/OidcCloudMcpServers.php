<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Repository\McpServerConfigRepository;
use App\Service\Auth\OidcRequestToken;
use Psr\Log\LoggerInterface;

/**
 * Keeps each person's built-in server row for the paired cloud
 * ({@see OidcCloudMcp}): created the first time a request carries that
 * person's identity provider sign-in, and brought in line with the configured
 * address and name whenever it is looked at. The person never sets it up.
 *
 * The row holds no credential. What a person may change on it is on or off
 * and the permissions of its tools.
 */
final readonly class OidcCloudMcpServers
{
    public function __construct(
        private OidcCloudMcp $cloud,
        private McpServerConfigRepository $servers,
        private OidcRequestToken $tokens,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: a turn or a settings page must not fail because the
     * built-in row could not be written.
     */
    public function ensureFor(int $userId): ?McpServerConfig
    {
        if ($userId < 1 || !$this->cloud->isEnabled()) {
            return null;
        }

        try {
            if (null === $this->tokens->accessTokenFor($userId)) {
                return null;
            }

            return $this->ensure($userId);
        } catch (\Throwable $e) {
            $this->logger->warning('The built-in cloud MCP server could not be prepared', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function ensure(int $userId): McpServerConfig
    {
        $rows = $this->servers->findOidcByUser($userId);
        $server = array_shift($rows);
        // Two requests that created the row at once leave a twin: the oldest stays.
        foreach ($rows as $twin) {
            $this->servers->remove($twin);
        }

        if (!$server instanceof McpServerConfig) {
            $server = (new McpServerConfig())
                ->setUserId($userId)
                ->setAuthMode(McpServerConfig::AUTH_MODE_OIDC);
        }
        if ($server->getUrl() === $this->cloud->url() && $server->getName() === $this->cloud->name() && null !== $server->getId()) {
            return $server;
        }

        $server->setUrl($this->cloud->url());
        $server->setName($this->cloud->name());
        $this->servers->save($server);

        return $server;
    }
}
