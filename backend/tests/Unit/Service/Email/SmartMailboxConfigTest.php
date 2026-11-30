<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Email;

use App\Service\Email\InvalidSmartMailboxConfig;
use App\Service\Email\SmartMailboxConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SmartMailboxConfigTest extends TestCase
{
    public function testWithoutSettingsItIsTheGmailMailboxForSynaplanAddresses(): void
    {
        $config = new SmartMailboxConfig('', '', '', '', '');

        self::assertSame('{imap.gmail.com:993/imap/ssl}INBOX', $config->imapMailbox());
        self::assertSame(['synaplan.net', 'synaplan.com'], $config->domains());
        self::assertSame('mx.google.com', $config->trustedAuthservId());
    }

    public function testItPointsAtAnotherProvider(): void
    {
        $config = new SmartMailboxConfig(' IMAP.Example.org ', '1993', 'SSL', ' Example.org , mail.example.com,example.org ', 'mx.example.org');

        self::assertSame('{imap.example.org:1993/imap/ssl}INBOX', $config->imapMailbox());
        self::assertSame(['example.org', 'mail.example.com'], $config->domains());
        self::assertSame('mx.example.org', $config->trustedAuthservId());
    }

    public function testStarttlsDefaultsToPort143(): void
    {
        self::assertSame('{imap.example.org:143/imap/tls}INBOX', (new SmartMailboxConfig('imap.example.org', '', 'starttls'))->imapMailbox());
        self::assertSame('{imap.example.org:993/imap/tls}INBOX', (new SmartMailboxConfig('imap.example.org', '993', 'starttls'))->imapMailbox());
    }

    /**
     * Each value would change the c-client mailbox string, e.g. switch off
     * the certificate check, or would send the password in plain text.
     *
     * @return iterable<string, array{0: SmartMailboxConfig, 1: string}>
     */
    public static function invalidSettings(): iterable
    {
        yield 'host with a mailbox flag' => [new SmartMailboxConfig(imapHost: 'imap.example.org/novalidate-cert'), 'SMART_MAILBOX_IMAP_HOST'];
        yield 'host closing the server part' => [new SmartMailboxConfig(imapHost: 'imap.example.org}INBOX'), 'SMART_MAILBOX_IMAP_HOST'];
        yield 'host with a port' => [new SmartMailboxConfig(imapHost: 'imap.example.org:143'), 'SMART_MAILBOX_IMAP_HOST'];
        yield 'host with a space' => [new SmartMailboxConfig(imapHost: 'imap example.org'), 'SMART_MAILBOX_IMAP_HOST'];
        yield 'port zero' => [new SmartMailboxConfig(imapPort: '0'), 'SMART_MAILBOX_IMAP_PORT'];
        yield 'port too large' => [new SmartMailboxConfig(imapPort: '65536'), 'SMART_MAILBOX_IMAP_PORT'];
        yield 'port with flags' => [new SmartMailboxConfig(imapPort: '993/novalidate-cert'), 'SMART_MAILBOX_IMAP_PORT'];
        yield 'plain-text connection' => [new SmartMailboxConfig(imapEncryption: 'none'), 'SMART_MAILBOX_IMAP_ENCRYPTION'];
        yield 'certificate check off' => [new SmartMailboxConfig(imapEncryption: 'ssl/novalidate-cert'), 'SMART_MAILBOX_IMAP_ENCRYPTION'];
    }

    #[DataProvider('invalidSettings')]
    public function testAnInvalidMailboxSettingIsReportedInsteadOfReplacedByTheDefault(SmartMailboxConfig $config, string $key): void
    {
        $this->expectException(InvalidSmartMailboxConfig::class);
        $this->expectExceptionMessage($key);

        $config->imapMailbox();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidDomains(): iterable
    {
        yield 'a quote that would end the IMAP search term' => ['example.org" OR ALL "'];
        yield 'no dot' => ['localhost'];
        yield 'an address instead of a domain' => ['smart@example.org'];
        yield 'only separators' => [' , ,'];
    }

    #[DataProvider('invalidDomains')]
    public function testAnInvalidDomainIsReportedInsteadOfReplacedByTheDefault(string $domains): void
    {
        $this->expectException(InvalidSmartMailboxConfig::class);
        $this->expectExceptionMessage('SMART_MAILBOX_DOMAINS');

        (new SmartMailboxConfig(domains: $domains))->domains();
    }

    public function testProblemWithNamesTheInvalidSettingAndPassesValidOnes(): void
    {
        self::assertNull(SmartMailboxConfig::problemWith(SmartMailboxConfig::KEY_DOMAINS, 'example.org,example.com'));
        self::assertNull(SmartMailboxConfig::problemWith(SmartMailboxConfig::KEY_IMAP_PORT, '143'));
        self::assertNull(SmartMailboxConfig::problemWith('GMAIL_USERNAME', 'not a host'));
        self::assertStringContainsString('SMART_MAILBOX_IMAP_PORT', (string) SmartMailboxConfig::problemWith(SmartMailboxConfig::KEY_IMAP_PORT, '70000'));
        self::assertStringContainsString('SMART_MAILBOX_IMAP_ENCRYPTION', (string) SmartMailboxConfig::problemWith(SmartMailboxConfig::KEY_IMAP_ENCRYPTION, 'none'));
        self::assertStringContainsString('SMART_MAILBOX_TRUSTED_AUTHSERV_ID', (string) SmartMailboxConfig::problemWith(SmartMailboxConfig::KEY_TRUSTED_AUTHSERV_ID, 'mx.example.org; spf=pass'));
    }

    public function testTheMessageNeverRepeatsTheValue(): void
    {
        try {
            (new SmartMailboxConfig(imapHost: 'secret value'))->imapHost();
            self::fail('An invalid host was accepted.');
        } catch (InvalidSmartMailboxConfig $e) {
            self::assertStringNotContainsString('secret value', $e->getMessage());
        }
    }
}
