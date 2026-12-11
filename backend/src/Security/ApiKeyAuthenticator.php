<?php

namespace App\Security;

use App\Entity\ExternalIdentity;
use App\Entity\User;
use App\Exception\ApiKeyPlanRequiredException;
use App\Repository\ApiKeyRepository;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\PlatformLink\Exception\PlatformDisconnectedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * API Key Authenticator for External Services.
 *
 * Supports:
 * - Header: X-API-Key: your-api-key
 * - Header: Authorization: Bearer your-api-key (OpenAI-compatible)
 * - Query: ?api_key=your-api-key
 *
 * Used for webhooks (Email, WhatsApp) and other external integrations
 */
class ApiKeyAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private ApiKeyRepository $apiKeyRepository,
        private UserRepository $userRepository,
        private ExternalIdentityRepository $identities,
        private LoggerInterface $logger,
        private PremiumFeatureGate $premiumFeatureGate,
    ) {
    }

    /**
     * Check if request contains API key.
     */
    public function supports(Request $request): ?bool
    {
        $apiKeyHeader = $request->headers->get('X-API-Key');
        $apiKeyQuery = $request->query->get('api_key');

        if ((is_string($apiKeyHeader) && '' !== trim($apiKeyHeader))
            || (is_string($apiKeyQuery) && '' !== trim($apiKeyQuery))) {
            return true;
        }

        $authHeader = (string) $request->headers->get('Authorization', '');

        // Accept Bearer with sk_ prefix on any route (Synaplan API keys)
        if (str_starts_with($authHeader, 'Bearer sk_')) {
            return true;
        }

        // Accept any Bearer on /v1/ routes (OpenAI-compatible format).
        // A JWT is not an API key. Claiming it lets a successful organisation
        // login fall through to this check, which then answers 401.
        if (str_starts_with($request->getPathInfo(), '/v1/')
            && str_starts_with($authHeader, 'Bearer ')
            && 3 !== count(explode('.', substr($authHeader, 7)))) {
            return true;
        }

        return false;
    }

    /**
     * Authenticate using API key.
     */
    public function authenticate(Request $request): Passport
    {
        $apiKey = $request->headers->get('X-API-Key')
                  ?? $request->query->get('api_key');

        // Fall back to Authorization: Bearer (sk_ prefix on any route, any Bearer on /v1/)
        if (!$apiKey) {
            $authHeader = (string) $request->headers->get('Authorization', '');
            if (str_starts_with($authHeader, 'Bearer ')) {
                $apiKey = substr($authHeader, 7);
            }
        }

        if (!$apiKey) {
            throw new AuthenticationException('No API key provided');
        }

        $this->logger->info('API Key authentication attempt', [
            'ip' => $request->getClientIp(),
            'path' => $request->getPathInfo(),
            'key_prefix' => substr($apiKey, 0, 8).'...',
        ]);

        // Find API key in database
        $apiKeyEntity = $this->apiKeyRepository->findActiveByKey($apiKey);

        if (!$apiKeyEntity) {
            $this->logger->warning('Invalid API key used', [
                'ip' => $request->getClientIp(),
                'key_prefix' => substr($apiKey, 0, 8).'...',
            ]);
            throw new AuthenticationException('Invalid or inactive API key');
        }

        // Check if API key is active
        if (!$apiKeyEntity->isActive()) {
            $this->logger->warning('Inactive API key used', [
                'key_id' => $apiKeyEntity->getId(),
                'owner_id' => $apiKeyEntity->getOwnerId(),
            ]);
            throw new AuthenticationException('API key is inactive');
        }

        $bound = $this->identities->findOneByApiKeyId((int) $apiKeyEntity->getId());
        if ($bound instanceof ExternalIdentity && $bound->isOff()) {
            throw new PlatformDisconnectedException();
        }

        // The key's own flag is not the account. A suspended or deleted owner
        // cannot use the platform at all.
        $owner = $this->userRepository->find($apiKeyEntity->getOwnerId());
        $closed = $owner instanceof User ? AccountAccess::credential($owner) : AccountAccess::SUSPENDED;
        if (AccountAccess::SUSPENDED === $closed) {
            $this->logger->warning('API key owner cannot use the platform', [
                'key_id' => $apiKeyEntity->getId(),
                'owner_id' => $apiKeyEntity->getOwnerId(),
            ]);
            throw new AuthenticationException('API key is inactive');
        }

        // A pending-payment owner may sign in to pay, and that must not let
        // their key spend the platform. A free account keeps the in-app chat.
        // Both get the plan answer: the key itself is the API, and that stays
        // on a paid plan while this install sells one.
        if (null !== $closed || !$this->premiumFeatureGate->isUnlockedFor($owner)) {
            $this->logger->warning('API key owner is not on a paid plan', [
                'key_id' => $apiKeyEntity->getId(),
                'owner_id' => $apiKeyEntity->getOwnerId(),
            ]);
            throw new ApiKeyPlanDeniedException();
        }

        // Persist immediately. save($entity, false) never flushed on /v1
        // requests, so Last used stayed empty for keys in active use.
        $this->apiKeyRepository->touchLastUsed($apiKeyEntity);

        $this->logger->info('API Key authentication successful', [
            'key_id' => $apiKeyEntity->getId(),
            'owner_id' => $apiKeyEntity->getOwnerId(),
            'key_name' => $apiKeyEntity->getName(),
            'scopes' => $apiKeyEntity->getScopes(),
        ]);

        // Store API key entity in request attributes for later use
        $request->attributes->set('api_key', $apiKeyEntity);

        // Create passport with user from API key owner
        return new SelfValidatingPassport(
            new UserBadge((string) $apiKeyEntity->getOwnerId())
        );
    }

    /**
     * On successful authentication.
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Let the request continue
        return null;
    }

    /**
     * On authentication failure.
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Claude Code parses the Anthropic error envelope. The Synaplan
        // {success, error, message} shape is an unhelpful parse failure, and
        // a 401 of that shape is also retried for minutes.
        $planDenied = $exception instanceof ApiKeyPlanDeniedException;
        $paused = $exception instanceof PlatformDisconnectedException;
        $status = $planDenied || $paused ? Response::HTTP_FORBIDDEN : Response::HTTP_UNAUTHORIZED;

        if (str_starts_with($request->getPathInfo(), '/v1/messages')) {
            return new JsonResponse([
                'type' => 'error',
                'error' => [
                    // A paused platform is not a bad key: `authentication_error`
                    // would make Claude Code ask to log in again.
                    'type' => $planDenied || $paused ? 'permission_error' : 'authentication_error',
                    'message' => $paused ? PlatformDisconnectedException::MESSAGE : $exception->getMessage(),
                ],
            ], $status);
        }

        // OpenAI clients read {error: {message, type, code}}. The /api routes
        // keep the Synaplan shape the web app and the integrations parse.
        if (str_starts_with($request->getPathInfo(), '/v1/')) {
            return new JsonResponse(['error' => [
                'message' => match (true) {
                    $planDenied => ApiKeyPlanRequiredException::MESSAGE,
                    $paused => PlatformDisconnectedException::MESSAGE,
                    default => $exception->getMessage(),
                },
                // Same type as ApiAuthenticationEntryPoint, so a missing key
                // and a wrong key read alike.
                'type' => Response::HTTP_FORBIDDEN === $status ? 'permission_error' : 'authentication_error',
                'param' => null,
                'code' => match (true) {
                    $planDenied => ApiKeyPlanRequiredException::CODE,
                    $paused => PlatformDisconnectedException::CODE,
                    default => 'invalid_api_key',
                },
            ]], $status);
        }

        if ($planDenied) {
            return new JsonResponse(ApiKeyPlanRequiredException::responseBody(), $status);
        }

        if ($paused) {
            return new JsonResponse([
                'success' => false,
                'error' => PlatformDisconnectedException::CODE,
                'code' => PlatformDisconnectedException::CODE,
                'message' => PlatformDisconnectedException::MESSAGE,
            ], $status);
        }

        return new JsonResponse([
            'success' => false,
            'error' => 'Authentication failed',
            'message' => $exception->getMessage(),
        ], $status);
    }
}
