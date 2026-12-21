<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Security;

use App\Service\Security\FixtureAddressHttpClient;
use App\Service\Security\FixtureHostResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * A request pinned to the address the test resolver invents never reaches the
 * transport; every other request passes unchanged.
 */
final class FixtureAddressHttpClientTest extends TestCase
{
    /** @var list<array{url: string, options: array<string, mixed>}> */
    private array $sent = [];

    public function testARequestPinnedToTheInventedAddressFailsAndSendsNothing(): void
    {
        $this->assertRefused(
            fn (): mixed => $this->client()->request('GET', 'https://files.example.org/data', [
                'resolve' => ['files.example.org' => FixtureHostResolver::PUBLIC_ADDRESS],
            ]),
            'files.example.org',
        );
        self::assertSame([], $this->sent);
    }

    public function testARequestPinnedToARealAddressPasses(): void
    {
        $response = $this->client()->request('GET', 'https://api.example.com/v1', [
            'resolve' => ['api.example.com' => '198.51.100.7'],
        ]);

        self::assertSame('ok', $response->getContent());
        self::assertCount(1, $this->sent);
        self::assertSame('https://api.example.com/v1', $this->sent[0]['url']);
        self::assertSame(['api.example.com' => '198.51.100.7'], $this->sent[0]['options']['resolve']);
    }

    public function testAPinOfAnotherHostInTheSameMapDoesNotStopTheRequest(): void
    {
        $pins = ['api.example.com' => '198.51.100.7', 'files.example.org' => FixtureHostResolver::PUBLIC_ADDRESS];

        $response = $this->client()->request('GET', 'https://api.example.com/v1', ['resolve' => $pins]);

        self::assertSame('ok', $response->getContent());
        self::assertCount(1, $this->sent);
        self::assertSame($pins, $this->sent[0]['options']['resolve']);
    }

    public function testThePinIsFoundWhateverTheSpellingOfTheHost(): void
    {
        $this->assertRefused(
            fn (): mixed => $this->client()->request('GET', 'https://Files.Example.ORG./data', [
                'resolve' => ['files.example.org' => FixtureHostResolver::PUBLIC_ADDRESS],
            ]),
            'files.example.org',
        );
    }

    public function testAPinGivenAsADefaultOptionIsChecked(): void
    {
        $client = $this->client()->withOptions([
            'resolve' => ['invented.example' => FixtureHostResolver::PUBLIC_ADDRESS],
        ]);

        $this->assertRefused(fn (): mixed => $client->request('GET', 'https://invented.example/dav'), 'invented.example');
        self::assertSame('ok', $client->request('GET', 'https://api.example.com/v1')->getContent());
    }

    public function testADefaultPinSurvivesALaterChangeOfOtherOptions(): void
    {
        $client = $this->client()
            ->withOptions(['resolve' => ['invented.example' => FixtureHostResolver::PUBLIC_ADDRESS]])
            ->withOptions(['headers' => ['X-Test' => '1']]);

        $this->assertRefused(fn (): mixed => $client->request('GET', 'https://invented.example/dav'), 'invented.example');
    }

    public function testThePinOfTheRequestWinsOverTheDefaultPin(): void
    {
        $invented = $this->client()->withOptions([
            'resolve' => ['cloud.example' => FixtureHostResolver::PUBLIC_ADDRESS],
        ]);
        $response = $invented->request('GET', 'https://cloud.example/dav', [
            'resolve' => ['cloud.example' => '198.51.100.7'],
        ]);
        self::assertSame('ok', $response->getContent());

        $real = $this->client()->withOptions(['resolve' => ['cloud.example' => '198.51.100.7']]);
        $this->assertRefused(
            fn (): mixed => $real->request('GET', 'https://cloud.example/dav', [
                'resolve' => ['cloud.example' => FixtureHostResolver::PUBLIC_ADDRESS],
            ]),
            'cloud.example',
        );
    }

    public function testARelativeUrlTakesItsHostFromTheBaseUri(): void
    {
        $pins = ['invented.example' => FixtureHostResolver::PUBLIC_ADDRESS];

        $this->assertRefused(
            fn (): mixed => $this->client()->request('GET', '/dav', ['base_uri' => 'https://invented.example', 'resolve' => $pins]),
            'invented.example',
        );
        $this->assertRefused(
            fn (): mixed => $this->client()->withOptions(['base_uri' => 'https://invented.example'])->request('GET', '/dav', ['resolve' => $pins]),
            'invented.example',
        );

        $response = $this->client()->request('GET', '/v1', ['base_uri' => 'https://api.example.com', 'resolve' => $pins]);
        self::assertSame('ok', $response->getContent());
    }

    public function testEveryPinCountsWhenTheRequestNamesNoHost(): void
    {
        $this->assertRefused(
            fn (): mixed => $this->client()->request('GET', '/dav', [
                'resolve' => ['invented.example' => FixtureHostResolver::PUBLIC_ADDRESS],
            ]),
            'invented.example',
        );
    }

    public function testARequestWithoutAPinPasses(): void
    {
        self::assertSame('ok', $this->client()->request('GET', 'https://api.example.com/v1')->getContent());
        self::assertCount(1, $this->sent);
    }

    public function testAClientWithOtherOptionsKeepsTheGuard(): void
    {
        $client = $this->client()->withOptions(['headers' => ['X-Test' => '1']]);

        self::assertInstanceOf(FixtureAddressHttpClient::class, $client);
        $this->expectException(TransportExceptionInterface::class);
        $client->request('GET', 'https://cloud.example/dav', [
            'resolve' => ['cloud.example' => FixtureHostResolver::PUBLIC_ADDRESS],
        ]);
    }

    public function testResponsesStreamThroughTheTransport(): void
    {
        $client = $this->client();
        $response = $client->request('GET', 'https://api.example.com/v1');

        $body = '';
        foreach ($client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
        }

        self::assertSame('ok', $body);
    }

    /** The call fails in the words of an unknown host, and the transport sent nothing for it. */
    private function assertRefused(callable $call, string $host): void
    {
        $before = \count($this->sent);
        try {
            $call();
            self::fail('The request reached the transport.');
        } catch (TransportExceptionInterface $e) {
            self::assertStringStartsWith('Could not resolve host: '.$host.' ', $e->getMessage());
        }

        self::assertCount($before, $this->sent);
    }

    private function client(): FixtureAddressHttpClient
    {
        return new FixtureAddressHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sent[] = ['url' => $url, 'options' => $options];

            return new MockResponse('ok');
        }));
    }
}
