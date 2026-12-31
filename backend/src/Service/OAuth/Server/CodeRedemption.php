<?php

declare(strict_types=1);

namespace App\Service\OAuth\Server;

use App\Entity\OAuthToken;
use App\Entity\PlatformInstance;
use App\Repository\OAuthTokenRepository;
use App\Repository\PlatformInstanceRepository;
use App\Service\PlatformLink\PlatformLinksConfig;
use League\OAuth2\Server\CodeChallengeVerifiers\S256Verifier;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * The link is created when the cloud redeems the authorization code, not when
 * the person allows it. Allowing only parks a code; until the cloud's own
 * server trades that code for tokens, nothing is connected.
 */
final readonly class CodeRedemption
{
    public function __construct(
        private TokenCipher $cipher,
        private OAuthTokenRepository $tokens,
        private PlatformInstanceRepository $instances,
        private CloudLinkService $links,
        private PlatformLinksConfig $platformLinks,
        private GrantContext $context,
        private LoggerInterface $logger,
    ) {
    }

    public function context(): GrantContext
    {
        return $this->context;
    }

    /**
     * @throws OAuthServerException when the code was redeemed but must not become a link
     */
    public function onCodeRedeemed(ServerRequestInterface $request): void
    {
        $id = $this->openedCode($request)['auth_code_id'] ?? null;
        $row = is_string($id) ? $this->tokens->find($id) : null;
        if (!$row instanceof OAuthToken || OAuthToken::KIND_CODE !== $row->getKind() || null === $row->getUserId()) {
            throw OAuthServerException::invalidGrant('The authorization code could not be linked.');
        }

        $userId = $row->getUserId();
        $clientId = $row->getClientId();
        $externalId = $row->getExternalId();
        if (null === $externalId || '' === $externalId) {
            $this->tokens->revokeAll($clientId, $userId);
            throw OAuthServerException::invalidGrant('The authorization code could not be linked.');
        }

        $instance = $this->instances->findByInstanceId($clientId);
        if (!$instance instanceof PlatformInstance || !$instance->isActive() || !$this->platformLinks->isEnabled($userId)) {
            $this->tokens->revokeForAccount($clientId, $userId, $externalId);
            throw OAuthServerException::invalidGrant('This cloud is not connected to Synaplan.');
        }

        try {
            $this->links->link($userId, $instance, $externalId, $this->context->ip());
        } catch (CloudLinkRefused) {
            $this->tokens->revokeForAccount($clientId, $userId, $externalId);
            throw OAuthServerException::invalidGrant('This cloud account cannot be linked.');
        }
    }

    /**
     * A refused code may have given tokens before. When it comes again in a
     * request that is right otherwise, two may hold it, so those tokens end
     * (RFC 6749, section 4.1.2). The link stays, and the person connects the
     * cloud once more. A code that gave nothing yet, or one of another client,
     * changes nothing.
     *
     * The code alone is not enough: the server of a cloud passes on whatever
     * code a browser brings, and nobody there may end the tokens of a person
     * whose old code they came across (OAuth 2.1 draft, section 7.5.3).
     */
    public function onCodeRefused(ServerRequestInterface $request): void
    {
        $clientId = $this->context->clientId();
        if (null === $clientId) {
            return;
        }
        $code = $this->openedCode($request);
        $id = $code['auth_code_id'] ?? null;
        $userId = (int) ($code['user_id'] ?? 0);
        if (!is_string($id) || $userId <= 0 || !self::isOfItsSignIn($code, $request)) {
            return;
        }
        $ended = $this->tokens->revokeGrant($clientId, $userId, $id);
        if ($ended > 0) {
            $this->logger->warning('An authorization code was used again: the tokens it gave are revoked', [
                'client_id' => $clientId,
                'user_id' => $userId,
                'tokens' => $ended,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function openedCode(ServerRequestInterface $request): array
    {
        return $this->cipher->open(self::parameter($request, 'code')) ?? [];
    }

    /**
     * Whether the request names the redirect URI and the verifier of the
     * sign-in the code belongs to. League looks at them only while the code is
     * still good.
     *
     * @param array<string, mixed> $code the opened code
     */
    private static function isOfItsSignIn(array $code, ServerRequestInterface $request): bool
    {
        return self::parameter($request, 'redirect_uri') === (string) ($code['redirect_uri'] ?? '')
            && (new S256Verifier())->verifyCodeChallenge(self::parameter($request, 'code_verifier'), (string) ($code['code_challenge'] ?? ''));
    }

    /** A parameter the way league reads it, without the blanks around it. */
    private static function parameter(ServerRequestInterface $request, string $name): string
    {
        $value = ((array) $request->getParsedBody())[$name] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
