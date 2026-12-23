<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Security;

use App\AI\Catalog\ProviderCatalog;
use App\Entity\Message;
use App\Service\Dav\DavException;
use App\Service\Dav\DavTarget;
use App\Service\Dav\WebDavClient;
use App\Service\Egress\EgressCall;
use App\Service\Egress\EgressConfig;
use App\Service\Egress\EgressHttpClient;
use App\Service\Egress\EgressMetrics;
use App\Service\Egress\EgressMode;
use App\Service\Egress\EgressPolicy;
use App\Service\Egress\EgressTypedUrlGuard;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Runner\OutboundWebhookRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\SavedTask\Graph\StepInputResolver;
use App\Service\Security\HostResolver;
use App\Service\Security\PinnedPublicHttpClient;
use App\Service\Security\SsrfGuard;
use App\Service\Tool\Custom\InvalidToolTemplateException;
use App\Service\Tool\Custom\OpenApiImporter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * A request to an address a person typed connects to the address that was
 * checked. The resolver here answers differently on every lookup, the way a
 * name with changing records does: the first answer is public, every later
 * one is private.
 */
final class OutboundAddressPinTest extends TestCase
{
    private const PUBLIC_ADDRESS = '93.184.216.34';
    private const PRIVATE_ADDRESS = '10.0.0.5';
    private const HOST = 'changing.example';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function tearDown(): void
    {
        putenv('EGRESS_PROXY');
        EgressConfig::setModeOverride(null);
    }

    public function testThePinningClientConnectsToTheCheckedAddress(): void
    {
        $client = new PinnedPublicHttpClient($this->http(), new SsrfGuard($this->steadyResolver()));

        $client->request('POST', 'https://'.self::HOST.'/mcp', ['resolve' => [self::HOST => self::PRIVATE_ADDRESS]])->getStatusCode();

        self::assertSame(self::PUBLIC_ADDRESS, $this->sent[0]['resolve'][self::HOST] ?? null, 'a pin of the caller is replaced');
    }

    public function testThePinningClientRefusesANameWhoseAnswerTurnedPrivate(): void
    {
        $client = new PinnedPublicHttpClient($this->http(), new SsrfGuard($this->changingResolver()));

        try {
            $client->request('POST', 'https://'.self::HOST.'/mcp');
            self::fail('The request must be refused.');
        } catch (TransportExceptionInterface) {
            self::assertSame([], $this->sent, 'nothing was sent');
        }
    }

    public function testThePinningClientRefusesAPrivateAddress(): void
    {
        $client = new PinnedPublicHttpClient($this->http(), new SsrfGuard($this->steadyResolver()));

        $this->expectException(TransportExceptionInterface::class);
        $client->request('GET', 'http://'.self::PRIVATE_ADDRESS.'/');
    }

    public function testTheOpenApiImportIsPinned(): void
    {
        $importer = new OpenApiImporter($this->http('{"openapi":"3.0.3","paths":{}}'), new SsrfGuard($this->steadyResolver()));

        try {
            $importer->previewFromUrl('https://'.self::HOST.'/openapi.json');
        } catch (InvalidToolTemplateException) {
            // An empty description is refused after the fetch; the fetch is what counts here.
        }

        self::assertSame(self::PUBLIC_ADDRESS, $this->sent[0]['resolve'][self::HOST] ?? null);
    }

    public function testTheOpenApiImportRefusesANameWhoseAnswerTurnedPrivate(): void
    {
        $importer = new OpenApiImporter($this->http(), new SsrfGuard($this->changingResolver()));

        try {
            $importer->previewFromUrl('https://'.self::HOST.'/openapi.json');
            self::fail('The import must be refused.');
        } catch (InvalidToolTemplateException) {
            self::assertSame([], $this->sent);
        }
    }

    public function testTheOutboundWebhookIsPinned(): void
    {
        $runner = new OutboundWebhookRunner($this->http(), new SsrfGuard($this->steadyResolver()), new StepInputResolver(), new NullLogger());

        $result = $runner->run($this->webhookNode(), $this->context());

        self::assertTrue($result->isSuccessful());
        self::assertSame(self::PUBLIC_ADDRESS, $this->sent[0]['resolve'][self::HOST] ?? null);
    }

    public function testTheOutboundWebhookRefusesANameWhoseAnswerTurnedPrivate(): void
    {
        $runner = new OutboundWebhookRunner($this->http(), new SsrfGuard($this->changingResolver()), new StepInputResolver(), new NullLogger());

        $result = $runner->run($this->webhookNode(), $this->context());

        self::assertFalse($result->isSuccessful());
        self::assertSame([], $this->sent);
    }

    public function testWebDavIsPinned(): void
    {
        $client = new WebDavClient($this->http(), new SsrfGuard($this->steadyResolver()));

        $client->exists(new DavTarget('https://'.self::HOST.'/dav/', 'ada', 'not-a-real-password'), '');

        self::assertSame(self::PUBLIC_ADDRESS, $this->sent[0]['resolve'][self::HOST] ?? null);
    }

