<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\AI\Messages\GatewayAutoResearch;
use App\AI\Messages\MessagesGateway;
use App\AI\Messages\MessagesTokenCount;
use App\Controller\MessagesApiController;
use App\Entity\User;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

final class MessagesApiControllerCountTokensTest extends TestCase
{
    public function testTheCheckedBodyIsForwardedAndTheCountComesBack(): void
    {
        $sent = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = ['url' => $url, 'body' => $options['body'], 'headers' => $options['headers']];

            return new MockResponse('{"input_tokens":12}', ['http_code' => 200]);
        });

        $response = $this->controller($client, ['ok' => true, 'api_key' => 'sk-ant-test-fake', 'body' => ['model' => 'claude-up', 'messages' => []]])
            ->countTokens(Request::create('/v1/messages/count_tokens', 'POST'), $this->createStub(User::class));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"input_tokens":12}', $response->getContent());
        self::assertSame('https://api.anthropic.test/v1/messages/count_tokens', $sent['url']);
        self::assertSame('{"model":"claude-up","messages":[]}', $sent['body']);
        self::assertContains('x-api-key: sk-ant-test-fake', $sent['headers']);
    }

    public function testARefusalKeepsItsStatusAndRetryAfter(): void
    {
        $response = $this->controller(new MockHttpClient(), [
            'ok' => false, 'status' => 429, 'error_type' => 'rate_limit_error', 'message' => 'Too many token counts.', 'headers' => ['Retry-After' => '7'],
        ])->countTokens(Request::create('/v1/messages/count_tokens', 'POST'), $this->createStub(User::class));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('7', $response->headers->get('Retry-After'));
        self::assertSame('rate_limit_error', json_decode((string) $response->getContent(), true)['error']['type']);
    }

    public function testAnUnreachableProviderIsA502WithoutInternalDetail(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => throw new TransportException('Could not resolve host internal-proxy.local'));

        $response = $this->controller($client, ['ok' => true, 'api_key' => 'sk-ant-test-fake', 'body' => ['messages' => []]])
            ->countTokens(Request::create('/v1/messages/count_tokens', 'POST'), $this->createStub(User::class));

        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('internal-proxy', (string) $response->getContent());
    }

    public function testAProviderRefusingItsKeyIsA502NotA401(): void
    {
        $client = new MockHttpClient(new MockResponse('{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key sk-ant-test-fake"}}', ['http_code' => 401]));

        $response = $this->controller($client, ['ok' => true, 'api_key' => 'sk-ant-test-fake', 'body' => ['messages' => []]])
            ->countTokens(Request::create('/v1/messages/count_tokens', 'POST'), $this->createStub(User::class));

        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('sk-ant', (string) $response->getContent());
        self::assertStringContainsString('api_error', (string) $response->getContent());
    }

    /**
     * @param array<string, mixed> $prepared
     */
    private function controller(MockHttpClient $client, array $prepared): MessagesApiController
    {
        $config = $this->createStub(MessagesGatewayConfig::class);
        $config->method('upstreamUrl')->willReturn('https://api.anthropic.test/');
        $count = $this->createStub(MessagesTokenCount::class);
        $count->method('prepare')->willReturn($prepared);

        return new MessagesApiController(
            $this->createStub(MessagesGateway::class),
            $config,
            $client,
            new NullLogger(),
            $this->createStub(GatewayAutoResearch::class),
            $count,
        );
    }
}
