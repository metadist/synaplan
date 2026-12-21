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
        $client = $this->client();

        try {
            $client->request('GET', 'https://files.example.org/data', [
                'resolve' => ['files.example.org' => FixtureHostResolver::PUBLIC_ADDRESS],
            ]);
            self::fail('The request reached the transport.');
        } catch (TransportExceptionInterface $e) {
            self::assertStringStartsWith('Could not resolve host: files.example.org', $e->getMessage());
        }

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

    private function client(): FixtureAddressHttpClient
    {
        return new FixtureAddressHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sent[] = ['url' => $url, 'options' => $options];

            return new MockResponse('ok');
        }));
    }
}
