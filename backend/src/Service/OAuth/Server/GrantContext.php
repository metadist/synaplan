<?php

declare(strict_types=1);

namespace App\Service\OAuth\Server;

/**
 * What the OAuth request in progress is about. One request handles one grant,
 * and the next request replaces every value: the cloud account and the code a
 * grant came from travel to the tokens issued for it, the client is the one
 * that proved itself, and the caller's address is the one the token endpoint
 * was called from.
 *
 * Shared for the process, so a value is cleared before it can be read for a
 * different grant.
 */
final class GrantContext
{
    private ?string $externalId = null;

    private ?string $grantId = null;

    private ?string $refreshedId = null;

    private ?string $clientId = null;

    private string $ip = '';

    /** A token request begins: what an earlier grant left behind must not leak into this one. */
    public function clear(): void
    {
        $this->externalId = null;
        $this->grantId = null;
        $this->refreshedId = null;
        $this->clientId = null;
    }

    public function setExternalId(?string $externalId): void
    {
        $this->externalId = $externalId;
    }

    public function externalId(): ?string
    {
        return $this->externalId;
    }

    public function requireExternalId(): string
    {
        if (null === $this->externalId || '' === $this->externalId) {
            throw new \LogicException('This grant has no cloud account.');
        }

        return $this->externalId;
    }

    /** The authorization code the grant came from ({@see \App\Entity\OAuthToken}, parent id). */
    public function setGrantId(?string $grantId): void
    {
        $this->grantId = $grantId;
    }

    public function grantId(): ?string
    {
        return $this->grantId;
    }

    /** The refresh token that is traded for a new pair. */
    public function setRefreshedId(string $tokenId): void
    {
        $this->refreshedId = $tokenId;
    }

    public function refreshedId(): ?string
    {
        return $this->refreshedId;
    }

    public function setClientId(string $clientId): void
    {
        $this->clientId = $clientId;
    }

    /** The client that proved itself for this token request. */
    public function clientId(): ?string
    {
        return $this->clientId;
    }

    public function setIp(string $ip): void
    {
        $this->ip = $ip;
    }

    public function ip(): string
    {
        return $this->ip;
    }
}
