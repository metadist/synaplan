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
     * The provider runs when the suite is loaded, minutes before the test in a full run. A moment is
     * therefore given as seconds from now and becomes a timestamp in the test.
     *
     * @return iterable<string, array{array<string, mixed>, bool, bool, ?int}> the expiry claims, whether the
     *                                                                         caller requires an expiry,
     *                                                                         whether the token is accepted,
     *                                                                         and the seconds until it expires
     */
    public static function expiries(): iterable
    {
        yield 'a partner token without exp' => [[], true, false, null];
        yield 'a partner token whose exp is a string' => [['exp' => '4102444800'], true, false, null];
        yield 'a partner token whose exp is null' => [['exp' => null], true, false, null];
        yield 'a partner token that has expired' => [[], true, false, -60];
        yield 'a partner token that expires later' => [[], true, true, 300];
        yield 'a main-provider token without exp, as before' => [[], false, true, null];
        yield 'a main-provider token that has expired' => [[], false, false, -60];
    }

    /**
     * A sign-in partner's token must expire, so a copy of it stops working.
     * The main provider's tokens are accepted without one, as before.
     *
     * @param array<string, mixed> $expiry
     */
    #[DataProvider('expiries')]
    public function testOnlyACallerThatRequiresAnExpiryRefusesATokenWithoutOne(array $expiry, bool $requireExpiry, bool $accepted, ?int $expiresIn): void
    {
        if (null !== $expiresIn) {
            $expiry['exp'] = time() + $expiresIn;
        }
        [$privateKey, , $jwks] = self::signingKey();
        $token = JWT::encode($expiry + [
            'iss' => 'https://issuer.example.test',
            'aud' => 'synaplan',
            'sub' => 'partner-subject',
        ], $privateKey, 'RS256', 'partner-key');
        $validator = new JwtValidator(new MockHttpClient(new MockResponse($jwks)), new ArrayAdapter(), new NullLogger());

        $claims = $validator->validateToken($token, 'https://keys.example.test/certs', 'https://issuer.example.test', 'synaplan', requireExpiry: $requireExpiry);

        self::assertSame($accepted, null !== $claims);
    }

    /**
     * @return iterable<string, array{\Closure(array<string, mixed>, string, string): string}> builds the token
     *                                                                                         from the claims, the
     *                                                                                         provider's private key
     *                                                                                         and its public key
     */
    public static function forgeries(): iterable
    {
        yield 'signed with another key under the provider\'s key id' => [
            static fn (array $claims): string => JWT::encode($claims, self::signingKey()[0], 'RS256', 'partner-key'),
        ];
        yield 'claims changed after signing' => [
            static function (array $claims, string $privateKey): string {
                [$header, , $signature] = explode('.', JWT::encode($claims, $privateKey, 'RS256', 'partner-key'));

                return $header.'.'.self::base64Url((string) json_encode(['sub' => 'someone-else'] + $claims)).'.'.$signature;
            },
        ];
        yield 'no signature (alg none)' => [
            static fn (array $claims): string => self::base64Url('{"alg":"none","kid":"partner-key"}').'.'.self::base64Url((string) json_encode($claims)).'.',
        ];
        yield 'the public key used as an HMAC secret' => [
            static fn (array $claims, string $privateKey, string $publicKey): string => JWT::encode($claims, $publicKey, 'HS256', 'partner-key'),
        ];
    }

    /**
     * Everything but the signature is right, so only the signature check can refuse the token.
     *
     * @param \Closure(array<string, mixed>, string, string): string $forge
     */
    #[DataProvider('forgeries')]
    public function testATokenTheProviderDidNotSignIsRefused(\Closure $forge): void
    {
        [$privateKey, $publicKey, $jwks] = self::signingKey();
        $claims = ['iss' => 'https://issuer.example.test', 'aud' => 'synaplan', 'sub' => 'partner-subject', 'exp' => time() + 300];
        $validator = new JwtValidator(new MockHttpClient(new MockResponse($jwks)), new ArrayAdapter(), new NullLogger());
        $validate = static fn (string $token): ?array => $validator->validateToken($token, 'https://keys.example.test/certs', 'https://issuer.example.test', 'synaplan', requireExpiry: true);

        self::assertSame($claims, $validate(JWT::encode($claims, $privateKey, 'RS256', 'partner-key')));
        self::assertNull($validate($forge($claims, $privateKey, $publicKey)));
    }

    /**
     * @return iterable<string, array{string, mixed}> the token's header, and a key the provider lists before its own
     */
    public static function wrongJsonTypes(): iterable
    {
        yield 'alg is a list' => ['{"alg":["RS256"],"kid":"partner-key"}', null];
        yield 'alg is a number' => ['{"alg":256,"kid":"partner-key"}', null];
        yield 'a key that is no object' => ['{"alg":"RS256","kid":"partner-key"}', 'not-a-key'];
    }

    /** Anybody can send such a token, and a provider can publish such a key: both end as a refusal, not as a server error. */
    #[DataProvider('wrongJsonTypes')]
    public function testAWrongJsonTypeIsAnInvalidToken(string $header, mixed $extraKey): void
    {
        [, , $jwks] = self::signingKey();
        if (null !== $extraKey) {
            $jwks = (string) json_encode(['keys' => [$extraKey, ...json_decode($jwks, true)['keys']]]);
        }
        $token = self::base64Url($header).'.'.self::base64Url('{"sub":"partner-subject"}').'.'.self::base64Url('not-a-signature');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('JWT validation error', new IsType(NativeType::Array));
        $validator = new JwtValidator(new MockHttpClient(new MockResponse($jwks)), new ArrayAdapter(), $logger);

        self::assertNull($validator->validateToken($token, 'https://keys.example.test/certs', 'https://issuer.example.test'));
    }

    /**
     * @return array{string, string, string} a new private key, its public key, and the key set that publishes it
     */
    private static function signingKey(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $privateKey));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return [$privateKey, $details['key'], (string) json_encode(['keys' => [[
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => 'partner-key',
            'n' => self::base64Url($details['rsa']['n']),
            'e' => self::base64Url($details['rsa']['e']),
        ]]])];
    }

    /** A token in JWS form; its signature never verifies. */
    private static function unsignedJwt(): string
    {
        return self::base64Url('{"alg":"RS256","typ":"JWT","kid":"test-key"}').'.'.self::base64Url('{"sub":"s"}').'.'.self::base64Url('not-a-signature');
    }

    private static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
