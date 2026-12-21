<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

/**
 * The role at a sign-in partner whose holders manage the partner here: they
 * see the partner's own customers. It never makes an administrator.
 *
 * Without a role, no token makes a manager. Without a claim, the role is
 * looked for where Keycloak and most providers put a person's roles.
 */
final readonly class OidcManagerRole
{
    public const DEFAULT_CLAIM = 'realm_access.roles,resource_access.{client_id}.roles,roles';

    public function __construct(
        public string $role = '',
        public string $claim = '',
    ) {
    }

    public function isNamed(): bool
    {
        return '' !== $this->role;
    }

    /** The claim paths that carry the person's roles, comma-separated. */
    public function claimSpec(): string
    {
        return '' !== $this->claim ? $this->claim : self::DEFAULT_CLAIM;
    }
}
