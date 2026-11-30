<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * Where the smart mailbox lives and which addresses it answers.
 *
 * Every value is optional; an unset one keeps the Gmail and synaplan.net
 * setup. A value that is set but invalid is never replaced by a default:
 * the accessor throws, so the poller logs it instead of silently fetching
 * another mailbox or answering another domain. The host and the domains are
 * placed into the IMAP mailbox string and the IMAP search, so only plain
 * host names pass.
 */
final readonly class SmartMailboxConfig
{
    public const string DEFAULT_IMAP_HOST = 'imap.gmail.com';
    public const string DEFAULT_TRUSTED_AUTHSERV_ID = 'mx.google.com';
    /** The first domain is the canonical one used when building addresses. */
    public const array DEFAULT_DOMAINS = ['synaplan.net', 'synaplan.com'];

    public const string ENCRYPTION_SSL = 'ssl';
    public const string ENCRYPTION_STARTTLS = 'starttls';

    private const array DEFAULT_PORTS = [self::ENCRYPTION_SSL => 993, self::ENCRYPTION_STARTTLS => 143];
    private const array MAILBOX_FLAGS = [self::ENCRYPTION_SSL => '/imap/ssl', self::ENCRYPTION_STARTTLS => '/imap/tls'];

    private const string HOST_PATTERN = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/';
    private const string AUTHSERV_ID_PATTERN = '/^[a-z0-9](?:[a-z0-9._-]{0,251}[a-z0-9])?$/';

    private string $imapHost;
    private string $imapPort;
    private string $imapEncryption;
    private string $domains;
    private string $trustedAuthservId;

    public function __construct(
        ?string $imapHost = null,
        ?string $imapPort = null,
        ?string $imapEncryption = null,
        ?string $domains = null,
        ?string $trustedAuthservId = null,
    ) {
        $this->imapHost = strtolower(trim((string) $imapHost));
        $this->imapPort = trim((string) $imapPort);
        $this->imapEncryption = strtolower(trim((string) $imapEncryption));
        $this->domains = strtolower(trim((string) $domains));
        $this->trustedAuthservId = strtolower(trim((string) $trustedAuthservId));
    }

    /**
     * The c-client mailbox string, e.g. `{imap.gmail.com:993/imap/ssl}INBOX`.
     * The server certificate is always validated.
     *
     * @throws InvalidSmartMailboxConfig
     */
    public function imapMailbox(): string
    {
        return sprintf('{%s:%d%s}INBOX', $this->imapHost(), $this->imapPort(), self::MAILBOX_FLAGS[$this->imapEncryption()]);
    }

    /**
     * @throws InvalidSmartMailboxConfig
     */
    public function imapHost(): string
    {
        if ('' === $this->imapHost) {
            return self::DEFAULT_IMAP_HOST;
        }
        if (1 !== preg_match(self::HOST_PATTERN, $this->imapHost)) {
            throw InvalidSmartMailboxConfig::forKey('SMART_MAILBOX_IMAP_HOST', 'a host name such as imap.example.org');
        }

        return $this->imapHost;
    }

    /**
     * @throws InvalidSmartMailboxConfig
     */
    public function imapPort(): int
    {
        if ('' === $this->imapPort) {
            return self::DEFAULT_PORTS[$this->imapEncryption()];
        }
        $port = filter_var($this->imapPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (false === $port) {
            throw InvalidSmartMailboxConfig::forKey('SMART_MAILBOX_IMAP_PORT', 'a port between 1 and 65535');
        }

        return $port;
    }

    /**
     * `ssl` (TLS from the first byte) or `starttls`. A plain-text connection
     * would send the mailbox password unencrypted, so there is none.
     *
     * @throws InvalidSmartMailboxConfig
     */
    public function imapEncryption(): string
    {
        if ('' === $this->imapEncryption) {
            return self::ENCRYPTION_SSL;
        }
        if (!isset(self::MAILBOX_FLAGS[$this->imapEncryption])) {
            throw InvalidSmartMailboxConfig::forKey('SMART_MAILBOX_IMAP_ENCRYPTION', 'ssl or starttls');
        }

        return $this->imapEncryption;
    }

    /**
     * The accepted recipient domains, canonical one first.
     *
     * @return non-empty-list<string>
     *
     * @throws InvalidSmartMailboxConfig
     */
    public function domains(): array
    {
        if ('' === $this->domains) {
            return self::DEFAULT_DOMAINS;
        }

        $domains = [];
        foreach (explode(',', $this->domains) as $domain) {
            $domain = trim($domain);
            if ('' === $domain) {
                continue;
            }
            if (!str_contains($domain, '.') || 1 !== preg_match(self::HOST_PATTERN, $domain)) {
                throw InvalidSmartMailboxConfig::forKey('SMART_MAILBOX_DOMAINS', 'comma-separated domains such as example.org,example.com');
            }
            $domains[$domain] = $domain;
        }
        if ([] === $domains) {
            throw InvalidSmartMailboxConfig::forKey('SMART_MAILBOX_DOMAINS', 'comma-separated domains such as example.org,example.com');
        }

        return array_values($domains);
    }

    /**
     * The ID the receiving mail server writes at the start of its own
     * Authentication-Results header; only that verdict counts.
     *
     * @throws InvalidSmartMailboxConfig
     */
    public function trustedAuthservId(): string
    {
        if ('' === $this->trustedAuthservId) {
            return self::DEFAULT_TRUSTED_AUTHSERV_ID;
        }
        if (1 !== preg_match(self::AUTHSERV_ID_PATTERN, $this->trustedAuthservId)) {
            throw InvalidSmartMailboxConfig::forKey('SMART_MAILBOX_TRUSTED_AUTHSERV_ID', 'the server ID from the Authentication-Results header, such as mx.google.com');
        }

        return $this->trustedAuthservId;
    }
}
