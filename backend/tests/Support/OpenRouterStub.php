<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Service\OpenRouterServedModels;
use App\AI\Service\ProviderModelInventory;
use App\Repository\ConfigRepository;
use App\Service\Security\EncryptionService;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The OpenRouter endpoints the model health check reads, as a stub: the key
 * check (`/key`), the public model list and the hosts of one model. A test
 * sets which models are listed and how the key and the list answer, then
 * reads back what was requested.
 */
final class OpenRouterStub
{
    public const KEY_URL = 'https://openrouter.ai/api/v1/key';
    public const FAKE_KEY = 'unit-test-provider-key-0123456789';

    /** @var array<string, int> listed model id => number of hosts that serve it */
    public array $models = [];

    /**
     * Ids the list does not name while their own address answers, as
     * OpenRouter does for a routing suffix (`lab/model:nitro`).
     *
     * @var array<string, int> model id => number of hosts
     */
    public array $unlisted = [];

    public int $keyStatus = 200;

    /** Status of the model list; the address of one model keeps answering. */
    public int $listStatus = 200;

    /** Replaces the list body when set, for a list that is no list. */
    public ?string $listBody = null;

    /** Status of every single-model answer when set, whatever the model. */
    public ?int $modelStatus = null;

    /** @var list<array{method: string, url: string, authorization: string|null}> */
    public array $requests = [];

    /**
     * @param array<string, int> $models
     */
    public function __construct(array $models = [])
    {
        $this->models = $models;
    }

    public static function endpointsUrl(string $id): string
    {
        return OpenRouterServedModels::MODELS_URL.'/'.$id.'/endpoints';
    }

    public function client(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'authorization' => self::authorization($options),
            ];

            return $this->answer($url);
        });
    }

    public function keyStore(ConfigRepository $config, ?string $key = self::FAKE_KEY): ProviderKeyStore
    {
        return new ProviderKeyStore(
            $config,
            new EncryptionService('unit-test-secret', new NullLogger()),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
            null === $key ? [] : [OpenRouterServedModels::PROVIDER => $key],
        );
    }

    public function inventory(ConfigRepository $config, ?string $key = self::FAKE_KEY): ProviderModelInventory
    {
        return new ProviderModelInventory(
            $this->client(),
            $this->keyStore($config, $key),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
        );
    }

    /**
     * @return list<string> the requested URLs, in order
     */
    public function urls(): array
    {
        return array_column($this->requests, 'url');
    }

    private function answer(string $url): MockResponse
    {
        if (self::KEY_URL === $url) {
            return self::json(['data' => ['label' => 'unit-test', 'limit' => null]], $this->keyStatus);
        }

        if (OpenRouterServedModels::MODELS_URL === $url) {
            if (null !== $this->listBody) {
                return new MockResponse($this->listBody, ['http_code' => $this->listStatus]);
            }

            return self::json(['data' => array_map(self::model(...), array_keys($this->models))], $this->listStatus);
        }

        $prefix = OpenRouterServedModels::MODELS_URL.'/';
        if (!str_starts_with($url, $prefix) || !str_ends_with($url, '/endpoints')) {
            return self::json(['error' => 'unexpected request'], 500);
        }
        if (null !== $this->modelStatus) {
            return self::json(['error' => ['message' => 'stubbed status', 'code' => $this->modelStatus]], $this->modelStatus);
        }

        $id = substr($url, strlen($prefix), -strlen('/endpoints'));
        $hosts = $this->models[$id] ?? $this->unlisted[$id] ?? null;
        if (null === $hosts) {
            return self::json(['error' => ['message' => 'Not Found', 'code' => 404]], 404);
        }

        return self::json(['data' => self::model($id) + ['endpoints' => self::hosts($id, $hosts)]], 200);
    }

    /**
     * @return array<string, mixed>
     */
    private static function model(string $id): array
    {
        return [
            'id' => $id,
            'name' => $id,
            'created' => 1780000000,
            'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function hosts(string $id, int $count): array
    {
        $hosts = [];
        for ($i = 1; $i <= $count; ++$i) {
            $hosts[] = [
                'name' => sprintf('Host %d | %s', $i, $id),
                'provider_name' => sprintf('Host %d', $i),
                'context_length' => 262144,
                'pricing' => ['prompt' => '0.0000006', 'completion' => '0.0000022'],
                'status' => 0,
            ];
        }

        return $hosts;
    }

    /**
     * @param array<mixed> $body
     */
    private static function json(array $body, int $status): MockResponse
    {
        return new MockResponse(
            json_encode($body, \JSON_THROW_ON_ERROR),
            ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']],
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function authorization(array $options): ?string
    {
        foreach ((array) ($options['headers'] ?? []) as $name => $value) {
            $line = is_int($name) ? (string) $value : $name.': '.(is_array($value) ? implode(',', $value) : (string) $value);
            if (0 === stripos($line, 'authorization:')) {
                return trim(substr($line, strlen('authorization:')));
            }
        }

        return null;
    }
}
