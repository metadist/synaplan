<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\Service\Api\GatewayErrorMapper;

/**
 * A provider refusing Synaplan's provider key (401/403) is not the client's
 * fault. Relayed as is, the client sees 401 or `authentication_error`: Claude
 * Code asks to log in again and the desktop app drops its valid key. The
 * provider's text can also carry a masked key. This turns that refusal into
 * a 502 `api_error` with a fixed message, for whole responses and for the
 * error frame of a stream.
 */
final class UpstreamAuthRefusal
{
    private const REFUSAL_TYPES = ['authentication_error', 'permission_error'];

    private function __construct()
    {
    }

    /**
     * @template T of array{status: int, headers: array<string, list<string>>, body: array<string, mixed>|string|null, usage: MessagesUsage}
     *
     * @param T $result
     *
     * @return T
     */
    public static function shieldResult(array $result): array
    {
        if (401 !== $result['status'] && 403 !== $result['status']) {
            return $result;
        }

        $result['status'] = 502;
        $result['body'] = self::body();

        return $result;
    }

    /**
     * Wrap a stream emitter so an upstream refusal frame reaches the client
     * as an `api_error`. Every other frame passes unchanged.
     *
     * @param callable(string|array{event: string, data: array<string, mixed>}): void $emit
     *
     * @return callable(string|array{event: string, data: array<string, mixed>}): void
     */
    public static function shieldStream(callable $emit): callable
    {
        return static function (string|array $frame) use ($emit): void {
            if (\is_array($frame)) {
                $emit('error' === $frame['event'] && self::isRefusal($frame['data'])
                    ? ['event' => 'error', 'data' => self::body()]
                    : $frame);

                return;
            }

            $trimmed = ltrim($frame);
            if (str_starts_with($trimmed, '{')) {
                $decoded = json_decode($trimmed, true);
                if (\is_array($decoded) && self::isRefusal($decoded)) {
                    $emit(json_encode(self::body(), \JSON_THROW_ON_ERROR));

                    return;
                }
            }

            $emit($frame);
        };
    }

    /**
     * @return array{type: string, error: array{type: string, message: string}}
     */
    public static function body(): array
    {
        return ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => GatewayErrorMapper::UPSTREAM_AUTH_MESSAGE]];
    }

    /**
     * @param array<mixed> $data
     */
    private static function isRefusal(array $data): bool
    {
        $error = $data['error'] ?? null;

        return \is_array($error) && \in_array($error['type'] ?? null, self::REFUSAL_TYPES, true);
    }
}
