<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\Auth\JwtValidator;
use App\Service\Auth\OidcProviderUnavailableException;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\NativeType;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class JwtValidatorTest extends TestCase
{
    private JwtValidator $validator;
    private HttpClientInterface $httpClient;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $cache = new ArrayAdapter();

        $this->validator = new JwtValidator(
            $this->httpClient,
            $cache,
            $this->logger
        );
    }

    public function testValidateTokenReturnsNullForInvalidToken(): void
    {
        // Mock JWKS response with minimal valid structure
        $jwksData = [
            'keys' => [
                [
                    'kty' => 'RSA',
                    'use' => 'sig',
                    'kid' => 'test-key',
                    'n' => 'xGOr-H7A-PWx8WqR7eRZYxH0O8sJkIXvXvw6O8r_HtFRiNw',
                    'e' => 'AQAB',
                ],
            ],
        ];

        $response = $this->createMock(ResponseInterface::class);
        $response->method('toArray')->willReturn($jwksData);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willReturn($response);

        $validator = new JwtValidator(
            $httpClient,
            new ArrayAdapter(),
            $this->logger
        );

        // Invalid JWT token (malformed)
        $result = $validator->validateToken(
            'invalid.jwt.token',
            'https://example.com/jwks',
            'https://example.com'
        );

        $this->assertNull($result);
    }

    public function testValidateTokenReturnsNullForExpiredToken(): void
    {
        // For expired tokens, we'd need a valid JWT with expired exp claim
        // Since generating valid JWTs is complex, we test with malformed token
        $result = $this->validator->validateToken(
            'eyJhbGciOiJSUzI1NiJ9.eyJleHAiOjB9.invalid',
            'https://example.com/jwks',
            'https://example.com'
        );

        $this->assertNull($result);
    }

    public function testValidateTokenLogsErrorOnException(): void
    {
        // Mock HTTP client that throws exception
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('request')->willThrowException(new \Exception('Network error'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('JWT validation error', new IsType(NativeType::Array));

        $validator = new JwtValidator(
            $httpClient,
            new ArrayAdapter(),
            $logger
        );

        $result = $validator->validateToken(
            'some.jwt.token',
            'https://example.com/jwks',
            'https://example.com'
        );

        $this->assertNull($result);
    }

    /**
     * Claim validation is reached only after a successful signature check, so
     * exercise it directly rather than minting a signed token per case.
     *
     * @param array<string, mixed> $claims
     *
     * @return array<string, mixed> the context of the last warning logged
     */
    private function validateClaims(array $claims, string $expectedAudience): array
    {
        $context = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            function (string $message, array $ctx = []) use (&$context): void {
                $context = $ctx;
            }
        );

        $validator = new JwtValidator(
            $this->createMock(HttpClientInterface::class),
            new ArrayAdapter(),
            $logger
        );

        $method = new \ReflectionMethod($validator, 'validateClaims');
        $passed = $method->invoke($validator, $claims, 'https://idp.example.com', $expectedAudience);

        $this->assertFalse($passed, 'These cases are all audience mismatches');

        return $context;
    }

    /**
     * Keycloak issues aud=account when the client has no hardcoded audience
     * mapper. That is the usual cause of the mismatch and cost real log-diving
     * to find (#1520), so the warning has to name it.
     */
    public function testAudienceMismatchOnAccountNamesTheMissingAudienceMapper(): void
    {
        $context = $this->validateClaims(
            ['iss' => 'https://idp.example.com', 'aud' => 'account'],
            'synaplan-app'
        );

        $this->assertArrayHasKey('hint', $context);
        $this->assertStringContainsString('audience mapper', $context['hint']);
        $this->assertStringContainsString('synaplan-app', $context['hint']);
    }

    public function testUnrelatedAudienceMismatchGetsNoMisleadingHint(): void
    {
        $context = $this->validateClaims(
            ['iss' => 'https://idp.example.com', 'aud' => 'some-other-client'],
            'synaplan-app'
        );

        $this->assertArrayNotHasKey('hint', $context);
        $this->assertSame('synaplan-app', $context['expected']);
    }

    public function testTheKeyDownloadOptionsAreAskedForOnlyWhenTheKeysAreNotCached(): void
    {
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = $options['max_redirects'] ?? null;

            return new MockResponse((string) json_encode(['keys' => [[
                'kty' => 'RSA',
                'use' => 'sig',
                'kid' => 'test-key',
                'n' => 'xGOr-H7A-PWx8WqR7eRZYxH0O8sJkIXvXvw6O8r_HtFRiNw',
                'e' => 'AQAB',
            ]]]));
        });
        $asked = 0;
        $options = static function () use (&$asked): array {
            ++$asked;

            return ['max_redirects' => 0];
        };
        $validator = new JwtValidator($http, new ArrayAdapter(), new NullLogger());

        $validator->validateToken(self::unsignedJwt(), 'https://keys.example.test/certs', 'https://issuer.example.test', null, $options);
        $validator->validateToken(self::unsignedJwt(), 'https://keys.example.test/certs', 'https://issuer.example.test', null, $options);

        self::assertSame(1, $asked, 'Cached keys need no address check and no lookup.');
        self::assertSame([0], $sent);
    }

    public function testKeysThatGetNoAnswerAreAnOutageNotAnInvalidToken(): void
    {
        $validator = new JwtValidator(new MockHttpClient(new MockResponse('', ['http_code' => 503])), new ArrayAdapter(), new NullLogger());

        $this->expectException(OidcProviderUnavailableException::class);
        $validator->validateToken(self::unsignedJwt(), 'https://keys.example.test/certs', 'https://issuer.example.test');
    }

    public function testAnAddressWithoutADnsAnswerIsAnOutageToo(): void
    {
        $validator = new JwtValidator(new MockHttpClient(), new ArrayAdapter(), new NullLogger());
        $noAnswer = static fn (): array => throw new OidcProviderUnavailableException('The partner\'s address has no DNS answer right now.');

        $this->expectException(OidcProviderUnavailableException::class);
        $validator->validateToken(self::unsignedJwt(), 'https://keys.example.test/certs', 'https://issuer.example.test', null, $noAnswer);
    }

    public function testAnAddressThatMayNotBeCalledIsAnInvalidToken(): void
    {
        $validator = new JwtValidator(new MockHttpClient(), new ArrayAdapter(), new NullLogger());
        $refused = static fn (): array => throw new \UnexpectedValueException('The partner\'s address no longer reaches a public host.');

        self::assertNull($validator->validateToken(self::unsignedJwt(), 'https://keys.example.test/certs', 'https://issuer.example.test', null, $refused));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, bool}> the expiry claims, whether the
     *                                                                   caller requires an expiry, and
     *                                                                   whether the token is accepted
     */
    public static function expiries(): iterable
    {
        yield 'a partner token without exp' => [[], true, false];
        yield 'a partner token whose exp is a string' => [['exp' => '4102444800'], true, false];
        yield 'a partner token whose exp is null' => [['exp' => null], true, false];
        yield 'a partner token that has expired' => [['exp' => time() - 60], true, false];
        yield 'a partner token that expires later' => [['exp' => time() + 300], true, true];
        yield 'a main-provider token without exp, as before' => [[], false, true];
        yield 'a main-provider token that has expired' => [['exp' => time() - 60], false, false];
    }

    /**
     * A sign-in partner's token must expire, so a copy of it stops working.
     * The main provider's tokens are accepted without one, as before.
     *
     * @param array<string, mixed> $expiry
     */
    #[DataProvider('expiries')]
    public function testOnlyACallerThatRequiresAnExpiryRefusesATokenWithoutOne(array $expiry, bool $requireExpiry, bool $accepted): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privateKey));
        $rsa = openssl_pkey_get_details($key)['rsa'] ?? [];
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $jwks = (string) json_encode(['keys' => [[
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => 'partner-key',
            'n' => $encode($rsa['n']),
            'e' => $encode($rsa['e']),
        ]]]);
        $token = JWT::encode($expiry + [
            'iss' => 'https://issuer.example.test',
            'aud' => 'synaplan',
            'sub' => 'partner-subject',
        ], $privateKey, 'RS256', 'partner-key');
        $validator = new JwtValidator(new MockHttpClient(new MockResponse($jwks)), new ArrayAdapter(), new NullLogger());

        $claims = $validator->validateToken($token, 'https://keys.example.test/certs', 'https://issuer.example.test', 'synaplan', requireExpiry: $requireExpiry);

        self::assertSame($accepted, null !== $claims);
    }

    /** A token in JWS form; its signature never verifies. */
    private static function unsignedJwt(): string
    {
        $part = static fn (string $json): string => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return $part('{"alg":"RS256","typ":"JWT","kid":"test-key"}').'.'.$part('{"sub":"s"}').'.'.$part('not-a-signature');
    }
}
