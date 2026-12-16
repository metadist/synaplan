<?php

declare(strict_types=1);

namespace App\AI\Provider\Hetzner;

use App\AI\Exception\ProviderException;
use App\AI\Provider\HetznerProvider;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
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
        try {
            $response = $this->http->request('POST', $this->url, [
                'headers' => ['Authorization' => 'Bearer '.$key],
                'json' => ['model' => $model, 'input' => 1 === count($batch) ? $batch[0] : $batch, 'encoding_format' => 'float'],
            ]);
            $status = $response->getStatusCode();
            if ($status < 400) {
                return $response->toArray(false);
            }
            $body = substr($response->getContent(false), 0, ProviderException::TEXT_EXCERPT_CHARS);
            $retryAfter = $this->retryAfter($response);
        } catch (ExceptionInterface $e) {
            throw HetznerFailure::unreachable($e);
        }

        $fallback = new ProviderException(sprintf('Hetzner embedding error (HTTP %d).', $status), HetznerProvider::PROVIDER_NAME, ['status_code' => $status], $status);

        throw HetznerFailure::fromStatus($status, $body, $model, $retryAfter, null) ?? $fallback;
    }

    private function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaders(false)['retry-after'][0] ?? '');

        return ctype_digit($value) ? (int) $value : null;
    }
}
