<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Repository\ApiKeyRepository;
use App\Service\CodingClient\CodingLogin;
use App\Service\CodingClient\CodingLoginTickets;
use App\Tests\Trait\AuthenticatedTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * `kilo auth login <address>` from the first request to the first use of the
 * key, as Kilo Code and OpenCode do it.
 */
final class CodingClientLoginTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private User $person;
    private string $fullKey;

    /** @var array<string, list<string>> the cookies each login command holds, by its path */
    private array $curlMemory = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        // An address may start 60 logins an hour, and the count outlives a test run.
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('81.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254)));
        $em = static::getContainer()->get('doctrine')->getManager();
        $this->person = (new User())
            ->setMail('coding-login-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('coding-login-'.uniqid())
            ->setUserLevel('PRO');
        $this->person->setCreated(date('YmdHis'));
        $this->person->setEmailVerified(true);
        $em->persist($this->person);
        // The key copies the owner's id, so the owner needs one first.
        $em->flush();
        $this->fullKey = 'sk_'.bin2hex(random_bytes(20));
        $em->persist((new ApiKey())->setOwner($this->person)->setKey($this->fullKey)->setStatus('active')->setName('full')->setScopes(['*']));
        $em->flush();
    }

    public function testATerminalSignsInAndLoadsItsConfiguration(): void
    {
        $wellKnown = $this->signedOut('GET', '/.well-known/opencode');
        self::assertSame(200, $wellKnown->getStatusCode());
        self::assertStringContainsString('no-store', (string) $wellKnown->headers->get('Cache-Control'));
        /** @var array{auth: array{command: list<string>, env: string}, remote_config: array{url: string, headers: array<string, string>}} $discovery */
        $discovery = json_decode((string) $wellKnown->getContent(), true);
        self::assertSame('SYNAPLAN_API_KEY', $discovery['auth']['env']);
        self::assertSame(['Authorization' => 'Bearer {env:SYNAPLAN_API_KEY}'], $discovery['remote_config']['headers']);
        self::assertStringEndsWith('/v1/coding/config', $discovery['remote_config']['url']);
        $command = $discovery['auth']['command'];
        self::assertSame('curl', $command[0]);
        self::assertStringNotContainsString(' ', implode('', $command), 'the client prints it without quotes');
        $path = (string) parse_url($command[array_key_last($command)], \PHP_URL_PATH);
        $code = basename($path);
        self::assertStringStartsWith('wait=', $command[array_key_last($command) - 1]);
        parse_str($command[array_key_last($command) - 1], $form);

        $waiting = $this->terminal($path, $form);
        self::assertSame(429, $waiting->getStatusCode(), 'curl --retry asks again after a 429');
        self::assertSame('2', $waiting->headers->get('Retry-After'));
        $page = $this->signedOut('GET', $path);
        self::assertSame(302, $page->getStatusCode());
        self::assertStringEndsWith('/connect/coding?code='.$code, (string) $page->headers->get('Location'));

        self::assertSame(['status' => 'waiting', 'sameNetwork' => true], $this->state($code));
        self::assertSame([200, ['status' => 'approved']], $this->decide($code, true));

        $collected = $this->terminal($path, $form);
        self::assertSame(200, $collected->getStatusCode());
        self::assertStringStartsWith('text/plain', (string) $collected->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $collected->headers->get('Cache-Control'));
        $key = trim((string) $collected->getContent());
        self::assertMatchesRegularExpression('/^sk_[0-9a-f]{58}$/', $key);
        self::assertSame('connected', $this->state($code)['status']);
        self::assertSame(410, $this->terminal($path, $form)->getStatusCode(), 'the key is handed out once');
        self::assertSame(404, $this->decide($code, true)[0]);

        $stored = $this->keys()[0];
        self::assertSame(['models'], $stored->getScopes());
        self::assertStringStartsWith('Kilo Code / OpenCode, ', $stored->getName());

        $config = $this->signedOut('GET', '/v1/coding/config', $key);
        self::assertSame(200, $config->getStatusCode(), (string) $config->getContent());
        self::assertStringStartsWith('{', (string) $config->getContent());
        self::assertSame(200, $this->signedOut('GET', '/v1/models', $key)->getStatusCode());
        $this->assertReachesTheModelsOnly($key);
    }

    /** The person allowed the use of the models: not their connected services, files or assistants. */
    private function assertReachesTheModelsOnly(string $key): void
    {
        $question = ['messages' => [['role' => 'user', 'content' => 'What is in my calendar?']]];
        foreach ([['synaplan_tools' => ['mcp']], ['model' => 'assistant:contract-review']] as $more) {
            $refused = $this->signedOut('POST', '/v1/chat/completions', $key, (string) json_encode([...$question, ...$more]));
            self::assertSame(403, $refused->getStatusCode(), (string) $refused->getContent());
            self::assertSame('insufficient_scope', $this->json()['error']['code']);
        }
        foreach (['POST /v1/messages', 'POST /v1/embeddings', 'POST /mcp', 'GET /api/v1/files', 'GET /api/v1/chats', 'GET /api/v1/auth/me'] as $route) {
            [$method, $path] = explode(' ', $route);
            self::assertSame(403, $this->signedOut($method, $path, $key, 'POST' === $method ? '{}' : null)->getStatusCode(), $route);
        }
    }

    public function testADeniedTerminalGetsNoKey(): void
    {
        ['code' => $code, 'secret' => $secret] = $this->waitingTerminal();

        self::assertSame([200, ['status' => 'denied']], $this->decide($code, false));

        self::assertSame(403, $this->terminal('/oauth/cli/'.$code, ['wait' => $secret])->getStatusCode());
        self::assertSame('denied', $this->state($code)['status']);
        self::assertSame([], $this->keys());
    }

    public function testACodeNoTerminalWaitsWithCannotBeAllowed(): void
    {
        foreach ([CodingLogin::newCode(), 'nonsense', ''] as $code) {
            self::assertSame(['status' => 'expired', 'sameNetwork' => null], $this->state($code));
            self::assertSame(404, $this->decide($code, true)[0]);
        }
        self::assertSame(404, $this->terminal('/oauth/cli/nonsense', ['wait' => 'x'])->getStatusCode());
    }

    /**
     * The address stands in the browser history and in access logs, and a page
     * the person visits could ask from their own browser.
     */
    public function testOnlyTheLoginCommandCollectsTheKey(): void
    {
        ['code' => $code, 'secret' => $secret] = $this->waitingTerminal();
        self::assertSame(200, $this->decide($code, true)[0]);
        $path = '/oauth/cli/'.$code;

        foreach ([[], ['wait' => '1'], ['wait' => (time() + 600).'.'.str_repeat('0', 32)]] as $form) {
            self::assertSame(403, $this->terminal($path, $form)->getStatusCode());
        }
        foreach ([['HTTP_ORIGIN' => 'https://elsewhere.example'], ['HTTP_ORIGIN' => 'null'], ['HTTP_SEC_FETCH_SITE' => 'cross-site']] as $browser) {
            self::assertSame(403, $this->terminal($path, ['wait' => $secret], $browser)->getStatusCode());
        }
        self::assertSame([], $this->keys());

        self::assertSame(200, $this->terminal($path, ['wait' => $secret])->getStatusCode());
        self::assertCount(1, $this->keys());
    }

    /** On a shared computer other people can read the command in the list of running programs. */
    public function testWhenASecondProgramAsksNobodyGetsTheKey(): void
    {
        foreach ([false, true] as $isAllowed) {
            ['code' => $code, 'secret' => $secret] = $this->waitingTerminal();
            $path = '/oauth/cli/'.$code;
            self::assertSame(429, $this->terminal($path, ['wait' => $secret])->getStatusCode(), 'the first program asks on');
            if ($isAllowed) {
                self::assertSame(200, $this->decide($code, true)[0]);
            }

            self::assertSame(403, $this->otherProgram($path, ['wait' => $secret])->getStatusCode());

            self::assertSame('expired', $this->state($code)['status']);
            self::assertSame(404, $this->decide($code, true)[0]);
            self::assertSame(403, $this->terminal($path, ['wait' => $secret])->getStatusCode());
        }
        self::assertSame([], $this->keys());
    }

    public function testTheProofStaysWithTheCommand(): void
    {
        ['code' => $code] = $this->waitingTerminal();
        [$cookie] = $this->client->getResponse()->headers->getCookies();

        self::assertSame(['coding_login', '/oauth/cli/'.$code, true, 'strict', 0], [$cookie->getName(), $cookie->getPath(), $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getExpiresTime()]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $cookie->getValue());
    }

    public function testOnlyASignedInPersonDecides(): void
    {
        $code = $this->waitingTerminal()['code'];
        $body = (string) json_encode(['code' => $code, 'approve' => true]);

        self::assertSame(401, $this->signedOut('GET', '/api/v1/coding-client/login?code='.$code)->getStatusCode());
        self::assertSame(401, $this->signedOut('POST', '/api/v1/coding-client/login', null, $body)->getStatusCode());
        self::assertSame(401, $this->signedOut('GET', '/api/v1/coding-client')->getStatusCode());
        self::assertSame(401, $this->signedOut('GET', '/v1/coding/config')->getStatusCode());

        self::assertSame(403, $this->signedOut('POST', '/api/v1/coding-client/login', $this->fullKey, $body)->getStatusCode(), 'a key must not make another key');
        self::assertSame('waiting', $this->state($code)['status']);
    }

    public function testADecisionSentAsAFormIsRefused(): void
    {
        $code = $this->waitingTerminal()['code'];
        $this->authenticateClient($this->client, $this->person);

        $this->client->request('POST', '/api/v1/coding-client/login', ['code' => $code, 'approve' => '1']);

        self::assertSame(415, $this->client->getResponse()->getStatusCode());
        self::assertSame('waiting', $this->state($code)['status']);
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('incompleteDecisions')]
    public function testADecisionThatIsNotClearChangesNothing(array $body): void
    {
        $code = $this->waitingTerminal()['code'];
        $this->authenticateClient($this->client, $this->person);

        $this->client->request('POST', '/api/v1/coding-client/login', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['code' => $code, ...$body]));

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(['error' => 'invalid_request'], $this->json());
        self::assertSame('waiting', $this->state($code)['status'], 'the person may still allow it');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function incompleteDecisions(): iterable
    {
        yield 'no answer' => [[]];
        yield 'the answer as text' => [['approve' => 'true']];
        yield 'the answer as a number' => [['approve' => 1]];
        yield 'no code' => [['approve' => true, 'code' => null]];
        yield 'the network as text' => [['approve' => true, 'sameNetwork' => 'yes']];
    }

    public function testATerminalThatMovedIsShownToThePersonFirst(): void
    {
        ['code' => $code, 'secret' => $secret] = $this->waitingTerminal();
        self::assertTrue($this->state($code)['sameNetwork']);
        self::assertSame(429, $this->terminal('/oauth/cli/'.$code, ['wait' => $secret], ['REMOTE_ADDR' => '198.51.100.4'])->getStatusCode());

        self::assertSame([409, ['error' => 'network_changed']], $this->decide($code, true));

        self::assertSame(['status' => 'waiting', 'sameNetwork' => false], $this->state($code));
        self::assertSame([200, ['status' => 'approved']], $this->decide($code, true, false));
    }

    /**
     * Behind a reverse proxy the operator did not name, the terminal and the
     * browser both have the address of the proxy, wherever they are.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('unknownProxies')]
    public function testAProxyNobodyNamedIsNotTakenForTheSameNetwork(array $server): void
    {
        $this->client->setServerParameters([...$server, 'HTTP_HOST' => 'localhost']);
        ['code' => $code] = $this->waitingTerminal();

        self::assertSame(['status' => 'waiting', 'sameNetwork' => null], $this->state($code));
        self::assertSame([409, ['error' => 'network_changed']], $this->decide($code, true));
        self::assertSame([200, ['status' => 'approved']], $this->decide($code, true, null));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function unknownProxies(): iterable
    {
        yield 'it says so in a header' => [['REMOTE_ADDR' => sprintf('81.9.%d.%d', random_int(0, 255), random_int(1, 254)), 'HTTP_X_FORWARDED_FOR' => '93.184.216.34']];
        yield 'it runs on the same host and says nothing' => [['REMOTE_ADDR' => sprintf('172.18.%d.%d', random_int(0, 255), random_int(1, 254))]];
    }

    public function testATerminalThatMovedCanBeDeniedAtOnce(): void
    {
        ['code' => $code, 'secret' => $secret] = $this->waitingTerminal();
        $this->terminal('/oauth/cli/'.$code, ['wait' => $secret], ['REMOTE_ADDR' => '198.51.100.4']);

        self::assertSame([200, ['status' => 'denied']], $this->decide($code, false));
    }

    public function testTheAppNamesTheCommandAndTheModels(): void
    {
        $this->authenticateClient($this->client, $this->person);
        $this->client->request('GET', '/api/v1/coding-client');

        self::assertResponseIsSuccessful();
        $setup = $this->json();
        self::assertStringStartsWith('kilo auth login http', $setup['command']);
        self::assertStringEndsWith('/v1', $setup['apiBaseUrl']);
        self::assertIsList($setup['models']);
        self::assertSame(null === $setup['model'], [] === $setup['models']);
    }

    /** @return array<string, mixed> */
    private function state(string $code): array
    {
        $this->authenticateClient($this->client, $this->person);
        $this->client->request('GET', '/api/v1/coding-client/login?code='.$code);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $this->json();
    }

    /** @return array{int, array<string, mixed>} */
    private function decide(string $code, bool $approve, ?bool $sameNetwork = true): array
    {
        $this->authenticateClient($this->client, $this->person);
        $this->client->request('POST', '/api/v1/coding-client/login', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['code' => $code, 'approve' => $approve, 'sameNetwork' => $sameNetwork]));

        return [$this->client->getResponse()->getStatusCode(), $this->json()];
    }

    /** @return array{code: string, secret: string} a login whose command is running */
    private function waitingTerminal(): array
    {
        $ticket = static::getContainer()->get(CodingLoginTickets::class)->issue();
        self::assertSame(429, $this->terminal('/oauth/cli/'.$ticket['code'], ['wait' => $ticket['secret']])->getStatusCode());

        return $ticket;
    }

    /**
     * A question of the login command.
     *
     * @param array<array-key, mixed> $form
     * @param array<string, string>   $server
     */
    private function terminal(string $path, array $form, array $server = []): Response
    {
        $this->client->getCookieJar()->clear();
        foreach ($this->curlMemory[$path] ?? [] as $cookie) {
            $this->client->getCookieJar()->set(BrowserKitCookie::fromString($cookie));
        }
        $this->client->request('POST', $path, $form, server: $server);
        $answer = $this->client->getResponse();
        $given = array_map(strval(...), $answer->headers->getCookies());
        $this->curlMemory[$path] = [] === $given ? $this->curlMemory[$path] ?? [] : $given;

        return $answer;
    }

    /**
     * The same command in another program, which was given nothing yet.
     *
     * @param array{wait: string} $form
     */
    private function otherProgram(string $path, array $form): Response
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', $path, $form);

        return $this->client->getResponse();
    }

    /** A request without a session, at most with a key. */
    private function signedOut(string $method, string $path, ?string $key = null, ?string $body = null): Response
    {
        $this->client->getCookieJar()->clear();
        $server = null === $key ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$key];
        $this->client->request($method, $path, server: null === $body ? $server : [...$server, 'CONTENT_TYPE' => 'application/json'], content: $body);

        return $this->client->getResponse();
    }

    /** @return list<ApiKey> the keys the sign-ins created */
    private function keys(): array
    {
        return array_values(array_filter(
            static::getContainer()->get(ApiKeyRepository::class)->findBy(['ownerId' => $this->person->getId()]),
            static fn (ApiKey $key): bool => 'full' !== $key->getName(),
        ));
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
