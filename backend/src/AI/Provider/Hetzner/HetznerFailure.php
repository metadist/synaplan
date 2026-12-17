<?php

declare(strict_types=1);

namespace App\AI\Provider\Hetzner;

use App\AI\Exception\ProviderException;
use App\AI\Provider\HetznerProvider;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Exceptions\ServerException;
use OpenAI\Exceptions\UnserializableResponse;
use Psr\Http\Message\ResponseInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Turns a failed Hetzner call into a {@see ProviderException} whose
 * structured context the chat failure classifier reads.
 *
 * Two answers are ambiguous on the wire, and the user needs to tell them apart:
 *   - 429 `ResourceExhausted - token limit exceeded` is the token's monthly
 *     spending cap: no retry helps until an operator raises it. The other
 *     429 (`rate limit exceeded`) passes after `Retry-After`.
 *   - 401 `inference error: Unauthorized` names an unknown, misspelled or
 *     retired model; a plain 401 `unauthorized` is a bad token.
 *
 * Hetzner says its wording may change. A wording this class does not know
 * keeps the plain status meaning (429 rate limit, 401 bad key), which is the
 * behavior every other provider has.
 *
 * @see https://docs.hetzner.com/ai/inference-api/troubleshooting/error-codes/
 */
final class HetznerFailure
{
    public const CODE_SPENDING_CAP = 'quota_exceeded';
    public const CODE_UNKNOWN_MODEL = 'model_not_found';
    public const CODE_RATE_LIMIT = 'rate_limit_exceeded';
    public const CODE_BAD_TOKEN = 'invalid_api_key';

    private const SPENDING_CAP_MARKER = 'token limit exceeded';
    private const UNKNOWN_MODEL_MARKER = 'inference error';
    private const BAD_TOKEN_MESSAGE = 'Hetzner rejected the Inference token. Check HETZNER_API_KEY under Admin → AI infrastructure → Providers & keys.';
    private const UNKNOWN_MODEL_MESSAGE = 'Hetzner does not offer the model "%s" (unknown or retired). Pick another model.';
    private const SPENDING_CAP_MESSAGE = 'The monthly spending cap of the Hetzner Inference token is reached. An administrator can raise it in the Hetzner Console (project → Inference → the token → Spending cap).';
    private const RATE_LIMIT_MESSAGE = 'Hetzner is receiving too many requests for this model right now (100 per minute per token). Try again in a moment.';

    private function __construct()
    {
    }

    public static function translate(ProviderException $error, string $model): ProviderException
    {
        $response = self::responseOf($error);
        if (null === $response) {
            return $error;
        }

        $status = $response->getStatusCode();

        return self::fromStatus($status, self::bodyOf($response), $model, self::retryAfter($response), $error)
            ?? self::withStatus($error, $status);
    }

    /**
     * The failure a Hetzner status and body stand for, or null when the
     * status needs no Hetzner reading (a 400, 413 or 5xx keeps its own
     * meaning). Shared by chat, vision and embeddings, so each says the same.
     */
    public static function fromStatus(int $status, string $body, string $model, ?int $retryAfter, ?\Throwable $previous): ?ProviderException
    {
        $body = strtolower($body);

        return match (true) {
            429 === $status && str_contains($body, self::SPENDING_CAP_MARKER) => self::failure(
                self::SPENDING_CAP_MESSAGE,
                self::CODE_SPENDING_CAP,
                429,
                $previous,
                ['model' => $model],
            ),
            429 === $status => self::failure(
                self::RATE_LIMIT_MESSAGE,
                self::CODE_RATE_LIMIT,
                429,
                $previous,
                ['model' => $model, 'retry_after' => $retryAfter],
            ),
            401 === $status && str_contains($body, self::UNKNOWN_MODEL_MARKER) => self::unknownModel($model, $previous),
            401 === $status, 403 === $status => self::badToken($previous),
            default => null,
        };
    }

