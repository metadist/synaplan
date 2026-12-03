<?php

declare(strict_types=1);

namespace App\Service\Voice;

use App\Exception\VoiceLiveRejectedException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * HMAC for the gateway's callbacks. The signature covers the timestamp, the
 * method, the path and the raw body, so a callback cannot be sent again to
 * another session, and one older than a minute is rejected.
 */
final readonly class VoiceLiveInternalAuth
{
    private const SKEW_SECONDS = 60;
    private const VERSION = 'v2';

    public function __construct(
        private string $secret,
        private LoggerInterface $logger,
    ) {
    }

    public function assertValid(Request $request): void
    {
        if (strlen($this->secret) < 32) {
            throw $this->unauthorized();
        }

        $timestamp = (string) $request->headers->get('X-Voice-Timestamp', '');
        $signature = strtolower((string) $request->headers->get('X-Voice-Signature', ''));
        if (!ctype_digit($timestamp) || '' === $signature) {
            throw $this->unauthorized();
        }
        if (abs(time() - (int) $timestamp) > self::SKEW_SECONDS) {
            throw $this->unauthorized();
        }

        $signed = self::VERSION."\n".$timestamp."\n".$request->getMethod()."\n".$request->getPathInfo()."\n".$request->getContent();
        if (hash_equals(hash_hmac('sha256', $signed, $this->secret), $signature)) {
            return;
        }

        // A sidecar built before the path was signed sends timestamp and body
        // only. Accepted until every gateway is rebuilt; such a callback can
        // still be sent to another session, so the warning names the fix.
        // The older text starts with the digits of the timestamp and the new
        // one with VERSION, so a new signature never passes as an old one.
        if (hash_equals(hash_hmac('sha256', $timestamp."\n".$request->getContent(), $this->secret), $signature)) {
            $this->logger->warning('Voice gateway signs callbacks without method and path. Rebuild the voice sidecar from this release.', ['path' => $request->getPathInfo()]);

            return;
        }

        throw $this->unauthorized();
    }

    private function unauthorized(): VoiceLiveRejectedException
    {
        return new VoiceLiveRejectedException(401, ['error' => 'Unauthorized']);
    }
}
