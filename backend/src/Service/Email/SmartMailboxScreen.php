<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * Decides whether an email fetched from the smart mailbox may be answered.
 *
 * The From header is the account the email is assigned to and the address
 * the answer goes to, and anyone can write any From header. So the sender
 * counts only when the receiving mail server confirmed it: DMARC passed, or
 * SPF or DKIM passed for the From domain itself. A forged sender gets no
 * answer at all, because the answer would reach the forged address.
 *
 * Automatic mail (bounces, auto-replies, mailing lists) is left unanswered
 * as well, so two mail systems never answer each other in a loop.
 *
 * Only the verdict of the server that receives the smart mailbox counts
 * (SMART_MAILBOX_TRUSTED_AUTHSERV_ID, default mx.google.com).
 */
final readonly class SmartMailboxScreen
{
    private const AUTOMATIC_PRECEDENCE = ['bulk', 'junk', 'list', 'auto_reply'];

    private const AUTOMATIC_SENDERS = ['mailer-daemon', 'postmaster', 'noreply', 'no-reply', 'donotreply', 'do-not-reply'];

    public function __construct(
        private SmartMailboxConfig $config = new SmartMailboxConfig(),
    ) {
    }

    /**
     * @throws InvalidSmartMailboxConfig
     */
    public function refusal(string $rawHeaders, string $fromEmail, bool $requireAuthenticatedSender = true): ?SmartMailboxRefusal
    {
        $headers = $this->parse($rawHeaders);
        $from = strtolower(trim($fromEmail));

        if ($this->isAutomatic($headers, $from)) {
            return SmartMailboxRefusal::AutomaticMail;
        }
        if (!$requireAuthenticatedSender) {
            return null;
        }

        $trusted = $this->config->trustedAuthservId();
        if (!in_array($trusted, $this->authservIds($rawHeaders), true)) {
            return SmartMailboxRefusal::NoTrustedVerdict;
        }
        if (!$this->isAuthenticated($headers, self::domainOf($from), $trusted)) {
            return SmartMailboxRefusal::UnauthenticatedSender;
        }

        return null;
    }

    /**
     * The server IDs of all Authentication-Results headers, topmost first.
     * A header that starts with a result instead of an ID has none.
     *
     * @return list<string>
     */
    public function authservIds(string $rawHeaders): array
    {
        $ids = [];
        foreach ($this->parse($rawHeaders)['authentication-results'] ?? [] as $header) {
            $id = self::authservIdOf($header);
            if (null !== $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private function isAutomatic(array $headers, string $from): bool
    {
        $autoSubmitted = strtolower(trim(explode(';', $headers['auto-submitted'][0] ?? 'no')[0]));
        if ('no' !== $autoSubmitted) {
            return true;
        }
        if (in_array(strtolower(trim($headers['precedence'][0] ?? '')), self::AUTOMATIC_PRECEDENCE, true)) {
            return true;
        }
        if (isset($headers['list-id']) || isset($headers['list-unsubscribe'])) {
            return true;
        }
        if (isset($headers['return-path']) && '<>' === trim($headers['return-path'][0])) {
            return true;
        }

        return in_array(explode('@', $from)[0], self::AUTOMATIC_SENDERS, true);
    }

    /**
     * Reads the topmost Authentication-Results header only. The receiving
     * server puts its own on top; any further one arrived with the email and
     * is whatever its sender wrote.
     *
     * @param array<string, list<string>> $headers
     */
    private function isAuthenticated(array $headers, string $fromDomain, string $trustedAuthservId): bool
    {
        $topmost = $headers['authentication-results'][0] ?? null;
        if (null === $topmost || '' === $fromDomain || self::authservIdOf($topmost) !== $trustedAuthservId) {
            return false;
        }

        $results = array_map(trim(...), explode(';', self::withoutComments($topmost)));
        array_shift($results);

        $confirmed = false;
        foreach ($results as $result) {
            if (1 !== preg_match('/^(dmarc|dkim|spf)\s*=\s*([a-z]+)/i', $result, $match)) {
                continue;
            }
            $method = strtolower($match[1]);
            $passed = 'pass' === strtolower($match[2]);
            if ('dmarc' === $method && !$passed && 'none' !== strtolower($match[2])) {
                return false;
            }
            if (!$passed) {
                continue;
            }

            $confirmed = $confirmed || match ($method) {
                'dmarc' => self::property($result, 'header.from') === $fromDomain,
                'dkim' => self::aligned(self::property($result, 'header.i'), $fromDomain)
                    || self::aligned(self::property($result, 'header.d'), $fromDomain),
                default => self::aligned(self::property($result, 'smtp.mailfrom'), $fromDomain),
            };
        }

        return $confirmed;
    }

    /**
     * The lower-case server ID an Authentication-Results header starts with,
     * or null when it starts with a result such as `spf=pass`.
     */
    private static function authservIdOf(string $header): ?string
    {
        $first = trim(explode(';', self::withoutComments($header))[0]);
        $id = strtolower((preg_split('/\s+/', $first) ?: [''])[0]);

        return '' === $id || str_contains($id, '=') ? null : $id;
    }

    /**
     * The domain of one `ptype.property=value` entry, or '' when it is absent.
     */
    private static function property(string $result, string $name): string
    {
        if (1 !== preg_match('/(?:^|\s)'.preg_quote($name, '/').'\s*=\s*"?([^\s;"]+)/i', $result, $match)) {
            return '';
        }

        return self::domainOf($match[1]);
    }

    /**
     * Relaxed alignment: the same domain, or one a subdomain of the other.
     * A bare top-level name never aligns.
     */
    private static function aligned(string $domain, string $fromDomain): bool
    {
        if (!str_contains($domain, '.') || !str_contains($fromDomain, '.')) {
            return false;
        }

        return $domain === $fromDomain
            || str_ends_with($domain, '.'.$fromDomain)
            || str_ends_with($fromDomain, '.'.$domain);
    }

    private static function domainOf(string $address): string
    {
        $address = strtolower(trim($address, " \t<>"));
        $at = strrpos($address, '@');

        return rtrim(false === $at ? $address : substr($address, $at + 1), '.');
    }

    private static function withoutComments(string $value): string
    {
        do {
            $value = (string) preg_replace('/\([^()]*\)/', ' ', $value, -1, $removed);
        } while ($removed > 0);

        return $value;
    }

    /**
     * Header values by lower-case name, in the order they appear, with
     * folded lines joined.
     *
     * @return array<string, list<string>>
     */
    private function parse(string $rawHeaders): array
    {
        $parts = preg_split('/\r?\n\r?\n/', $rawHeaders, 2);
        $unfolded = (string) preg_replace('/\r?\n[ \t]+/', ' ', false === $parts ? $rawHeaders : $parts[0]);

        $headers = [];
        foreach (preg_split('/\r?\n/', $unfolded) ?: [] as $line) {
            $colon = strpos($line, ':');
            if (false === $colon || 0 === $colon) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $colon)))][] = trim(substr($line, $colon + 1));
        }

        return $headers;
    }
}
