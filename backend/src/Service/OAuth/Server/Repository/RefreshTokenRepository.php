<?php

declare(strict_types=1);

namespace App\Service\OAuth\Server\Repository;

use App\Entity\OAuthToken;
use App\Repository\OAuthTokenRepository;
use App\Service\OAuth\Server\Entity\AccessToken;
use App\Service\OAuth\Server\Entity\RefreshToken;
use App\Service\OAuth\Server\GrantContext;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

final readonly class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public const ROTATION_GRACE = 60;

    public function __construct(
        private OAuthTokenRepository $tokens,
        private GrantContext $context,
    ) {
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshToken();
    }

    /**
     * The last row a token request stores. Its grant may have ended while a
     * refresh was under way: the code came again, or the person signed out
     * everywhere. What ended it did not see the new pair, so that ends here.
     *
     * @throws OAuthServerException when the refreshed token was revoked in the meantime
     */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $access = $refreshTokenEntity->getAccessToken();
        $user = $access->getUserIdentifier();
        $this->tokens->save(new OAuthToken(
            $refreshTokenEntity->getIdentifier(),
            OAuthToken::KIND_REFRESH,
            $access->getClient()->getIdentifier(),
            null === $user ? null : (int) $user,
            array_map(static fn ($scope): string => $scope->getIdentifier(), $access->getScopes()),
            $refreshTokenEntity->getExpiryDateTime()->getTimestamp(),
            $this->context->grantId(),
            $access instanceof AccessToken ? ($access->externalId() ?? $this->context->requireExternalId()) : $this->context->requireExternalId(),
        ));

        $refreshed = $this->context->refreshedId();
        if (null !== $refreshed && $this->tokens->isRevokedByNow($refreshed)) {
            $this->tokens->revoke($access->getIdentifier());
            $this->tokens->revoke($refreshTokenEntity->getIdentifier());

            throw OAuthServerException::invalidRefreshToken('Token has been revoked');
        }
    }

    /**
     * League calls this when it rotates a refresh token. The old one keeps
     * working for ROTATION_GRACE seconds, so a client whose answer got lost
     * can repeat the refresh instead of losing the person's grant. Revoking
     * the token or the grant still ends it at once.
     *
     * A replaced token that comes back after that is refused and ends
     * nothing: a cloud that answers late sends it too, and a refresh token is
     * of no use without the cloud's private key.
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->tokens->retire($tokenId, time() + self::ROTATION_GRACE);
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $row = $this->tokens->find($tokenId);
        if ($row instanceof OAuthToken && OAuthToken::KIND_REFRESH === $row->getKind()) {
            $this->context->setExternalId($row->getExternalId());
            $this->context->setGrantId($row->getParentId());
            $this->context->setRefreshedId($tokenId);
        }

        return $this->tokens->isRevoked($tokenId);
    }
}
