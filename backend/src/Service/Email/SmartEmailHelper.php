<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * Parses and builds "smart" email addresses:
 * - smart@DOMAIN (general)
 * - smart+KEYWORD@DOMAIN (keyword selects a dedicated thread)
 *
 * The accepted domains come from SMART_MAILBOX_DOMAINS (default
 * synaplan.net, synaplan.com); the first one is used to build addresses.
 */
final readonly class SmartEmailHelper
{
    /**
     * The local part prefix for smart addresses.
     */
    public const string LOCAL_PART = 'smart';

    public function __construct(
        private SmartMailboxConfig $config = new SmartMailboxConfig(),
    ) {
    }

    /**
     * Check if email is a valid smart address (smart@domain or smart+keyword@domain).
     */
    public function isValidSmartAddress(string $email): bool
    {
        return 1 === preg_match($this->addressPattern(), strtolower(trim($email)));
    }

    /**
     * Extract keyword from smart+keyword@domain address.
     *
     * @return string|null The keyword, or null if no keyword or invalid address
     */
    public function extractKeyword(string $email): ?string
    {
        if (1 === preg_match($this->addressPattern(), strtolower(trim($email)), $matches) && '' !== ($matches[1] ?? '')) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Build a smart email address on the canonical domain, optionally with a keyword.
     */
    public function buildAddress(?string $keyword = null): string
    {
        $domain = $this->config->domains()[0];
        $keyword = (string) preg_replace('/[^a-z0-9\-_]/', '', strtolower((string) $keyword));

        if ('' !== $keyword) {
            return self::LOCAL_PART.'+'.$keyword.'@'.$domain;
        }

        return self::LOCAL_PART.'@'.$domain;
    }

    /**
     * Get the base smart email address (without keyword).
     */
    public function getBaseAddress(): string
    {
        return $this->buildAddress();
    }

    /**
     * The base address on every accepted domain, canonical one first.
     *
     * @return non-empty-list<string>
     */
    public function baseAddresses(): array
    {
        return array_map(static fn (string $domain): string => self::LOCAL_PART.'@'.$domain, $this->config->domains());
    }

    private function addressPattern(): string
    {
        $domains = implode('|', array_map(static fn (string $domain): string => preg_quote($domain, '/'), $this->config->domains()));

        return '/^'.self::LOCAL_PART.'(?:\+([a-z0-9\-_]+))?@(?:'.$domains.')$/';
    }
}
