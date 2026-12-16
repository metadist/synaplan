<?php

declare(strict_types=1);

namespace App\AI\Provider\Hetzner;

use App\AI\Exception\ProviderException;
use App\AI\Provider\HetznerProvider;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * `POST /v1/embeddings` on Hetzner (BGE M3, 1024 dimensions, the width of
 * the vector store).
 *
 * A batch counts as one request against the limit of 100 requests per minute
 * per model, so texts go up in batches. A 429 is not waited out here, since
 * embeddings also run inside web requests: the rate limit fails with its
 * `retry_after`, the spending cap with its own code, so the caller can tell
 * a pause from a cap an operator has to raise.
 *
 * @see https://docs.hetzner.com/ai/inference-api/api-usage/embeddings/
 */
final class HetznerEmbeddings
{
    /** Dense output width of BAAI/bge-m3. */
    public const DIMENSIONS = 1024;

    /** Texts per request; each may hold up to 8,192 tokens. */
    private const BATCH_SIZE = 64;

    public function __construct(
        private readonly string $url,
        private readonly ?HttpClientInterface $http,
    ) {
    }

    /**
     * @param list<string> $texts
     *
     * @return array{embeddings: list<list<float>>, usage: array{prompt_tokens: int, total_tokens: int}}
     */
    public function embed(string $key, string $model, array $texts): array
    {
        if (null === $this->http) {
            throw new \LogicException('Hetzner embeddings require the shared HTTP client.');
        }

        $embeddings = [];
        $promptTokens = 0;
        $totalTokens = 0;
        foreach (array_chunk($texts, self::BATCH_SIZE) as $batch) {
            $body = $this->request($key, $model, $batch);
            $data = is_array($body['data'] ?? null) ? $body['data'] : [];
            usort($data, static fn (array $a, array $b): int => (int) ($a['index'] ?? 0) <=> (int) ($b['index'] ?? 0));
            foreach ($data as $item) {
                $vector = $item['embedding'] ?? null;
                $embeddings[] = is_array($vector) ? array_map(static fn (mixed $v): float => (float) $v, array_values($vector)) : [];
            }
            $promptTokens += (int) ($body['usage']['prompt_tokens'] ?? 0);
            $totalTokens += (int) ($body['usage']['total_tokens'] ?? 0);
        }

        if (count($embeddings) !== count($texts)) {
            throw new ProviderException(sprintf('Hetzner returned %d embeddings for %d texts.', count($embeddings), count($texts)), HetznerProvider::PROVIDER_NAME);
        }

        return [
            'embeddings' => $embeddings,
            'usage' => ['prompt_tokens' => $promptTokens, 'total_tokens' => $totalTokens],
        ];
    }

    /**
     * @param list<string> $batch
     *
     * @return array<string, mixed>
     */
    private function request(string $key, string $model, array $batch): array
    {
        $response = $this->http->request('POST', $this->url, [
            'headers' => ['Authorization' => 'Bearer '.$key],
            'json' => ['model' => $model, 'input' => 1 === count($batch) ? $batch[0] : $batch, 'encoding_format' => 'float'],
        ]);
        $status = $response->getStatusCode();
        if ($status < 400) {
            return $response->toArray(false);
        }

        throw $this->failure($status, strtolower($response->getContent(false)), $model, $this->retryAfter($response));
    }

    private function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaders(false)['retry-after'][0] ?? '');

        return ctype_digit($value) ? (int) $value : null;
    }

    private function failure(int $status, string $content, string $model, ?int $retryAfter): ProviderException
    {
        return match (true) {
            429 === $status && str_contains($content, 'token limit') => new ProviderException(
                'The monthly spending cap of the Hetzner Inference token is reached. An administrator can raise it in the Hetzner Console.',
                HetznerProvider::PROVIDER_NAME,
                ['error_code' => HetznerFailure::CODE_SPENDING_CAP, 'status_code' => 429],
                429,
            ),
            429 === $status => new ProviderException(
                'Hetzner is receiving too many requests for this model right now (100 per minute per token). Try again in a moment.',
                HetznerProvider::PROVIDER_NAME,
                ['error_code' => HetznerFailure::CODE_RATE_LIMIT, 'status_code' => 429] + (null === $retryAfter ? [] : ['retry_after' => $retryAfter]),
                429,
            ),
            401 === $status && str_contains($content, 'inference error') => new ProviderException(
                sprintf('Hetzner does not offer the embedding model "%s".', $model),
                HetznerProvider::PROVIDER_NAME,
                ['error_code' => HetznerFailure::CODE_UNKNOWN_MODEL, 'requested_model' => $model, 'status_code' => 404],
                404,
            ),
            401 === $status || 403 === $status => new ProviderException(
                HetznerFailure::BAD_TOKEN_MESSAGE,
                HetznerProvider::PROVIDER_NAME,
                ['error_code' => HetznerFailure::CODE_BAD_TOKEN, 'status_code' => 401],
                401,
            ),
            default => new ProviderException(
                sprintf('Hetzner embedding error (HTTP %d).', $status),
                HetznerProvider::PROVIDER_NAME,
                ['status_code' => $status],
                $status,
            ),
        };
    }
}
