<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Server-side check of a Cloudflare Turnstile token.
 *
 * Configured by `TURNSTILE_SECRET_KEY` (the matching `TURNSTILE_SITE_KEY` goes
 * to the browser through the runtime config). When configured it takes
 * precedence over reCAPTCHA v3 in {@see SignupChallenge}.
 *
 * Fails closed: a missing token, a Cloudflare error, a network problem or an
 * unexpected answer all count as "not verified". reCAPTCHA used to fail open on
 * API errors, which is one of the reasons it did not hold on 2026-10-24.
 *
 * A token Cloudflare accepts must also have been solved for the form that
 * sends it and on one of this installation's host names
 * ({@see TurnstileHostnames}). Without that, a token from another page under
 * the same widget, or one solved for another form, would open this one.
 */
final readonly class TurnstileVerifier
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    private const TIMEOUT_SECONDS = 5.0;
    private const MAX_TOKEN_LENGTH = 2048;
    private const MAX_LOGGED_LENGTH = 80;
    /**
     * Cloudflare's published test secret that accepts every token. Its answer
     * names "example.com" and no action, so there is nothing to compare; a
     * developer's stack with the test keys keeps working.
     */
    private const TEST_SECRET_ALWAYS_PASSES = '1x0000000000000000000000000000000AA';

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private TurnstileHostnames $hostnames,
        private string $secretKey,
    ) {
    }

    public function isConfigured(): bool
    {
        return '' !== trim($this->secretKey);
    }

    /**
     * @param string $action the form the token is sent with ('login',
     *                       'register', …): the browser gives the widget the
     *                       same name when it solves the check
     */
    public function verify(string $token, string $action, ?string $remoteIp): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        $trimmed = trim($token);
        if ('' === $trimmed || strlen($trimmed) > self::MAX_TOKEN_LENGTH) {
            $this->logger->info('Turnstile: missing or oversized token');

            return false;
        }

        try {
            $response = $this->httpClient->request('POST', self::VERIFY_URL, [
                'timeout' => self::TIMEOUT_SECONDS,
                'body' => [
                    'secret' => $this->secretKey,
                    'response' => $token,
                    'remoteip' => (string) $remoteIp,
                ],
            ]);
            $data = $response->toArray(false);
        } catch (\Throwable $e) {
            $this->logger->error('Turnstile: verification request failed, refusing', ['error' => $e->getMessage()]);

            return false;
        }

        if (true !== ($data['success'] ?? false)) {
            $this->logger->warning('Turnstile: token rejected', [
                'error_codes' => $data['error-codes'] ?? [],
            ]);

            return false;
        }

        return self::TEST_SECRET_ALWAYS_PASSES === trim($this->secretKey) || $this->solvedHereFor($data, $action);
    }

    /**
     * @param array<array-key, mixed> $data Cloudflare's answer to an accepted token
     */
    private function solvedHereFor(array $data, string $action): bool
    {
        $solvedFor = $data['action'] ?? null;
        if (!is_string($solvedFor) || $solvedFor !== $action) {
            $this->logger->warning('Turnstile: token was solved for another form, refusing', [
                'expected' => $action,
                'action' => is_string($solvedFor) ? mb_substr($solvedFor, 0, self::MAX_LOGGED_LENGTH) : null,
            ]);

            return false;
        }

        $hostname = is_string($data['hostname'] ?? null) ? $data['hostname'] : null;
        if (!$this->hostnames->allows($hostname)) {
            $this->logger->warning('Turnstile: token was solved on a host name that is not this installation, refusing', [
                'hostname' => null === $hostname ? null : mb_substr($hostname, 0, self::MAX_LOGGED_LENGTH),
                'accepted' => $this->hostnames->all(),
                'setting' => TurnstileHostnames::SETTING,
            ]);

            return false;
        }

        return true;
    }
}
