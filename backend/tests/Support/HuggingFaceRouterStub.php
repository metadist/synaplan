<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyCatalog;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Service\HuggingFaceRouterPins;
use App\AI\Service\ProviderModelInventory;
use App\Repository\ConfigRepository;
use App\Service\Security\EncryptionService;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The HuggingFace endpoints the model health check reads, as a stub: the
 * token check (`whoami-v2`), the router's model list and its single-model
 * address. A test sets which partners serve which model and how the token
 * and the list answer, then reads back what was requested.
 */
final class HuggingFaceRouterStub
{
    public const WHOAMI_URL = 'https://huggingface.co/api/whoami-v2';
    public const FAKE_TOKEN = 'unit-test-provider-key-0123456789';

    /** @var array<string, list<array<string, mixed>>> model id => its `providers` */
    public array $models = [];

    public int $whoamiStatus = 200;

    /** Status of the model list; the single-model address keeps answering. */
    public int $listStatus = 200;

    /** Replaces the list body when set, for a list that is no list. */
    public ?string $listBody = null;

    /** Status of every single-model answer when set, whatever the model. */
    public ?int $modelStatus = null;

    /** @var list<array{method: string, url: string, authorization: string|null}> */
    public array $requests = [];

    /**
     * @param array<string, list<array<string, mixed>>> $models
     */
    public function __construct(array $models = [])
    {
        $this->models = $models;
    }

    /**
     * One entry of a model's `providers`, shaped as the router answers it.
     *
     * @return array<string, mixed>
     */
    public static function partner(string $slug, string $status = 'live', bool $priced = true): array
    {
        $partner = [
            'provider' => $slug,
            'status' => $status,
            'context_length' => 262144,
            'supports_tools' => true,
            'provider_name' => ucfirst($slug),
        ];
        if ($priced) {
            $partner['pricing'] = ['input' => 0.75, 'output' => 3.5];
        }

        return $partner;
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

    public function keyStore(ConfigRepository $config, ?string $token = self::FAKE_TOKEN): ProviderKeyStore
    {
        return new ProviderKeyStore(
            $config,
            new EncryptionService('unit-test-secret', new NullLogger()),
            new NullLogger(),
            new ProviderKeyCatalog(ProviderCatalog::builtIn()),
            null === $token ? [] : [HuggingFaceRouterPins::PROVIDER => $token],
        );
    }

    public function inventory(ConfigRepository $config, ?string $token = self::FAKE_TOKEN): ProviderModelInventory
    {
        return new ProviderModelInventory(
            $this->client(),
            $this->keyStore($config, $token),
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
        if (self::WHOAMI_URL === $url) {
            return self::json(['name' => 'unit-test'], $this->whoamiStatus);
        }

        if (HuggingFaceRouterPins::MODELS_URL === $url) {
            if (null !== $this->listBody) {
                return new MockResponse($this->listBody, ['http_code' => $this->listStatus]);
            }

            $rows = [];
            foreach ($this->models as $id => $providers) {
                $rows[] = self::model($id, $providers);
            }

            return self::json(['object' => 'list', 'data' => $rows], $this->listStatus);
        }

        $prefix = HuggingFaceRouterPins::MODELS_URL.'/';
        if (!str_starts_with($url, $prefix)) {
            return self::json(['error' => 'unexpected request'], 500);
        }
        if (null !== $this->modelStatus) {
            return self::json(['error' => 'stubbed status'], $this->modelStatus);
        }

        // Case-sensitive, like the router's own single-model address.
        $id = rawurldecode(substr($url, strlen($prefix)));
        if (!isset($this->models[$id])) {
            return self::json(['error' => 'Chat completion model not found'], 404);
        }

        return self::json(['data' => self::model($id, $this->models[$id])], 200);
    }

    /**
     * @param list<array<string, mixed>> $providers
     *
     * @return array<string, mixed>
     */
    private static function model(string $id, array $providers): array
    {
        return [
            'id' => $id,
            'object' => 'model',
            'owned_by' => explode('/', $id)[0],
            'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
            'providers' => $providers,
        ];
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
