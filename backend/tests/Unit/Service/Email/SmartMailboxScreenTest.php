<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Email;

use App\Service\Email\InvalidSmartMailboxConfig;
use App\Service\Email\SmartMailboxConfig;
use App\Service\Email\SmartMailboxRefusal;
use App\Service\Email\SmartMailboxScreen;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SmartMailboxScreenTest extends TestCase
{
    /** The header block Gmail writes for a sender that passed every check. */
    private const CONFIRMED = <<<'HEADERS'
        Delivered-To: smart@synaplan.net
        Received: by 2002:a05:6402:1a2b:0:0:0:0 with SMTP id x1csp123;
                Sat, 28 Nov 2026 03:00:53 -0800 (PST)
        Return-Path: <ada@example.com>
        Received-SPF: pass (google.com: domain of ada@example.com designates 203.0.113.7 as permitted sender) client-ip=203.0.113.7;
        Authentication-Results: mx.google.com;
               dkim=pass header.i=@example.com header.s=selector1 header.b=AbCdEf12;
               spf=pass (google.com: domain of ada@example.com designates 203.0.113.7 as permitted sender) smtp.mailfrom=ada@example.com;
               dmarc=pass (p=REJECT sp=REJECT dis=NONE) header.from=example.com
        From: Ada <ada@example.com>
        To: smart@synaplan.net
        Subject: Hello
        HEADERS;

    public function testAConfirmedSenderIsAnswered(): void
    {
        self::assertNull($this->refusal(self::CONFIRMED, 'ada@example.com'));
        self::assertNull($this->refusal(str_replace("\n", "\r\n", self::CONFIRMED), 'Ada@Example.COM'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function forgedSenders(): iterable
    {
        yield 'DMARC failed for the From domain' => [
            'mx.google.com; spf=pass (google.com: domain of bounce@attacker.test designates 198.51.100.9 as permitted sender) smtp.mailfrom=bounce@attacker.test; dmarc=fail (p=NONE sp=NONE dis=NONE) header.from=example.com',
            'ada@example.com',
        ];
        yield 'SPF passed for another domain, no DMARC record' => [
            'mx.google.com; spf=pass smtp.mailfrom=bounce@attacker.test',
            'ada@example.com',
        ];
        yield 'DKIM passed for another domain' => [
            'mx.google.com; dkim=pass header.i=@attacker.test header.s=s1; spf=softfail smtp.mailfrom=ada@example.com',
            'ada@example.com',
        ];
        yield 'DKIM passed for a look-alike domain' => [
            'mx.google.com; dkim=pass header.i=@notexample.com',
            'ada@example.com',
        ];
        yield 'DMARC passed for a different From domain' => [
            'mx.google.com; dmarc=pass (p=NONE) header.from=attacker.test',
            'ada@example.com',
        ];
        yield 'DMARC failed although SPF passed for a subdomain' => [
            'mx.google.com; spf=pass smtp.mailfrom=bounce@mail.example.com; dmarc=fail (p=REJECT) header.from=example.com',
            'ada@example.com',
        ];
        yield 'only a top-level name matches' => [
            'mx.google.com; dkim=pass header.d=com',
            'ada@example.com',
        ];
        yield 'a pass only inside a comment' => [
            'mx.google.com; spf=fail (dmarc=pass header.from=example.com) smtp.mailfrom=ada@example.com',
            'ada@example.com',
        ];
        yield 'a temporary DMARC error' => [
            'mx.google.com; spf=pass smtp.mailfrom=ada@example.com; dmarc=temperror header.from=example.com',
            'ada@example.com',
        ];
        yield 'no result at all' => ['mx.google.com; none', 'ada@example.com'];
    }

    #[DataProvider('forgedSenders')]
    public function testAnUnconfirmedSenderIsRefused(string $authenticationResults, string $from): void
    {
        $headers = "Authentication-Results: {$authenticationResults}\nFrom: {$from}\nTo: smart@synaplan.net\n";

        self::assertSame(SmartMailboxRefusal::UnauthenticatedSender, $this->refusal($headers, $from));
    }

    public function testAnEmailWithoutAVerdictIsRefused(): void
    {
        self::assertSame(
            SmartMailboxRefusal::NoTrustedVerdict,
            $this->refusal("From: ada@example.com\nTo: smart@synaplan.net\n", 'ada@example.com'),
        );
    }

    public function testOnlyTheVerdictOfAnotherServerIsRefusedAsMissingTrustedVerdict(): void
    {
        $headers = "Authentication-Results: mail.attacker.test; dkim=pass header.i=@example.com; spf=pass smtp.mailfrom=ada@example.com; dmarc=pass header.from=example.com\n"
            ."From: ada@example.com\n";

        self::assertSame(SmartMailboxRefusal::NoTrustedVerdict, $this->refusal($headers, 'ada@example.com'));
    }

    public function testATrustedVerdictBelowAnotherServersHeaderDoesNotCount(): void
    {
        $headers = "Authentication-Results: mx.example.org; dmarc=fail header.from=example.com\n"
            ."Authentication-Results: mx.google.com; dmarc=pass header.from=example.com\n"
            ."From: ada@example.com\n";

        self::assertSame(SmartMailboxRefusal::UnauthenticatedSender, $this->refusal($headers, 'ada@example.com'));
    }

    public function testAVerdictTheSenderWroteBelowTheServersOwnDoesNotCount(): void
    {
        $headers = "Authentication-Results: mx.google.com; dmarc=fail (p=NONE) header.from=example.com\n"
            ."Authentication-Results: mx.google.com; dmarc=pass (p=NONE) header.from=example.com\n"
            ."From: ada@example.com\n";

        self::assertSame(SmartMailboxRefusal::UnauthenticatedSender, $this->refusal($headers, 'ada@example.com'));
    }

    public function testAVerdictInTheBodyDoesNotCount(): void
    {
        $headers = "From: ada@example.com\n\nAuthentication-Results: mx.google.com; dmarc=pass header.from=example.com\n";

        self::assertSame(SmartMailboxRefusal::NoTrustedVerdict, $this->refusal($headers, 'ada@example.com'));
    }

    public function testTheTrustedServerOfAnotherProviderConfirmsTheSender(): void
    {
        $screen = new SmartMailboxScreen(new SmartMailboxConfig(trustedAuthservId: ' MX.Example.ORG '));
        $headers = "Authentication-Results: mx.example.org;\n\tdkim=pass header.d=example.com;\n\tspf=pass smtp.mailfrom=ada@example.com;\n\tdmarc=pass header.from=example.com\n"
            ."From: Ada <ada@example.com>\nTo: smart@example.org\n";

        self::assertNull($screen->refusal($headers, 'ada@example.com'));
    }

    public function testTheTrustedServerOfAnotherProviderRefusesAForgedSender(): void
    {
        $screen = new SmartMailboxScreen(new SmartMailboxConfig(trustedAuthservId: 'mx.example.org'));
        $forged = "Authentication-Results: mx.example.org; spf=pass smtp.mailfrom=bounce@attacker.test; dmarc=fail header.from=example.com\n"
            ."From: ada@example.com\nTo: smart@example.org\n";

        self::assertSame(SmartMailboxRefusal::UnauthenticatedSender, $screen->refusal($forged, 'ada@example.com'));
    }

    public function testGmailsVerdictDoesNotCountForAnotherProvider(): void
    {
        $screen = new SmartMailboxScreen(new SmartMailboxConfig(trustedAuthservId: 'mx.example.org'));

        self::assertSame(SmartMailboxRefusal::NoTrustedVerdict, $screen->refusal(self::CONFIRMED, 'ada@example.com'));
    }

    public function testItListsTheServerIdsTheEmailCarries(): void
    {
        $headers = "Authentication-Results: mx.example.org (Postfix) 1; dmarc=pass header.from=example.com\n"
            ."Authentication-Results: spf=pass (sender IP is 203.0.113.7) smtp.mailfrom=example.com\n"
            ."Authentication-Results: Mail.Attacker.Test; dmarc=pass header.from=example.com\n"
            ."From: ada@example.com\n\nAuthentication-Results: body.test; none\n";

        self::assertSame(['mx.example.org', 'mail.attacker.test'], (new SmartMailboxScreen())->authservIds($headers));
        self::assertSame([], (new SmartMailboxScreen())->authservIds("From: ada@example.com\n"));
    }

    public function testAnInvalidTrustedServerIdIsReportedInsteadOfUsed(): void
    {
        $screen = new SmartMailboxScreen(new SmartMailboxConfig(trustedAuthservId: 'mx.google.com; dmarc=pass'));

        $this->expectException(InvalidSmartMailboxConfig::class);
        $this->expectExceptionMessage('SMART_MAILBOX_TRUSTED_AUTHSERV_ID');
        $screen->refusal(self::CONFIRMED, 'ada@example.com');
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function alignedSenders(): iterable
    {
        yield 'DKIM for the From domain, no DMARC record' => ['mx.google.com; dkim=pass header.i=@example.com header.s=s1', 'ada@example.com'];
        yield 'DKIM for the parent of the From domain' => ['mx.google.com; dkim=pass header.d=example.com', 'ada@mail.example.com'];
        yield 'SPF for a subdomain of the From domain' => ['mx.google.com; spf=pass smtp.mailfrom=bounce@mail.example.com', 'ada@example.com'];
        yield 'SPF passed, DMARC record absent' => ['mx.google.com; spf=pass smtp.mailfrom=example.com; dmarc=none header.from=example.com', 'ada@example.com'];
        yield 'one of two signatures is the From domain' => ['mx.google.com; dkim=pass header.i=@sender.test; dkim=pass header.i=@example.com', 'ada@example.com'];
    }

    #[DataProvider('alignedSenders')]
    public function testSpfOrDkimForTheFromDomainConfirmsTheSender(string $authenticationResults, string $from): void
    {
        self::assertNull($this->refusal("Authentication-Results: {$authenticationResults}\nFrom: {$from}\n", $from));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function automaticMail(): iterable
    {
        yield 'an auto-reply' => ['Auto-Submitted: auto-replied', 'ada@example.com'];
        yield 'a generated notice' => ['Auto-Submitted: auto-generated; type=notice', 'ada@example.com'];
        yield 'bulk mail' => ['Precedence: bulk', 'ada@example.com'];
        yield 'an out-of-office precedence' => ['Precedence: auto_reply', 'ada@example.com'];
        yield 'a mailing list' => ['List-Id: <news.example.com>', 'ada@example.com'];
        yield 'a newsletter' => ['List-Unsubscribe: <mailto:leave@example.com>', 'ada@example.com'];
        yield 'a bounce' => ['Return-Path: <>', 'ada@example.com'];
        yield 'the mail system' => ['X-Mailer: any', 'MAILER-DAEMON@example.com'];
        yield 'a no-reply sender' => ['X-Mailer: any', 'no-reply@example.com'];
    }

    #[DataProvider('automaticMail')]
    public function testAutomaticMailIsLeftUnanswered(string $header, string $from): void
    {
        $headers = str_starts_with($header, 'Return-Path:')
            ? str_replace("Return-Path: <ada@example.com>\n", $header."\n", $this->confirmed())
            : str_replace("From: Ada <ada@example.com>\n", "From: {$from}\n{$header}\n", $this->confirmed());

        self::assertSame(SmartMailboxRefusal::AutomaticMail, $this->refusal($headers, $from));
        self::assertSame(SmartMailboxRefusal::AutomaticMail, (new SmartMailboxScreen())->refusal($headers, $from, false));
    }

    public function testAPersonWhoDeclaresTheirMailManualIsAnswered(): void
    {
        $headers = str_replace("Subject: Hello\n", "Subject: Hello\nAuto-Submitted: no\n", $this->confirmed());

        self::assertNull($this->refusal($headers, 'ada@example.com'));
    }

    public function testTheSenderCheckCanBeSwitchedOff(): void
    {
        $headers = "From: ada@example.com\nTo: smart@synaplan.net\n";

        self::assertNull((new SmartMailboxScreen())->refusal($headers, 'ada@example.com', false));
    }

    private function refusal(string $headers, string $from): ?SmartMailboxRefusal
    {
        return (new SmartMailboxScreen())->refusal($headers, $from);
    }

    private function confirmed(): string
    {
        return self::CONFIRMED."\n";
    }
}
