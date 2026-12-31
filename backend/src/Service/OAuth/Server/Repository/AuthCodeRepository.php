<?php

declare(strict_types=1);

namespace App\Service\OAuth\Server\Repository;

use App\Entity\OAuthToken;
use App\Repository\OAuthTokenRepository;
use App\Service\OAuth\Server\Entity\AuthCode;
use App\Service\OAuth\Server\GrantContext;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

final readonly class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    public function __construct(
        private OAuthTokenRepository $tokens,
        private GrantContext $context,
    ) {
    }

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCode();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $user = $authCodeEntity->getUserIdentifier();
        $this->tokens->save(new OAuthToken(
            $authCodeEntity->getIdentifier(),
            OAuthToken::KIND_CODE,
            $authCodeEntity->getClient()->getIdentifier(),
            null === $user ? null : (int) $user,
            array_map(static fn ($scope): string => $scope->getIdentifier(), $authCodeEntity->getScopes()),
            $authCodeEntity->getExpiryDateTime()->getTimestamp(),
            null,
            $this->context->requireExternalId(),
        ));
    }

    /**
     * League calls this last, when the tokens are stored already. Of two
     * redemptions at the same moment only one may go on.
     *
     * @throws OAuthServerException when the code was spent in the meantime
     */
    public function revokeAuthCode(string $codeId): void
    {
        if (!$this->tokens->spendCode($codeId)) {
            throw OAuthServerException::invalidGrant('Authorization code has been revoked');
        }
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        $row = $this->tokens->find($codeId);
        if ($row instanceof OAuthToken && OAuthToken::KIND_CODE === $row->getKind()) {
            $this->context->setExternalId($row->getExternalId());
            $this->context->setGrantId($codeId);
        }

        return $this->tokens->isRevoked($codeId);
    }
}
