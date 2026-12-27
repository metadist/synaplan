<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

use App\Service\Billing\Reload\ReloadMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The mails about a reload read as written in each of the five languages:
 * no key, no placeholder, the amount the way that language writes money,
 * and a link the person can follow.
 *
 * The real translator and the real template render the mail. Only the
 * transport is a recorder.
 */
final class ReloadMailerTest extends KernelTestCase
{
    private const FRONTEND = 'https://app.example.test';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function languages(): iterable
    {
        yield 'English' => ['en', '€20.00'];
        yield 'German' => ['de', "20,00\u{00A0}€"];
        yield 'Spanish' => ['es', "20,00\u{00A0}€"];
        yield 'French' => ['fr', "20,00\u{00A0}€"];
        yield 'Turkish' => ['tr', '€20,00'];
    }

    #[DataProvider('languages')]
    public function testEveryReloadMailIsWrittenOutInTheLanguage(string $locale, string $twenty): void
    {
        $mails = [
            'receipt by hand' => $this->sent(static fn (ReloadMailer $mailer) => $mailer->reloaded('ada@example.com', $locale, 20.0, 'https://invoice.example.test/i/1', null, 1.0)),
            'receipt automatic' => $this->sent(static fn (ReloadMailer $mailer) => $mailer->reloaded('ada@example.com', $locale, 20.0, 'https://invoice.example.test/i/1', [2, 3], 1.0)),
            'receipt last' => $this->sent(static fn (ReloadMailer $mailer) => $mailer->reloaded('ada@example.com', $locale, 20.0, null, [3, 3], 1.0)),
            'declined' => $this->sent(static fn (ReloadMailer $mailer) => $mailer->couldNotReload('ada@example.com', $locale, 20, false)),
            'confirm' => $this->sent(static fn (ReloadMailer $mailer) => $mailer->couldNotReload('ada@example.com', $locale, 20, true)),
        ];

        foreach ($mails as $name => $mail) {
            $text = $mail->getSubject().' '.html_entity_decode((string) $mail->getHtmlBody(), \ENT_QUOTES | \ENT_HTML5);
            $where = $locale.', '.$name;

            self::assertStringNotContainsString('email.reload', $text, 'a key nobody translated: '.$where);
            self::assertDoesNotMatchRegularExpression('/%[a-z_]+%/', $text, 'a placeholder nobody filled: '.$where);
            self::assertStringContainsString($twenty, $text, 'the amount as this language writes it: '.$where);
            self::assertStringContainsString(self::FRONTEND.ReloadMailer::BILLING_PATH, $text, 'the way to the billing page: '.$where);
        }

        self::assertStringContainsString('https://invoice.example.test/i/1', (string) $mails['receipt by hand']->getHtmlBody());
        self::assertNotSame($mails['receipt automatic']->getHtmlBody(), $mails['receipt last']->getHtmlBody(), 'the last automatic reload of the month says so');
        self::assertNotSame($mails['declined']->getHtmlBody(), $mails['confirm']->getHtmlBody());
    }

    public function testFrenchIsNotEnglish(): void
    {
        $french = $this->sent(static fn (ReloadMailer $mailer) => $mailer->couldNotReload('ada@example.com', 'fr', 20, false));
        $english = $this->sent(static fn (ReloadMailer $mailer) => $mailer->couldNotReload('ada@example.com', 'en', 20, false));

        self::assertNotSame($english->getSubject(), $french->getSubject());
        self::assertStringContainsString('recharger', (string) $french->getSubject());
    }

    public function testTheOperatorLineGoesToTheOperatorInboxAndNamesTheInvoice(): void
    {
        $mail = $this->sent(static fn (ReloadMailer $mailer) => $mailer->tellOperator(42, 'ada@example.com', 20.0, true, 'in_test_operator'), admin: 'billing@example.test');

        self::assertSame('billing@example.test', $mail->getTo()[0]->getAddress());
        self::assertSame('Reload credited: €20.00', $mail->getSubject());
        self::assertSame('Account 42 (ada@example.com) reloaded its usage budget: €20.00 of credit, started by itself. Stripe invoice: in_test_operator.', $mail->getTextBody());
    }

    public function testWithoutAnOperatorInboxTheLineGoesToTheSenderAndWithoutEitherNowhere(): void
    {
        $mail = $this->sent(static fn (ReloadMailer $mailer) => $mailer->tellOperator(42, 'ada@example.com', 20.0, false, null), admin: ' ');
        self::assertSame('sender@example.test', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('started with a click. Stripe invoice: none.', (string) $mail->getTextBody());

        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::never())->method('send');
        $this->mailer($transport, sender: null, admin: null)->tellOperator(42, 'ada@example.com', 20.0, false, null);
    }

    public function testAMailThatCannotBeSentIsNotAnError(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::once())->method('send')->willThrowException(new TransportException('The mail server is away.'));

        $this->mailer($transport)->reloaded('ada@example.com', 'en', 20.0, null, null, 1.0);
    }

    /**
     * @param callable(ReloadMailer): void $send
     */
    private function sent(callable $send, ?string $admin = null): Email
    {
        $captured = null;
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::once())->method('send')->willReturnCallback(static function (Email $email) use (&$captured): void {
            $captured = $email;
        });

        $send($this->mailer($transport, admin: $admin));
        self::assertInstanceOf(Email::class, $captured);

        return $captured;
    }

    private function mailer(MailerInterface $transport, ?string $sender = 'sender@example.test', ?string $admin = null): ReloadMailer
    {
        self::bootKernel();
        $container = static::getContainer();

        return new ReloadMailer(
            $transport,
            $container->get(Environment::class),
            $container->get(TranslatorInterface::class),
            new NullLogger(),
            self::FRONTEND.'/',
            $sender,
            'Synaplan',
            $admin,
        );
    }
}
