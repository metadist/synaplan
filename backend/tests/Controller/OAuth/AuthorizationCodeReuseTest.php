<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Entity\ExternalIdentity;
use App\Entity\OAuthToken;
use App\Entity\User;
use App\Repository\OAuthTokenRepository;
use App\Service\OAuth\Server\ClientAssertionVerifier;
use App\Service\OAuth\Server\OAuthServerFactory;
use App\Service\OAuth\Server\Psr7;
use App\Service\OAuth\Server\TokenCipher;
use Defuse\Crypto\Crypto;
use League\OAuth2\Server\Exception\OAuthServerException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An authorization code is good for one redemption. When it comes again with
 * everything its sign-in had, two may hold it: the caller gets nothing, and
 * what the code gave ends (RFC 6749, section 4.1.2). The person's link stays,
 * and so does everything else they connected.
 */
final class AuthorizationCodeReuseTest extends WebTestCase
{
    use CloudClientTrait;

    protected function setUp(): void
    {
        $this->bootCloud();
    }

    protected function tearDown(): void
    {
        $this->forgetFailedAuthentications();
        parent::tearDown();
    }

    public function testACodeThatComesAgainGetsNothingAndEndsWhatItGave(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');
        $tokens = $this->redeem($clientId, $code, $verifier);
        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']));

        $again = $this->redeem($clientId, $code, $verifier);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame('invalid_grant', $again['error']);
        self::assertArrayNotHasKey('access_token', $again);
        self::assertArrayNotHasKey('refresh_token', $again);
        $this->assertEnded($clientId, $tokens);
        $this->em->clear();
        self::assertSame(ExternalIdentity::STATUS_ACTIVE, $this->identities()->findOneByTriple('nextcloud', $clientId, 'ada')?->getStatus(), 'the link stays');
    }

