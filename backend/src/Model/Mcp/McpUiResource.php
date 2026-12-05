<?php

declare(strict_types=1);

namespace App\Model\Mcp;

/**
 * One view of an MCP server (MCP Apps): the HTML of a `ui://` resource and
 * what it asks of its host. The lists are as the server declared them; the
 * host's policy filters them when it builds the frame.
 */
final readonly class McpUiResource
{
    /**
     * @param array{connectDomains: list<string>, resourceDomains: list<string>, frameDomains: list<string>, baseUriDomains: list<string>} $csp
     * @param list<string>                                                                                                                 $permissions a subset of camera, microphone, geolocation and clipboardWrite
     */
    public function __construct(
        public string $uri,
        public string $html,
        public string $sha256,
        public array $csp,
        public array $permissions,
        public ?string $domain,
        public ?bool $prefersBorder,
    ) {
    }
}
