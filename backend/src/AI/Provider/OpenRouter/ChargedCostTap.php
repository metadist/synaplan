<?php

declare(strict_types=1);

namespace App\AI\Provider\OpenRouter;

use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads what OpenRouter charged for a chat completion off the wire.
 *
 * OpenRouter reports the charged amount in US dollars as `usage.cost`. The
 * OpenAI PHP client keeps only the token counts of `usage`, so the amount is
 * read here, from the bytes the client receives: the one JSON document of a
 * plain answer, or the `data:` lines of a stream, whose last one carries the
 * usage. The bytes pass through unchanged.
 *
 * With a key of the upstream lab stored at OpenRouter ("bring your own key"),
 * `cost` is OpenRouter's fee only and `cost_details.upstream_inference_cost`
 * is what the lab charged; both are owed.
 *
 * One call at a time: {@see take()} returns the amount of the last chat
 * completion that finished and forgets it.
 */
final class ChargedCostTap implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    private const CHAT_COMPLETIONS = '/chat/completions';

    private ?float $cost = null;

    public function __construct(HttpClientInterface $client)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ('POST' !== strtoupper($method) || !str_ends_with((string) parse_url($url, \PHP_URL_PATH), self::CHAT_COMPLETIONS)) {
            return $this->client->request($method, $url, $options);
        }

        $this->cost = null;
        $body = new ChargedCostBody();

        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($body): iterable {
            // Ask for the timeout first: a chunk that reports a quiet wire
            // throws on every other question until that one was asked.
            if (!$chunk->isTimeout()) {
                if ($chunk->isLast()) {
                    $this->cost = $body->end();
                } elseif (!$chunk->isFirst()) {
                    $body->add($chunk->getContent());
                }
            }

            yield $chunk;
        });
    }

    /**
     * US dollars charged for the last chat completion, or null when it named
     * no amount.
     */
    public function take(): ?float
    {
        $cost = $this->cost;
        $this->cost = null;

        return $cost;
    }
}
