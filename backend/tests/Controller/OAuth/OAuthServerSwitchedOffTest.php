<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Service\CodingClient\CodingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * With platform links off, Synaplan is no OAuth2 server for clouds: every
 * route of the server, its metadata, the keys it advertises and the consent
 * page answers 404. The routes come from the router, so a new one is covered
 * without touching this test, and every endpoint the metadata advertises
 * must be among them.
 */
final class OAuthServerSwitchedOffTest extends WebTestCase
{
    use CloudClientTrait;

    /** Where the OAuth2 server for clouds, its metadata, its keys and the consent API live. */
    private const PREFIXES = ['/oauth/', '/api/v1/oauth/', '/.well-known/oauth-authorization-server', '/.well-known/jwks.json'];

    /** Signs a terminal in and has nothing to do with clouds ({@see \App\Controller\CodingLoginController}). */
    private const NOT_THE_SERVER = '/oauth/cli/';

    protected function setUp(): void
    {
        $this->bootCloud();
    }

    protected function tearDown(): void
    {
        $this->forgetFailedAuthentications();
        parent::tearDown();
    }

    public function testEveryOAuthServerAndConsentRouteIsGoneWhilePlatformLinksAreOff(): void
    {
        $routes = $this->serverRoutes();
        self::assertNotSame([], $routes, 'No route starts with '.implode(', ', self::PREFIXES).'. The OAuth server moved: point PREFIXES at it.');
        $clientId = (string) $this->register(self::IAT)['client_id'];
        $verifier = bin2hex(random_bytes(32));
        $request = $this->pushedRequest($clientId, $verifier, 'ada');
        // The consent API is for signed-in people; a visitor is turned away before it.
        $this->authenticateClient($this->client, $this->person());
        $this->client->request('GET', '/api/v1/oauth/consent/'.$request);
        self::assertResponseIsSuccessful('the consent page knows the request, so its 404 below is the switch');

        $this->switchPlatformLinks(false);
        foreach ($routes as [$method, $path]) {
            $this->call($method, $path, $clientId, $request);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $method.' '.$path.' answers while platform links are off');
        }

        $this->switchPlatformLinks(true);
        foreach ($routes as [$method, $path]) {
            $fresh = str_contains($path, '{request}') ? $this->pushedRequest($clientId, $verifier, 'ada') : $request;
            $this->call($method, $path, $clientId, $fresh);
            self::assertNotSame(
                Response::HTTP_NOT_FOUND,
                $this->client->getResponse()->getStatusCode(),
                $method.' '.$path.' does not reach its controller while platform links are on, so its 404 while off proves nothing',
            );
        }

        $this->client->request('GET', '/.well-known/oauth-authorization-server');
        $advertised = array_filter(
            $this->json(),
            static fn (mixed $value, string $key): bool => str_ends_with($key, '_endpoint') || 'jwks_uri' === $key,
            \ARRAY_FILTER_USE_BOTH,
        );
        self::assertNotSame([], $advertised, 'the metadata names no endpoint');
        $paths = array_map(static fn (array $route): string => $route[1], $routes);
        foreach ($advertised as $key => $url) {
            self::assertContains((string) parse_url((string) $url, \PHP_URL_PATH), $paths, $key.' is advertised but not switched off here. Add its path to PREFIXES.');
        }
    }

    public function testATerminalSignsInWithoutPlatformLinks(): void
    {
        $this->switchPlatformLinks(false);

        $this->client->request('GET', self::NOT_THE_SERVER.CodingLogin::newCode());

        self::assertResponseRedirects();
    }

    /**
     * @return list<array{string, string}> method and path of every route of the server
     */
    private function serverRoutes(): array
    {
        $routes = [];
        foreach (static::getContainer()->get(RouterInterface::class)->getRouteCollection() as $route) {
            $path = $route->getPath();
            if (str_starts_with($path, self::NOT_THE_SERVER) || [] === array_filter(self::PREFIXES, static fn (string $prefix): bool => str_starts_with($path, $prefix))) {
                continue;
            }
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                if ('HEAD' !== $method) {
                    $routes[] = [$method, $path];
                }
            }
        }

        return $routes;
    }

    /**
     * Calls the route as the signed-in person, with a real client and a real
     * pushed request in its path.
     */
    private function call(string $method, string $path, string $clientId, string $request): void
    {
        $values = ['{clientId}' => $clientId, '{request}' => $request];
        $uri = strtr($path, $values);
        if (1 === preg_match('/\{\w+\}/', $uri, $unknown)) {
            self::fail($path.' has a parameter '.$unknown[0].' this test cannot fill. Add a value for it in call().');
        }
        $this->client->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
    }
}
