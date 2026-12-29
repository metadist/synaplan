<?php

namespace App\Tests\Unit;

use App\Service\Email\InternalEmailService;
use App\Service\Message\GeneratedMediaTextRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

class InternalEmailServiceTest extends TestCase
{
    public function testVerificationEmailStructure(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $twig = $this->createMock(Environment::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        // Expect send to be called once
        $mailer->expects($this->once())
            ->method('send');

        $service = new InternalEmailService($mailer, $twig, $translator, $logger, new GeneratedMediaTextRenderer($translator));
        $service->sendVerificationEmail('test@example.com', 'test_token_123');

        $this->assertTrue(true, 'Verification email method called successfully');
    }

    public function testPasswordResetEmailStructure(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $twig = $this->createMock(Environment::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $mailer->expects($this->once())
            ->method('send');

        $service = new InternalEmailService($mailer, $twig, $translator, $logger, new GeneratedMediaTextRenderer($translator));
        $service->sendPasswordResetEmail('test@example.com', 'reset_token_456');

        $this->assertTrue(true, 'Password reset email method called successfully');
    }

    public function testAiResponseEmailWithMinimalParams(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $twig = $this->createMock(Environment::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $mailer->expects($this->once())
            ->method('send');

        $service = new InternalEmailService($mailer, $twig, $translator, $logger, new GeneratedMediaTextRenderer($translator));
        $service->sendAiResponseEmail(
            'user@example.com',
            'Test Subject',
            'Rate limit exceeded. Please try again later.',
            '<msg-123@mail.example.com>',
            originalRecipient: 'smart@synaplan.net',
        );
    }

    public function testAiResponseEmailWithResetTime(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $twig = $this->createMock(Environment::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $mailer->expects($this->once())
            ->method('send');

        $service = new InternalEmailService($mailer, $twig, $translator, $logger, new GeneratedMediaTextRenderer($translator));
        $service->sendAiResponseEmail(
            'user@example.com',
            'Test Subject',
            "Rate limit exceeded. Please try again later.\n\nYour limit will reset at: 2026-03-13 15:00:00",
            originalRecipient: 'smart@synaplan.net',
        );
    }

    /**
     * Sprint 5: a multi-task turn can produce several files. The primary
     * attachment plus each additional attachment must be attached to the email.
     */
    public function testAiResponseEmailAttachesPrimaryAndAdditionalFiles(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $twig = $this->createMock(Environment::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $primary = (string) tempnam(sys_get_temp_dir(), 'mt_audio_');
        $extra = (string) tempnam(sys_get_temp_dir(), 'mt_img_');
        file_put_contents($primary, 'audio-bytes');
        file_put_contents($extra, 'image-bytes');

        $captured = null;
        $mailer->expects($this->once())
            ->method('send')
            ->willReturnCallback(function ($email) use (&$captured): void {
                $captured = $email;
            });

        $service = new InternalEmailService($mailer, $twig, $translator, $logger, new GeneratedMediaTextRenderer($translator));
        $service->sendAiResponseEmail(
            'user@example.com',
            'Test Subject',
            'Here are your results.',
            attachmentPath: $primary,
            mediaType: 'audio',
            additionalAttachmentPaths: [$extra],
        );

        self::assertNotNull($captured);
        // Primary (audio) + one additional (image) = 2 attachments.
        self::assertCount(2, $captured->getAttachments());

        @unlink($primary);
        @unlink($extra);
    }

    public function testAiResponseEmailSkipsMissingAdditionalFiles(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $twig = $this->createMock(Environment::class);
        $translator = $this->createMock(TranslatorInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $captured = null;
        $mailer->expects($this->once())
            ->method('send')
            ->willReturnCallback(function ($email) use (&$captured): void {
                $captured = $email;
            });

        $service = new InternalEmailService($mailer, $twig, $translator, $logger, new GeneratedMediaTextRenderer($translator));
        $service->sendAiResponseEmail(
            'user@example.com',
            'Test Subject',
            'No attachments here.',
            additionalAttachmentPaths: ['/tmp/does-not-exist-'.uniqid().'.mp3', ''],
        );

        self::assertNotNull($captured);
        self::assertCount(0, $captured->getAttachments());
    }

    // ---- email_me DAG node: sendTaskResultEmail ----

    /**
     * Service whose mailer captures the (single) sent email into $captured.
     */
    private function taskResultService(?Email &$captured): InternalEmailService
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())
            ->method('send')
            ->willReturnCallback(function ($email) use (&$captured): void {
                $captured = $email;
            });

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);

        return new InternalEmailService(
            $mailer,
            $this->createMock(Environment::class),
            $translator,
            $this->createMock(LoggerInterface::class),
            new GeneratedMediaTextRenderer($translator),
        );
    }

    /**
     * The multi-MIME contract: the FIRST image is embedded inline (CID) so
     * mail clients render it in the body; every other file (audio before the
     * image, calendar invite after it) is a regular attachment.
     */
    public function testTaskResultEmailEmbedsFirstImageAndAttachesRest(): void
    {
        $mp3 = sys_get_temp_dir().'/task_'.uniqid().'.mp3';
        $png = sys_get_temp_dir().'/task_'.uniqid().'.png';
        $ics = sys_get_temp_dir().'/task_'.uniqid().'.ics';
        file_put_contents($mp3, 'audio-bytes');
        file_put_contents($png, 'image-bytes');
        file_put_contents($ics, 'BEGIN:VCALENDAR');

        $captured = null;
        $service = $this->taskResultService($captured);
        $service->sendTaskResultEmail('owner@example.com', 'Your results', "# Spring Poem\n\nRoses are red.", [
            ['path' => $mp3, 'type' => 'audio'],
            ['path' => $png, 'type' => 'image'],
            ['path' => $ics, 'type' => 'document'],
        ]);

        self::assertNotNull($captured);
        self::assertSame('Your results', $captured->getSubject());
        self::assertCount(3, $captured->getAttachments());

        $inline = array_values(array_filter(
            $captured->getAttachments(),
            static fn ($part) => 'inline' === $part->getDisposition(),
        ));
        self::assertCount(1, $inline, 'exactly the first image must be embedded inline');
        self::assertStringContainsString('cid:generated-image', (string) $captured->getHtmlBody());
        // Markdown body rendered to HTML, raw markdown kept as the text part.
        self::assertStringContainsString('<h1>Spring Poem</h1>', (string) $captured->getHtmlBody());
        self::assertStringContainsString('# Spring Poem', (string) $captured->getTextBody());

        @unlink($mp3);
        @unlink($png);
        @unlink($ics);
    }

    public function testATaskResultFileIsAttachedUnderItsShownNameNotItsStoredOne(): void
    {
        $stored = sys_get_temp_dir().'/tts_'.uniqid().'.wav';
        $plain = sys_get_temp_dir().'/task_'.uniqid().'.pdf';
        file_put_contents($stored, 'audio-bytes');
        file_put_contents($plain, 'pdf-bytes');

        $captured = null;
        $this->taskResultService($captured)->sendTaskResultEmail('owner@example.com', 'Files', 'Here.', [
            ['path' => $stored, 'type' => null, 'name' => 'speech_2026-12-15.wav'],
            ['path' => $plain, 'type' => null, 'name' => "../evil\r\nname.pdf"],
        ]);

        self::assertNotNull($captured);
        $names = array_map(static fn ($part): ?string => $part->getFilename(), $captured->getAttachments());
        self::assertSame(['speech_2026-12-15.wav', 'evil_name.pdf'], $names);

        @unlink($stored);
        @unlink($plain);
    }

    public function testTaskResultEmailWithTextOnly(): void
    {
        $captured = null;
        $service = $this->taskResultService($captured);
        $service->sendTaskResultEmail('owner@example.com', 'Your results', 'Just the poem.');

        self::assertNotNull($captured);
        self::assertCount(0, $captured->getAttachments());
        self::assertStringNotContainsString('cid:generated-image', (string) $captured->getHtmlBody());
        self::assertStringNotContainsString('automatic_notice', (string) $captured->getTextBody());
    }

    public function testAutomaticAgentNoticeSitsAboveTheResult(): void
    {
        $captured = null;
        $service = $this->taskResultService($captured);
        $service->sendTaskResultEmail(
            'owner@example.com',
            'Your results',
            $service->withAutomaticAgentNotice('Just the poem.', 'de'),
        );

        self::assertNotNull($captured);
        self::assertStringStartsWith("email.task_result.automatic_notice\n\nJust the poem.", (string) $captured->getTextBody());
        self::assertStringContainsString('email.task_result.automatic_notice', (string) $captured->getHtmlBody());
    }

    public function testTaskResultEmailSkipsMissingFiles(): void
    {
        $captured = null;
        $service = $this->taskResultService($captured);
        $service->sendTaskResultEmail('owner@example.com', 'Your results', 'Body.', [
            ['path' => '/tmp/does-not-exist-'.uniqid().'.png', 'type' => 'image'],
        ]);

        self::assertNotNull($captured);
        self::assertCount(0, $captured->getAttachments());
    }

    /**
     * Approval mail goes out in the account language, with the real catalog,
     * so a missing or misspelled key shows up as a failing test.
     */
    public function testApprovalMailsUseTheAccountLanguage(): void
    {
        $sent = [];
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(function ($email) use (&$sent): void {
            $sent[] = $email;
        });
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'de'] as $locale) {
            $translator->addResource('yaml', dirname(__DIR__, 2).'/translations/emails.'.$locale.'.yaml', $locale, 'emails');
        }
        $service = new InternalEmailService($mailer, $this->createStub(Environment::class), $translator, $this->createStub(LoggerInterface::class));

        $service->sendApprovalRequestEmail('owner@example.com', 'E-Mail senden', 'https://app.example.test/channels/approvals', 'de');
        $service->sendApprovalRequestEmail('owner@example.com', '', 'https://app.example.test/channels/approvals', 'de');
        $service->sendApprovalDigestEmail('owner@example.com', ['Send the offer'], 1, 'de');
        $service->sendApprovalDigestEmail('owner@example.com', ['Send the offer', 'Book the flight'], 2, 'de');

        self::assertCount(4, $sent);
        [$request, $unnamed, $digest, $digestOfTwo] = $sent;
        self::assertInstanceOf(Email::class, $request);
        self::assertSame('Wartet auf deine Freigabe', $request->getSubject());
        self::assertStringContainsString('E-Mail senden wartet auf deine Freigabe.', (string) $request->getTextBody());
        self::assertStringContainsString('https://app.example.test/channels/approvals', (string) $request->getTextBody());
        self::assertInstanceOf(Email::class, $unnamed);
        self::assertStringContainsString('Ein Tool wartet auf deine Freigabe.', (string) $unnamed->getTextBody());
        self::assertInstanceOf(Email::class, $digest);
        self::assertSame('1 Aktion wartet auf deine Freigabe', $digest->getSubject());
        self::assertStringContainsString('- Send the offer', (string) $digest->getTextBody());
        self::assertInstanceOf(Email::class, $digestOfTwo);
        self::assertSame('2 Aktionen warten auf deine Freigabe', $digestOfTwo->getSubject());
    }

    // ---- transient SMTP failure retry (AWS SES idle-timeout, see sendWithRetry) ----

    private function serviceWithMailer(MailerInterface $mailer): InternalEmailService
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);

