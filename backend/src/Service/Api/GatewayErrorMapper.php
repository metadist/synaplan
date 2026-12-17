<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\Exception\ProviderException;
use App\Observability\RequestIdGenerator;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\Iam\Policy\ModelNotAllowedException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/**
 * Turns a failed API call into what the client may see.
 *
 * Known refusals keep their fixed message. A provider failure is described by
 * its status class only: provider error text can carry a masked key, an
 * account id or a setting name, and an exception message from inside Synaplan
 * can carry SQL or a file path. The caller logs the full exception; the
 * request id in a 5xx message ties the client's report to that log line.
 */
final class GatewayErrorMapper
{
    public const UPSTREAM_AUTH_MESSAGE = 'The model provider refused the provider key configured for this model. Your Synaplan API key is valid; contact the administrator of this Synaplan instance.';

    public const UPSTREAM_QUOTA_MESSAGE = 'The model provider account of this Synaplan instance has used up its quota, so a retry does not help. Contact the administrator of this Synaplan instance.';

    private const TOOLS_NEEDLES = ['tool_choice', 'tool_calls', 'function calling', 'function_call'];

    /** Provider error codes for a used-up account quota or spending cap, not a short rate limit. */
    private const QUOTA_CODES = ['quota_exceeded', 'insufficient_quota'];

    private const REASON_MAX_CHARS = 300;

    /** Provider keys (sk-…, xai-…, AIza…), bearer tokens, and any long opaque token. */
    private const SECRET_PATTERNS = [
        '/\b(?:sk|pk|rk|xai|gsk|key)[-_][A-Za-z0-9*_\-]{6,}/i',
        '/\bAIza[0-9A-Za-z_\-]{10,}/',
        '/\bBearer\s+\S+/i',
        '/\b[A-Za-z0-9_\-]{32,}\b/',
    ];

    private function __construct()
    {
    }

    public static function fromThrowable(\Throwable $e, ?string $requestId = null): GatewayError
    {
        $known = self::known($e);
        if (null !== $known) {
            return $known;
        }
        if (self::quotaUsedUp($e)) {
            return new GatewayError(429, 'insufficient_quota', 'insufficient_quota', self::UPSTREAM_QUOTA_MESSAGE);
        }

        $upstream = self::upstreamStatus($e);
        if (null === $upstream) {
            return $e instanceof ProviderException
                ? self::withId(new GatewayError(502, 'server_error', 'upstream_error', 'The model provider could not process the request.'), $requestId)
                : self::withId(new GatewayError(500, 'server_error', 'internal_error', 'Internal error.'), $requestId);
        }

        return self::fromUpstreamStatus($upstream, $e->getMessage(), $requestId);
    }

    /**
     * A provider answered with an HTTP error. 401 and 403 mean the provider
     * refused Synaplan's provider key, not the client's Synaplan key, so they
     * never reach the client as 401: clients drop a stored key on 401.
     */
    public static function fromUpstreamStatus(int $status, string $detail = '', ?string $requestId = null): GatewayError
    {
        // A refused provider key wins over the tools heuristic: a 403 that
        // happens to mention tools is still the instance's key problem.
        if (401 === $status || 403 === $status) {
            return self::withId(new GatewayError(502, 'server_error', 'upstream_authentication_error', self::UPSTREAM_AUTH_MESSAGE), $requestId);
        }
        if ($status < 500 && self::mentionsTools($detail)) {
            return new GatewayError(400, 'invalid_request_error', 'tools_not_supported', 'The selected model does not support tool calling.');
        }

        return match (true) {
            429 === $status => new GatewayError(429, 'rate_limit_error', 'rate_limit_exceeded', 'The model provider is rate limiting requests. Try again shortly.'),
            400 === $status, 413 === $status, 422 === $status => new GatewayError($status, 'invalid_request_error', 'upstream_error', self::rejection($status, $detail)),
            default => self::withId(new GatewayError(502, 'server_error', 'upstream_error', sprintf('The model provider returned an error (HTTP %dxx).', intdiv($status, 100))), $requestId),
        };
    }

    /**
     * A provider refusing the request itself (an unreadable image, an input
     * that is too long) says why, and the client can act on that. Key-like
     * tokens are cut out and the text is capped before it is passed on.
     */
    private static function rejection(int $status, string $detail): string
    {
        $text = sprintf('The model provider rejected the request (HTTP %d).', $status);
        $reason = self::scrub($detail);

        return '' === $reason ? $text.' Check the parameters and the size of the input.' : $text.' '.$reason;
    }

    private static function scrub(string $detail): string
    {
        $clean = preg_replace(self::SECRET_PATTERNS, '[redacted]', $detail) ?? '';
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '');
        if (mb_strlen($clean) > self::REASON_MAX_CHARS) {
            $clean = rtrim(mb_substr($clean, 0, self::REASON_MAX_CHARS)).'…';
        }

        return $clean;
    }

    public static function requestId(?Request $request): ?string
    {
        $id = $request?->attributes->get(RequestIdGenerator::ATTRIBUTE);

        return \is_string($id) && '' !== $id ? $id : null;
    }

    private static function known(\Throwable $e): ?GatewayError
    {
        return match (true) {
            $e instanceof OpenAiGatewayException => new GatewayError($e->httpStatus, $e->type, $e->errorCode, $e->getMessage(), $e->headers),
            $e instanceof BudgetExhaustedException => new GatewayError(429, 'insufficient_quota', 'insufficient_quota', BudgetExhaustedException::MESSAGE),
            $e instanceof RateLimitExceededException => new GatewayError(429, 'rate_limit_error', 'rate_limit_exceeded', 'Rate limit exceeded', $e->headers()),
            $e instanceof ModelNotAllowedException => new GatewayError(403, 'invalid_request_error', $e->errorCode(), $e->getMessage()),
            default => null,
        };
    }

    /**
     * The provider says the instance's account is out of quota (Hetzner's
     * monthly spending cap, an OpenAI-style `insufficient_quota`). It arrives
     * as a 429 too, but waiting does not end it.
     */
    private static function quotaUsedUp(\Throwable $e): bool
    {
        for ($current = $e; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof ProviderException && \in_array($current->getContext()['error_code'] ?? null, self::QUOTA_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    private static function upstreamStatus(\Throwable $e): ?int
    {
        for ($current = $e; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof ProviderException && null !== $current->getUpstreamStatus()) {
                return $current->getUpstreamStatus();
            }
            if ($current instanceof HttpExceptionInterface) {
                return $current->getResponse()->getStatusCode();
            }
        }

        return null;
    }

    private static function mentionsTools(string $detail): bool
    {
        $haystack = strtolower($detail);
        foreach (self::TOOLS_NEEDLES as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return str_contains($haystack, 'tool')
            && (str_contains($haystack, 'support') || str_contains($haystack, 'not enabled'));
    }

    private static function withId(GatewayError $error, ?string $requestId): GatewayError
    {
        if (null === $requestId) {
            return $error;
        }

        return new GatewayError(
            $error->status,
            $error->type,
            $error->code,
            sprintf('%s Request id: %s.', $error->message, $requestId),
            $error->headers,
        );
    }
}