    /**
     * A transport failure (DNS, TLS, timeout) or an answer that is not JSON,
     * named as an unreachable upstream instead of escaping as a raw client
     * exception.
     */
    public static function unreachable(\Throwable $previous): ProviderException
    {
        return new ProviderException(
            'Hetzner could not be reached. Try again in a moment.',
            HetznerProvider::PROVIDER_NAME,
            ['status_code' => 502],
            502,
            $previous,
        );
    }

    /**
     * Names a stream that ended without a single event: the SDK skips the
     * plain-text 401 body of a refused stream. One `GET /models` tells a bad
     * token (401) from a model Hetzner does not list.
     */
    public static function silentStream(?HttpClientInterface $http, string $modelsUrl, string $key, string $model): ProviderException
    {
        $unanswered = new ProviderException(
            'Hetzner ended the answer without sending anything. Try again in a moment.',
            HetznerProvider::PROVIDER_NAME,
            ['status_code' => 502],
            502,
        );
        if (null === $http || '' === $key) {
            return $unanswered;
        }

        try {
            $response = $http->request('GET', $modelsUrl, ['headers' => ['Authorization' => 'Bearer '.$key], 'timeout' => 10]);
            $status = $response->getStatusCode();
            if (401 === $status || 403 === $status) {
                return self::badToken($unanswered);
            }
            $listed = $response->toArray(false)['data'] ?? [];
            $ids = is_array($listed) ? array_map(static fn (mixed $row): string => is_array($row) ? (string) ($row['id'] ?? '') : '', $listed) : [];
            if ($status < 400 && !in_array(strtolower($model), array_map(strtolower(...), $ids), true)) {
                return self::unknownModel($model, $unanswered);
            }
        } catch (ExceptionInterface) {
            return $unanswered;
        }

        return $unanswered;
    }

    private static function badToken(?\Throwable $previous): ProviderException
    {
        return self::failure(self::BAD_TOKEN_MESSAGE, self::CODE_BAD_TOKEN, 401, $previous, []);
    }

    /**
     * Status 404, so the classifier reads it as an unavailable model even
     * where the context is lost.
     */
    private static function unknownModel(string $model, ?\Throwable $previous): ProviderException
    {
        return self::failure(sprintf(self::UNKNOWN_MODEL_MESSAGE, $model), self::CODE_UNKNOWN_MODEL, 404, $previous, ['requested_model' => $model]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function failure(string $message, string $code, int $status, ?\Throwable $previous, array $extra): ProviderException
    {
        return new ProviderException(
            $message,
            HetznerProvider::PROVIDER_NAME,
            ['error_code' => $code, 'status_code' => $status] + array_filter($extra, static fn (mixed $v): bool => null !== $v && '' !== $v),
            $status,
            $previous,
        );
    }

    /**
     * Keeps the message and adds the upstream status the wrapper dropped,
     * so a 400 or 413 is still classified by its status.
     */
    private static function withStatus(ProviderException $error, int $status): ProviderException
    {
        if (null !== $error->getUpstreamStatus() || $status < 400) {
            return $error;
        }

        return new ProviderException($error->getMessage(), $error->getProviderName(), $error->getContext(), $status, $error);
    }

    /**
     * The PSR response the openai-php exceptions keep, found anywhere in the
     * chain the chat wrapper built. Only those SDK classes are read: another
     * exception may hold a `$response` that is private or of another type.
     */
    private static function responseOf(\Throwable $error): ?ResponseInterface
    {
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof ErrorException || $e instanceof RateLimitException || $e instanceof ServerException || $e instanceof UnserializableResponse) {
                return $e->response;
            }
        }

        return null;
    }

    private static function bodyOf(ResponseInterface $response): string
    {
        $stream = $response->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return substr((string) $stream, 0, ProviderException::TEXT_EXCERPT_CHARS);
    }

    private static function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));

        return ctype_digit($value) ? (int) $value : null;
    }
}