        return new InternalEmailService(
            $mailer,
            $this->createMock(Environment::class),
            $translator,
            $this->createMock(LoggerInterface::class),
            new GeneratedMediaTextRenderer($translator),
        );
    }

    /**
     * The SES stale-connection failure ("451 4.4.2 Timeout waiting for data
     * from client.") must be retried once — the retry runs on a fresh
     * connection and succeeds, so the caller never sees the error.
     */
    public function testTransient451IsRetriedOnceAndSucceeds(): void
    {
        $calls = 0;
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function () use (&$calls): void {
                if (1 === ++$calls) {
                    throw new UnexpectedResponseException('Expected response code "250" but got code "451", with message "451 4.4.2 Timeout waiting for data from client.".', 451);
                }
            });

        $this->serviceWithMailer($mailer)
            ->sendTaskResultEmail('owner@example.com', 'Your results', 'Body.');
    }

    /** Socket-level failures (connection reset, EOF) are transient too. */
    public function testSocketLevelTransportFailureIsRetried(): void
    {
        $calls = 0;
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function () use (&$calls): void {
                if (1 === ++$calls) {
                    throw new TransportException('Connection to "smtp.example.com:587" has been closed unexpectedly.');
                }
            });

        $this->serviceWithMailer($mailer)
            ->sendTaskResultEmail('owner@example.com', 'Your results', 'Body.');
    }

    /** Permanent SMTP rejections (5xx) must NOT be retried. */
    public function testPermanent5xxIsNotRetried(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())
            ->method('send')
            ->willThrowException(new UnexpectedResponseException(
                'Expected response code "250" but got code "554", with message "554 Message rejected".',
                554,
            ));

        $this->expectException(UnexpectedResponseException::class);

        $this->serviceWithMailer($mailer)
            ->sendTaskResultEmail('owner@example.com', 'Your results', 'Body.');
    }

    /** If the retry fails as well, the error propagates to the caller. */
    public function testSecondFailurePropagates(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->exactly(2))
            ->method('send')
            ->willThrowException(new UnexpectedResponseException(
                'Expected response code "250" but got code "451", with message "451 4.4.2 Timeout waiting for data from client.".',
                451,
            ));

        $this->expectException(UnexpectedResponseException::class);

        $this->serviceWithMailer($mailer)
            ->sendTaskResultEmail('owner@example.com', 'Your results', 'Body.');
    }

    // ---- operator inbox for abuse reports (App Store Review Guideline 1.2) ----

    /**
     * `.env.example` ships APP_ADMIN_EMAIL blank, so a deployment that copied it
     * has the key set to an empty string. `??` returns that empty string instead
     * of falling through, and the report Apple requires an operator to act on
     * was addressed to nobody.
     */
    public function testAbuseReportFallsBackWhenTheAdminInboxIsBlank(): void
    {
        $recipients = $this->recipientsOfModerationReport([
            'APP_ADMIN_EMAIL' => '',
            'APP_SENDER_EMAIL' => 'ops@example.test',
        ]);

        self::assertSame(['ops@example.test'], $recipients);
    }

    /** With neither address configured the report still reaches the abuse contact. */
    public function testAbuseReportReachesTheFixedContactWhenNothingIsConfigured(): void
    {
        $recipients = $this->recipientsOfModerationReport([
            'APP_ADMIN_EMAIL' => '   ',
            'APP_SENDER_EMAIL' => '',
        ]);

        self::assertSame(['team@synaplan.com'], $recipients);
    }

    /** A configured operator inbox wins over both fallbacks. */
    public function testAbuseReportPrefersTheConfiguredOperatorInbox(): void
    {
        $recipients = $this->recipientsOfModerationReport([
            'APP_ADMIN_EMAIL' => 'abuse@example.test',
            'APP_SENDER_EMAIL' => 'ops@example.test',
        ]);

        self::assertSame(['abuse@example.test'], $recipients);
    }

    /**
     * A report is stored before the notification is attempted, so a bad operator
     * address must never travel back to the reporting user. The controller maps
     * InvalidArgumentException to a 400 with the raw message, which is exactly
     * what an App Review tester would see.
     */
    public function testAnUnusableOperatorAddressNeverReachesTheReportingUser(): void
    {
        $previous = $_ENV['APP_ADMIN_EMAIL'] ?? null;
        $_ENV['APP_ADMIN_EMAIL'] = 'not an address';

        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->never())->method('send');

        try {
            $this->serviceWithMailer($mailer)->sendModerationReportEmail($this->moderationReport());
        } finally {
            if (null === $previous) {
                unset($_ENV['APP_ADMIN_EMAIL']);
            } else {
                $_ENV['APP_ADMIN_EMAIL'] = $previous;
            }
        }
    }

    /**
     * @param array<string, string> $env
     *
     * @return list<string>
     */
    private function recipientsOfModerationReport(array $env): array
    {
        $previous = [];
        foreach ($env as $key => $value) {
            $previous[$key] = $_ENV[$key] ?? null;
            $_ENV[$key] = $value;
        }

        $recipients = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())
            ->method('send')
            ->willReturnCallback(function (RawMessage $message) use (&$recipients): void {
                self::assertInstanceOf(Email::class, $message);
                $recipients = array_map(
                    static fn (Address $address): string => $address->getAddress(),
                    $message->getTo(),
                );
            });

        try {
            $this->serviceWithMailer($mailer)->sendModerationReportEmail($this->moderationReport());
        } finally {
            foreach ($previous as $key => $value) {
                if (null === $value) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $value;
                }
            }
        }

        return $recipients;
    }

    /**
     * @return array{id:int,kind:string,contentType:string,contentId:int,reason:string,details:?string,reporterId:int,reporterEmail:?string,reportedUserId:?int,reportedUserEmail:?string,created:string}
     */
    private function moderationReport(): array
    {
        return [
            'id' => 7,
            'kind' => 'shared_content',
            'contentType' => 'message',
            'contentId' => 42,
            'reason' => 'hate_speech',
            'details' => null,
            'reporterId' => 1,
            'reporterEmail' => 'reporter@example.test',
            'reportedUserId' => null,
            'reportedUserEmail' => null,
            'created' => '2026-08-01 12:00:00',
        ];
    }
}