    public function testWhatWasRefreshedSinceEndsToo(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');
        $first = $this->redeem($clientId, $code, $verifier);
        $second = $this->refresh($clientId, (string) $first['refresh_token']);
        $repeated = $this->refresh($clientId, (string) $first['refresh_token']);
        $third = $this->refresh($clientId, (string) $second['refresh_token']);
        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $third['access_token']));

        $this->redeem($clientId, $code, $verifier);

        foreach (['the newest pair' => $third, 'the pair of a repeated refresh' => $repeated] as $what => $tokens) {
            $this->assertEnded($clientId, $tokens, $what);
        }
    }

    public function testACodeThatRanOutMeanwhileEndsWhatItGaveAsWell(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');
        $tokens = $this->redeem($clientId, $code, $verifier);

        self::assertSame('invalid_grant', $this->redeem($clientId, $this->ranOut($code), $verifier)['error']);

        $this->assertEnded($clientId, $tokens);
    }

    public function testOnlyTheTokensOfThatCodeEnd(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        $user = $this->person();
        [$code, $verifier] = $this->code($clientId, $user, 'ada');
        $this->redeem($clientId, $code, $verifier);
        $others = [
            'the same cloud account, connected once more' => $this->grant($clientId, $user, 'ada'),
            'another account on the same cloud' => $this->grant($clientId, $user, 'grace'),
        ];

        $this->redeem($clientId, $code, $verifier);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        foreach ($others as $what => $tokens) {
            self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']), $what);
            $this->refresh($clientId, (string) $tokens['refresh_token']);
            self::assertResponseIsSuccessful($what);
        }
    }

    public function testOnlyTheCloudOfTheCodeCanEndItsTokens(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');
        $tokens = $this->redeem($clientId, $code, $verifier);
        $request = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->redirectUri(), 'code_verifier' => $verifier];

        $this->tokenRequest('a.b.c', ['client_id' => $clientId] + $request);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED, 'who does not prove to be the cloud');

        $this->host = 'cloud-'.bin2hex(random_bytes(4)).'.example.com';
        $this->reuseInitialAccessToken();
        $other = (string) $this->register(self::IAT)['client_id'];
        foreach (['the code' => $code, 'the code after it ran out' => $this->ranOut($code)] as $what => $presented) {
            $this->tokenRequest($this->assertion($other, '/oauth/token'), ['code' => $presented] + $request);
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, 'another cloud, '.$what);
        }

        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']));
        $this->refresh($clientId, (string) $tokens['refresh_token']);
        self::assertResponseIsSuccessful();
    }

    /**
     * The server of a cloud passes on whatever code a browser brings. Somebody
     * with an account there who came across an old code sends it with a
     * verifier of their own.
     */
    public function testAUsedCodeInTheSignInOfSomebodyElseEndsNothing(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');
        $tokens = $this->redeem($clientId, $code, $verifier);
        $anotherSignIn = ['code_verifier' => bin2hex(random_bytes(32))];

        foreach ([
            'the verifier of another sign-in' => [$code, $anotherSignIn],
            'the verifier of another sign-in, after the code ran out' => [$this->ranOut($code), $anotherSignIn],
            'no verifier' => [$code, ['code_verifier' => '']],
            'another redirect address' => [$code, ['redirect_uri' => $this->redirectUri().'/elsewhere']],
            'no redirect address' => [$code, ['redirect_uri' => '']],
        ] as $what => [$presented, $params]) {
            $refused = $this->redeem($clientId, $presented, $verifier, $params);
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, $what);
            self::assertArrayNotHasKey('access_token', $refused, $what);
            self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']), $what);
        }

        $this->refresh($clientId, (string) $tokens['refresh_token']);
        self::assertResponseIsSuccessful();
    }

    public function testABlankAroundACodeDoesNotMakeItAnother(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');

        $tokens = $this->redeem($clientId, ' '.$code."\n", $verifier);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']));

        $this->redeem($clientId, $code.' ', $verifier.' ');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertEnded($clientId, $tokens);
    }

    /** The refresh token is still good when the refresh begins; its grant ends before the new pair is stored. */
    public function testARefreshUnderWayEndsWithItsGrant(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        $tokens = $this->grant($clientId, $this->person(), 'ada');
        $id = (string) (static::getContainer()->get(TokenCipher::class)->open((string) $tokens['refresh_token'])['refresh_token_id'] ?? '');
        $this->loadedBeforeItWasRevoked($id);

        $this->assertRefusedByTheServer($clientId, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $tokens['refresh_token']]);

        self::assertSame([], $this->liveTokens($clientId), 'the pair it had stored by then');
    }

    /** The server lives longer than one request: the next sign-in does not ask about the token an earlier request refreshed. */
    public function testASignInAfterARefreshOfSomebodyElseStandsOnItsOwn(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        $ada = $this->person();
        $before = $this->grant($clientId, $ada, 'ada');
        $this->refresh($clientId, (string) $before['refresh_token']);
        self::assertResponseIsSuccessful();
        static::getContainer()->get(OAuthTokenRepository::class)->revokeAllForUser((int) $ada->getId());

        $tokens = $this->grant($clientId, $this->person(), 'grace');

        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']));
    }

    /**
     * The release before stored no code with the tokens: a refresh token named
     * the access token that came with it.
     */
    public function testAConnectionOfTheReleaseBeforeGoesOn(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');
        $tokens = $this->redeem($clientId, $code, $verifier);
        $connection = $this->em->getConnection();
        $accessId = $connection->fetchOne("SELECT BID FROM BOAUTHTOKENS WHERE BCLIENTID = ? AND BKIND = 'access'", [$clientId]);
        self::assertSame(1, (int) $connection->update('BOAUTHTOKENS', ['BPARENTID' => $accessId], ['BCLIENTID' => $clientId, 'BKIND' => OAuthToken::KIND_REFRESH]));
        self::assertSame(1, (int) $connection->update('BOAUTHTOKENS', ['BPARENTID' => null], ['BID' => $accessId]));
        $this->em->clear();

        $this->redeem($clientId, $code, $verifier);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        foreach ([1, 2] as $time) {
            $tokens = $this->refresh($clientId, (string) $tokens['refresh_token']);
            self::assertResponseIsSuccessful('refresh '.$time);
            self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']), 'refresh '.$time);
        }
    }

    /** The second request reads the code before the first one spent it, as on two web nodes. */
    public function testOfTwoRedemptionsAtTheSameMomentNoneKeepsTokens(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code, $verifier] = $this->code($clientId, $this->person(), 'ada');
        $tokens = $this->redeem($clientId, $code, $verifier);
        $id = (string) (static::getContainer()->get(TokenCipher::class)->open($code)['auth_code_id'] ?? '');
        $this->markSpent($id, false);
        $this->loadedBeforeItWasRevoked($id);

        $this->assertRefusedByTheServer($clientId, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $verifier,
        ]);

        $this->assertEnded($clientId, $tokens);
        self::assertSame([], $this->liveTokens($clientId), 'neither do those of the second request');
    }

    public function testACodeIsSpentOnce(): void
    {
        $clientId = (string) $this->register(self::IAT)['client_id'];
        [$code] = $this->code($clientId, $this->person(), 'ada');
        $id = (string) (static::getContainer()->get(TokenCipher::class)->open($code)['auth_code_id'] ?? '');
        $repository = static::getContainer()->get(OAuthTokenRepository::class);
        self::assertFalse($repository->isRevoked($id));

        self::assertTrue($repository->spendCode($id));
        self::assertTrue($repository->isRevoked($id), 'also for the rest of this request');
        self::assertFalse($repository->spendCode($id));
        self::assertFalse($repository->spendCode('unknown'));
    }

    /**
     * What the cloud holds after the person allowed it. The browser's session
     * is gone afterwards: what follows is the cloud's server.
     *
     * @return array{string, string} the code and its verifier
     */
    private function code(string $clientId, User $user, string $externalId): array
    {
        $verifier = bin2hex(random_bytes(32));
        $code = $this->consent($clientId, $user, $verifier, $externalId);
        $this->client->getCookieJar()->clear();

        return [$code, $verifier];
    }

    /** The same code as it reads when its five minutes are over. */
    private function ranOut(string $code): string
    {
        $cipher = static::getContainer()->get(TokenCipher::class);

        return Crypto::encryptWithPassword((string) json_encode(['expire_time' => time() - 1] + (array) $cipher->open($code)), $cipher->key());
    }

    /** From here on the server has the row in memory as it was, and the database says revoked: what another web node did meanwhile. */
    private function loadedBeforeItWasRevoked(string $id): void
    {
        $this->em->clear();
        self::assertFalse(static::getContainer()->get(OAuthTokenRepository::class)->find($id)?->isRevoked());
        $this->markSpent($id, true);
    }

    /**
     * Asks the server itself: a request through the kernel would read every
     * row anew.
     *
     * @param array<string, string> $params
     */
    private function assertRefusedByTheServer(string $clientId, array $params): void
    {
        $request = Request::create('/oauth/token', 'POST', $params + [
            'client_assertion_type' => ClientAssertionVerifier::TYPE,
            'client_assertion' => $this->assertion($clientId, '/oauth/token'),
        ]);
        try {
            static::getContainer()->get(OAuthServerFactory::class)->create()->respondToAccessTokenRequest(Psr7::request($request), Psr7::response());
            self::fail('the server gave tokens');
        } catch (OAuthServerException $e) {
            self::assertSame('invalid_grant', $e->getErrorType());
        }
    }

    private function markSpent(string $id, bool $spent): void
    {
        self::assertSame(1, (int) $this->em->getConnection()->update('BOAUTHTOKENS', ['BREVOKED' => (int) $spent], ['BID' => $id]));
    }

    /**
     * @param array<string, mixed> $tokens
     */
    private function assertEnded(string $clientId, array $tokens, string $what = ''): void
    {
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->readFilesWith((string) $tokens['access_token']), 'the access token '.$what);
        self::assertSame('invalid_grant', $this->refresh($clientId, (string) $tokens['refresh_token'])['error'] ?? null, 'the refresh token '.$what);
    }

    /**
     * @return list<string>
     */
    private function liveTokens(string $clientId): array
    {
        $this->em->clear();
        $live = static::getContainer()->get(OAuthTokenRepository::class)->findBy(['clientId' => $clientId, 'revoked' => false]);

        return array_values(array_filter(
            array_map(static fn (OAuthToken $token): string => $token->getKind(), $live),
            static fn (string $kind): bool => OAuthToken::KIND_ASSERTION !== $kind,
        ));
    }
}
