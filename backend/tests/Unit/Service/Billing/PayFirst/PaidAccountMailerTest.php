<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\PayFirst;

use App\Model\AccountLevel;
use App\Service\Billing\PayFirst\PaidAccountMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The mail a pay-first buyer gets names the plan the way people read it:
 * "EDU", "CORE", "PRO", "Legacy Pro". The name comes from the level
 * registry, in every language, for both mails.
 *
 * The real translator and the real template render the mail. Only the
 * transport is a recorder.
 */
final class PaidAccountMailerTest extends KernelTestCase
{
    private const LOCALES = ['en', 'de', 'es', 'fr', 'tr'];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function plans(): iterable
    {
        yield 'EDU' => ['EDU', 'EDU'];
        yield 'CORE' => ['CORE', 'CORE'];
        yield 'PRO' => ['PRO', 'PRO'];
        yield 'Legacy Pro' => ['LPRO', 'Legacy Pro'];
        yield 'Team' => ['TEAM', 'Team'];
        yield 'Business' => ['BUSINESS', 'Business'];
    }

    #[DataProvider('plans')]
    public function testBothMailsNameThePlanAsTheRegistryDoes(string $plan, string $name): void
    {
        foreach (self::LOCALES as $locale) {
            $ready = $this->mailFor(static fn (PaidAccountMailer $mailer) => $mailer->accountReady('ada@example.com', $plan, 'token-for-tests', $locale));
            $existing = $this->mailFor(static fn (PaidAccountMailer $mailer) => $mailer->planOnExistingAccount('ada@example.com', $plan, $locale));

            self::assertStringContainsString($name, (string) $ready->getHtmlBody(), $locale);
            self::assertStringContainsString($name, (string) $existing->getSubject(), $locale);
            self::assertStringContainsString($name, (string) $existing->getHtmlBody(), $locale);
        }
    }

    public function testNoMailSpellsALevelCodeAsAWord(): void
    {
        foreach (AccountLevel::PAID as $plan) {
            foreach (self::LOCALES as $locale) {
                $mail = $this->mailFor(static fn (PaidAccountMailer $mailer) => $mailer->planOnExistingAccount('ada@example.com', $plan, $locale));
                $text = $mail->getSubject().' '.$mail->getHtmlBody();

                self::assertDoesNotMatchRegularExpression('/\b(Edu|Core|Lpro|LPRO)\b/', $text, $plan.' in '.$locale);
            }
        }
    }

    /**
     * Sends through the mailer under test and returns what reached the transport.
     *
     * @param callable(PaidAccountMailer): void $send
     */
    private function mailFor(callable $send): Email
    {
        self::bootKernel();
        $sent = null;
        $transport = $this->createStub(MailerInterface::class);
        $transport->method('send')->willReturnCallback(static function (Email $email) use (&$sent): void {
            $sent = $email;
        });

        $send(new PaidAccountMailer(
            $transport,
            self::getContainer()->get(Environment::class),
            self::getContainer()->get(TranslatorInterface::class),
            new NullLogger(),
            'https://app.example',
        ));

        self::assertInstanceOf(Email::class, $sent);

        return $sent;
    }
}