    public function testWebDavRefusesANameWhoseAnswerTurnedPrivate(): void
    {
        $client = new WebDavClient($this->http(), new SsrfGuard($this->changingResolver()));

        try {
            $client->exists(new DavTarget('https://'.self::HOST.'/dav/', 'ada', 'not-a-real-password'), '');
            self::fail('The request must be refused.');
        } catch (DavException) {
            self::assertSame([], $this->sent);
        }
    }

    public function testBehindAProxyThePinningClientTellsTheProxyTheCheckedAddress(): void
    {
        // The chain the MCP services get: the pin, the client that checks
        // every connection, the egress client, the transport.
        $client = new PinnedPublicHttpClient(
            new NoPrivateNetworkHttpClient($this->behindProxy($this->http())),
            new SsrfGuard($this->steadyResolver()),
        );

        $client->request('POST', 'https://'.self::HOST.'/mcp', ['max_redirects' => 0])->getStatusCode();

        $this->assertProxyDialsTheCheckedAddress();
    }

    public function testBehindAProxyTheOpenApiImportTellsTheProxyTheCheckedAddress(): void
    {
        $importer = new OpenApiImporter($this->behindProxy($this->http('{"openapi":"3.0.3","paths":{}}')), new SsrfGuard($this->steadyResolver()));

        try {
            $importer->previewFromUrl('https://'.self::HOST.'/openapi.json');
        } catch (InvalidToolTemplateException) {
            // An empty description is refused after the fetch; the fetch is what counts here.
        }

        $this->assertProxyDialsTheCheckedAddress();
    }

    public function testBehindAProxyTheOutboundWebhookTellsTheProxyTheCheckedAddress(): void
    {
        $runner = new OutboundWebhookRunner($this->behindProxy($this->http()), new SsrfGuard($this->steadyResolver()), new StepInputResolver(), new NullLogger());

        self::assertTrue($runner->run($this->webhookNode(), $this->context())->isSuccessful());

        $this->assertProxyDialsTheCheckedAddress();
    }

    public function testBehindAProxyWebDavTellsTheProxyTheCheckedAddress(): void
    {
        $client = new WebDavClient($this->behindProxy($this->http()), new SsrfGuard($this->steadyResolver()));

        $client->exists(new DavTarget('https://'.self::HOST.'/dav/', 'ada', 'not-a-real-password'), '');

        $this->assertProxyDialsTheCheckedAddress();
    }

    public function testALocalWebDavTestServerIsNeitherPinnedNorMarked(): void
    {
        $client = new WebDavClient($this->behindProxy($this->http()), new SsrfGuard($this->steadyResolver()), true, 'dev');

        $client->exists(new DavTarget('http://'.self::HOST.'/dav/', 'ada', 'not-a-real-password'), '');

        self::assertCount(1, $this->sent);
        self::assertArrayNotHasKey('resolve', array_filter($this->sent[0], static fn (mixed $value): bool => [] !== $value));
        self::assertArrayNotHasKey(\CURLOPT_CONNECT_TO, $this->sent[0]['extra']['curl'] ?? []);
    }

    private function assertProxyDialsTheCheckedAddress(): void
    {
        self::assertCount(1, $this->sent);
        self::assertSame(
            [self::HOST.':443:'.self::PUBLIC_ADDRESS.':443'],
            $this->sent[0]['extra']['curl'][\CURLOPT_CONNECT_TO] ?? null,
            'The proxy is told the checked address, not the name.',
        );
        self::assertArrayNotHasKey(EgressCall::PINNED, $this->sent[0]['extra'] ?? [], 'The marker stays inside the egress client.');
    }

    /**
     * The egress client as an installation with an outbound proxy runs it:
     * mode `off`, `EGRESS_PROXY` set. A proxy resolves a host name itself,
     * so only a request marked as pinned keeps its checked address.
     */
    private function behindProxy(MockHttpClient $transport): EgressHttpClient
    {
        putenv('EGRESS_PROXY=http://127.0.0.1:9');
        EgressConfig::setModeOverride(EgressMode::Off);
        $config = new EgressConfig();
        $guard = new class implements EgressTypedUrlGuard {
            public function allows(string $url): bool
            {
                return true;
            }

            public function pins(string $host): array
            {
                return [];
            }
        };

        return new EgressHttpClient($transport, new EgressPolicy($config, $guard, ProviderCatalog::builtIn()), $config, $guard, new EgressMetrics());
    }

    private function http(string $body = '{}'): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($body): MockResponse {
            $this->sent[] = $options;

            return new MockResponse($body, ['http_code' => 200]);
        });
    }

    private function steadyResolver(): HostResolver
    {
        return new class implements HostResolver {
            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
    }

    private function changingResolver(): HostResolver
    {
        return new class implements HostResolver {
            private int $lookups = 0;

            public function addresses(string $host): array
            {
                return 1 === ++$this->lookups ? ['93.184.216.34'] : ['10.0.0.5'];
            }
        };
    }

    private function webhookNode(): TaskNode
    {
        return new TaskNode('w1', Capability::OutboundWebhook, [], [], ['url' => 'https://'.self::HOST.'/in', 'inputs' => ['text' => ['literal' => 'done']]]);
    }

    private function context(): NodeContext
    {
        return new NodeContext(new Message(), [], 1, ['language' => 'en'], ['saved_task_id' => 3, 'saved_task_run_id' => 8]);
    }
}
