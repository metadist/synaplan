<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Service\Tool\SideEffect;

/**
 * What the caller of one hub request may do, read from how it signed in
 * ({@see HubAccessResolver}).
 */
final readonly class HubAccess
{
    public const VIA_API = 'api';
    public const VIA_MCP = 'mcp';

    /**
     * @param string $via     the way in: {@see self::VIA_API} or {@see self::VIA_MCP}
     * @param string $client  who called, for the audit log: `api_key:12`, `oauth:<client>`, `oidc:<azp>`, `session`
     * @param bool   $onlyHub the key reaches `/mcp` through its hub scope alone (no `desktop:mcp`, no full access), so it sees nothing but the hub
     */
    public function __construct(
        public bool $read,
        public bool $write,
        public string $via,
        public string $client,
        public bool $onlyHub = false,
    ) {
    }

    public function any(): bool
    {
        return $this->read || $this->write;
    }

    public function reaches(SideEffect $class): bool
    {
        return $this->write || ($this->read && SideEffect::Read === $class);
    }
}
