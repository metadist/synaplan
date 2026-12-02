<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\User;
use App\Service\Hub\HubAccess;
use Mcp\Server\Builder;

/**
 * What one MCP request reaches through the hub, with the tools that go with
 * it. {@see McpHubTools::sessionFor()} reads it from the request's credential.
 */
final readonly class McpHubSession
{
    public function __construct(
        public HubAccess $access,
        private McpHubTools $tools,
    ) {
    }

    public function register(Builder $builder, User $user): void
    {
        $this->tools->register($builder, $user, $this->access);
    }
}
