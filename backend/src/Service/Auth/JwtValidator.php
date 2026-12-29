<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWKSet;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\Algorithm\ES384;
use Jose\Component\Signature\Algorithm\ES512;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\Algorithm\RS384;
use Jose\Component\Signature\Algorithm\RS512;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * JWT Validator for OIDC tokens.
 *
 * Validates JWT signatures using JWKS from OIDC providers (Keycloak, etc.).
 *
 * Tests double this class through dg/bypass-finals (registered as a PHPUnit
 * bootstrap extension), so `final` does not stand in the way of mocking.
 */
final readonly class JwtValidator
{
    private JWSVerifier $jwsVerifier;
    private CompactSerializer $serializer;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
        // Supported signature algorithms (from Keycloak discovery)
        $algorithmManager = new AlgorithmManager([
            new RS256(),
            new RS384(),
            new RS512(),
            new ES256(),
            new ES384(),
            new ES512(),
        ]);

        $this->jwsVerifier = new JWSVerifier($algorithmManager);
        $this->serializer = new CompactSerializer();
    }

    /**
     * Validate JWT token from OIDC provider.
     *
     * @param (\Closure(): array<string, mixed>)|null $requestOptions HTTP client options for the key
     *                                                                download (a sign-in partner's: no redirects,
     *                                                                a pinned address), asked for only when the
     *                                                                keys are not cached
     * @param bool                                    $requireExpiry  refuse a token without a numeric `exp`: a
     *                                                                sign-in partner's token must expire, so a
     *                                                                copy of it stops working (the main provider
     *                                                                keeps accepting one without, as before)
     *
     * @return array<string, mixed>|null Token claims if valid, null otherwise
     *
     * @throws OidcProviderUnavailableException when the keys are not cached and the provider gives
     *                                          no answer: that says nothing about the token
     */
    public function validateToken(string $token, string $jwksUri, string $expectedIssuer, ?string $expectedAudience = null, ?\Closure $requestOptions = null, bool $requireExpiry = false): ?array
    {
        try {
            // 1. Parse JWT
            $jws = $this->serializer->unserialize($token);

            // 2. Get JWKS (cached)
            $jwkSet = $this->getJwkSet($jwksUri, $requestOptions);

            // 3. Verify signature
            $isValid = $this->jwsVerifier->verify($jws, $jwkSet, 0)->isVerified();

            if (!$isValid) {
                $this->logger->warning('JWT signature verification failed');

                return null;
            }

            // 4. Get claims
            $payload = $jws->getPayload();
            if (!$payload) {
                return null;
            }

            $claims = json_decode($payload, true);
            if (!is_array($claims)) {
                return null;
            }

            // 5. Validate claims
            if (!$this->validateClaims($claims, $expectedIssuer, $expectedAudience, $requireExpiry)) {
                return null;
            }

            return $claims;
        } catch (OidcProviderUnavailableException $unavailable) {
            $this->logger->error('JWT validation postponed: the signing keys could not be read', [
                'error' => $unavailable->getPrevious()?->getMessage() ?? $unavailable->getMessage(),
                'jwks_uri' => $jwksUri,
            ]);

            throw $unavailable;
        } catch (\Exception|\TypeError $e) {
            // The library declares its types but does not check the JSON it reads: a token whose
            // `alg` is a list, or a key that is no object, surfaces as a TypeError.
            $this->logger->error('JWT validation error', [
                'error' => $e->getMessage(),
                'jwks_uri' => $jwksUri,
                'expected_issuer' => $expectedIssuer,
                // Note: Do NOT log token or stack trace - may expose sensitive data
            ]);

            return null;
        }
    }

    /**
     * Fetch and cache JWKS from OIDC provider.
     *
     * @param (\Closure(): array<string, mixed>)|null $requestOptions
     *
     * @throws OidcProviderUnavailableException when the request does not get through, or the
     *                                          provider answers with a 5xx, 408 or 429
     */
    private function getJwkSet(string $jwksUri, ?\Closure $requestOptions): JWKSet
    {
        return $this->cache->get(
            'oidc_jwks_'.md5($jwksUri),
            function (ItemInterface $item) use ($jwksUri, $requestOptions): JWKSet {
                // Cache for 1 hour (JWKS rarely changes)
                $item->expiresAfter(3600);

                $this->logger->debug('Fetching JWKS', ['uri' => $jwksUri]);

                $options = null === $requestOptions ? [] : $requestOptions();
                try {
                    $jwksData = $this->httpClient->request('GET', $jwksUri, $options)->toArray();
                } catch (TransportExceptionInterface $e) {
                    throw new OidcProviderUnavailableException('The signing keys could not be fetched.', 0, $e);
                } catch (HttpExceptionInterface $e) {
                    $status = $e->getResponse()->getStatusCode();
                    if ($status >= 500 || 408 === $status || 429 === $status) {
                        throw new OidcProviderUnavailableException(sprintf('The signing keys answered with status %d.', $status), 0, $e);
                    }

                    throw $e;
                }

                return JWKSet::createFromKeyData($jwksData);
            }
        );
    }

    /**
     * Validate JWT claims (exp, iss, aud, nbf).
     *
     * @param array<string, mixed> $claims
     */
    private function validateClaims(array $claims, string $expectedIssuer, ?string $expectedAudience, bool $requireExpiry = false): bool
    {
        $now = time();

        // RFC 7519 section 2: a NumericDate is a JSON number.
        $expiry = $claims['exp'] ?? null;
        if ($requireExpiry && !is_int($expiry) && !is_float($expiry)) {
            $this->logger->warning('JWT refused: it carries no numeric expiration (exp)', [
                'expected_issuer' => $expectedIssuer,
            ]);

            return false;
        }

        // Check expiration (exp)
        if (isset($claims['exp']) && $claims['exp'] < $now) {
            $this->logger->debug('JWT expired', ['exp' => $claims['exp'], 'now' => $now]);

            return false;
        }

        // Check not before (nbf)
        if (isset($claims['nbf']) && $claims['nbf'] > $now) {
            $this->logger->debug('JWT not yet valid', ['nbf' => $claims['nbf'], 'now' => $now]);

            return false;
        }

        // Check issuer (iss)
        if (!isset($claims['iss']) || $claims['iss'] !== $expectedIssuer) {
            $this->logger->warning('JWT issuer mismatch', [
                'expected' => $expectedIssuer,
                'actual' => $claims['iss'] ?? 'missing',
            ]);

            return false;
        }

        // Check audience (aud) - when expectedAudience is set, require it in the token
        if ($expectedAudience) {
            if (!isset($claims['aud'])) {
                $this->logger->warning('JWT missing aud claim', [
                    'expected' => $expectedAudience,
                ]);

                return false;
            }

            $audiences = is_array($claims['aud']) ? $claims['aud'] : [$claims['aud']];
            if (!in_array($expectedAudience, $audiences, true)) {
                $context = [
                    'expected' => $expectedAudience,
                    'actual' => $claims['aud'],
                ];

                // Keycloak falls back to aud=account when the client has no
                // hardcoded audience mapper. That is by far the most common
                // cause of this mismatch and is invisible from the token
                // alone, so name it here instead of leaving it to log-diving.
                if (in_array('account', $audiences, true)) {
                    $context['hint'] = sprintf(
                        'Token carries aud=account: the OIDC client is most likely missing a hardcoded audience mapper for "%s" (see _docker/keycloak/setup.sh).',
                        $expectedAudience,
                    );
                }

                $this->logger->warning('JWT audience mismatch', $context);

                return false;
            }
        }

        return true;
    }
}
