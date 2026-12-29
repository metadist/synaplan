<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\OpenAI;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Provider\OpenAI\OpenAIApiClient;
use App\AI\Provider\OpenAI\OpenAICurlTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OpenAIApiClientTest extends TestCase
{
    use OpenAIApiDouble;

    public function testTheExplicitKeyWinsAndTheKeyStoreAnswersOtherwise(): void
    {
        $store = $this->createStub(ProviderKeyStore::class);
        $store->method('getKey')->willReturnMap([['openai', 'stored-key']]);

        self::assertSame('explicit-key', (new OpenAIApiClient(new MockHttpClient(), new OpenAICurlTransport(new MockHttpClient()), 'explicit-key', $store))->key());
        self::assertSame('stored-key', (new OpenAIApiClient(new MockHttpClient(), new OpenAICurlTransport(new MockHttpClient()), '', $store))->key());
        self::assertNull((new OpenAIApiClient(new MockHttpClient(), new OpenAICurlTransport(new MockHttpClient())))->sdk());
    }

    public function testTheSdkClientIsBuiltOncePerKeyAndAgainWhenTheKeyChanges(): void
    {
        $store = $this->createStub(ProviderKeyStore::class);
        $store->method('getKey')->willReturnOnConsecutiveCalls('key-a', 'key-a', 'key-b');
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = $options['normalized_headers']['authorization'][0];

            return new MockResponse('{"object":"list","data":[]}');
        });
        $api = new OpenAIApiClient($http, new OpenAICurlTransport($http), null, $store);

        $first = $api->sdk();
        $first?->models()->list();

        self::assertSame($first, $api->sdk());

        $second = $api->sdk();
        $second?->models()->list();

        self::assertNotSame($first, $second);
        self::assertSame(['Authorization: Bearer key-a', 'Authorization: Bearer key-b'], $sent);
    }

    public function testAJsonPostCarriesTheBearerKeyTheBodyAndItsOptions(): void
    {
        $api = $this->api(httpResponses: [new MockResponse('ok')]);

        $api->postJson('https://api.openai.com/v1/audio/speech', ['input' => 'Hallo'], self::KEY, 120, ['Content-Type' => 'application/json'], ['buffer' => false])->getContent();

        $request = $this->http->requests()[0];
        self::assertSame(['POST', 'https://api.openai.com/v1/audio/speech', ['input' => 'Hallo'], 120.0], [$request['method'], $request['url'], $request['body'], $request['timeout']]);
        self::assertContains('Authorization: Bearer <secret>', $request['headers']);
    }

    public function testTheGptImageRequestGoesThroughTheCurlTransport(): void
    {
        $api = $this->api(curlAnswers: [['{"data":[]}', 200, '']]);

        self::assertSame(['{"data":[]}', 200, ''], $api->curlPostJson('https://api.openai.com/v1/images/generations', self::KEY, '{"n":1}', 120));
        self::assertSame([['url' => 'https://api.openai.com/v1/images/generations', 'body' => ['n' => 1], 'timeout' => 120]], $this->curlRequests);
    }
}
