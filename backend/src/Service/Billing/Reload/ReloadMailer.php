<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The mails about a budget reload.
 *
 * A reload that became credit sends the person a receipt
 * ({@see reloaded()}) and the operator one line ({@see tellOperator()}).
 * An automatic reload that could not be charged tells the person so
 * ({@see couldNotReload()}): nobody was at the screen to see it fail.
 *
 * The receipt names the credit, which excludes tax. The invoice with the
 * tax is Stripe's, and the mail links to its page. A mail that cannot be
 * sent is logged; it never undoes a credit.
 *
 * Called by {@see ReloadReceipt} and {@see AutoReload}.
 */
final readonly class ReloadMailer
{
    /** Where a person manages the reload, under the address of the app. */
    public const BILLING_PATH = '/settings/billing';

    /** The saved payment method was declined. The reload stays open. */
    public const DECLINED = 'declined';
    /** The bank wants the payment confirmed, or no card is saved. The reload waits on the page of its invoice. */
    public const NEEDS_THE_PERSON = 'confirm';
    /** The payment provider gave no answer to the charge. The reload stays open, and only the person's click settles it. */
    public const UNANSWERED = 'unanswered';
    /** The reload could not be started, and the billing month has no further automatic attempt. */
    public const STOPPED = 'stopped';

    /** The line that says what the person can do, for the reasons that have one of their own. */
    private const NEXT = [self::UNANSWERED => 'failed.unanswered_next', self::STOPPED => 'failed.stopped_next'];

    public function __construct(
        private MailerInterface $mailer,
        private Environment $twig,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl,
        #[Autowire(env: 'default::APP_SENDER_EMAIL')]
        private ?string $senderEmail = null,
        #[Autowire(env: 'default::APP_SENDER_NAME')]
        private ?string $senderName = null,
        #[Autowire(env: 'default::APP_ADMIN_EMAIL')]
        private ?string $adminEmail = null,
    ) {
    }

    /**
     * The receipt of a reload that became credit.
     *
     * @param float                      $creditEur  the euros added to the budget, excluding tax
     * @param string|null                $invoiceUrl the page of the invoice; null links to the billing page instead
     * @param array{0: int, 1: int}|null $automatic  for a reload that started by itself: which one of this billing month it was, and how many a month allows. Null for a reload by hand
     * @param float                      $triggerEur the remaining budget at or under which an automatic reload starts
     */
    public function reloaded(string $to, string $locale, float $creditEur, ?string $invoiceUrl, ?array $automatic, float $triggerEur): void
    {
        $amount = self::euros($creditEur, $locale);
        $lines = [$this->text('paid.body', $locale, ['%amount%' => $amount])];
        if (null !== $automatic) {
            [$count, $cap] = $automatic;
            $lines[] = $this->text('paid.auto', $locale, ['%trigger%' => self::euros($triggerEur, $locale)]);
            $lines[] = $this->text($count >= $cap ? 'paid.last' : 'paid.count', $locale, ['%count%' => (string) $count, '%cap%' => (string) $cap]);
        }

        $this->send($to, $locale, 'receipt', $this->text('paid.subject', $locale, ['%amount%' => $amount]), [
            'title' => $this->text('paid.title', $locale),
            'lines' => $lines,
            'button' => $this->text(null === $invoiceUrl ? 'failed.button' : 'paid.button', $locale),
            'url' => $invoiceUrl ?? $this->billingUrl(),
            'manage' => $this->text('paid.manage', $locale),
            'manage_url' => $this->billingUrl(),
        ]);
    }

    /**
     * Tells the person that an automatic reload was not charged, and what
     * they can do about it.
     *
     * @param int    $amountEur the whole euros the reload was started with
     * @param string $reason    why it was not charged: {@see DECLINED}, {@see NEEDS_THE_PERSON}, {@see UNANSWERED} or {@see STOPPED}
     */
    public function couldNotReload(string $to, string $locale, int $amountEur, string $reason): void
    {
        $amount = self::euros((float) $amountEur, $locale);
        $title = $this->text('failed.title', $locale);

        $this->send($to, $locale, 'failure', $title, [
            'title' => $title,
            'lines' => [
                $this->text('failed.'.$reason, $locale, ['%amount%' => $amount]),
                $this->text(self::NEXT[$reason] ?? 'failed.next', $locale),
            ],
            'button' => $this->text('failed.button', $locale),
            'url' => $this->billingUrl(),
            'manage' => null,
            'manage_url' => null,
        ]);
    }

    /**
     * One line to the operator inbox for a reload that became credit. In
     * English, as every operator mail. Nothing is sent when the install
     * names no inbox.
     */
    public function tellOperator(int $userId, string $userMail, float $creditEur, bool $automatic, ?string $invoiceId): void
    {
        $inbox = self::address($this->adminEmail) ?? self::address($this->senderEmail);
        if (null === $inbox) {
            return;
        }
        $line = sprintf(
            'Account %d (%s) reloaded its usage budget: %s of credit, %s. Stripe invoice: %s.',
            $userId,
            $userMail,
            self::euros($creditEur, 'en'),
            $automatic ? 'started by itself' : 'started with a click',
            $invoiceId ?? 'none',
        );

        $this->deliver((new Email())->from($this->from())->to($inbox)->subject(sprintf('Reload credited: %s', self::euros($creditEur, 'en')))->text($line), 'operator');
    }

    /**
     * An amount of euros as a person of $locale reads it. Written out here
     * because the image is not required to carry the intl extension.
     */
    public static function euros(float $amount, string $locale): string
    {
        return match ($locale) {
            'de', 'es', 'fr' => number_format($amount, 2, ',', '.')."\u{00A0}€",
            'tr' => '€'.number_format($amount, 2, ',', '.'),
            default => '€'.number_format($amount, 2, '.', ','),
        };
    }

    /**
     * @param array<string, mixed> $context what the template shows
     */
    private function send(string $to, string $locale, string $kind, string $subject, array $context): void
    {
        $html = $this->twig->render('emails/reload.html.twig', [
            ...$context,
            'or_copy' => $this->text('or_copy', $locale),
            'footer_company' => $this->translator->trans('email.footer.company', [], 'emails', $locale),
            'footer_rights' => $this->translator->trans('email.footer.rights', [], 'emails', $locale),
        ]);

        $this->deliver((new Email())->from($this->from())->to($to)->subject($subject)->html($html), $kind);
    }

    /** Sends one mail. A failure is logged: the reload stands as it is, with or without the mail. */
    private function deliver(Email $email, string $kind): void
    {
        try {
            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $this->logger->error('Reload mail could not be sent', ['kind' => $kind, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param array<string, string> $parameters
     */
    private function text(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans('email.reload.'.$key, $parameters, 'emails', $locale);
    }

    private function billingUrl(): string
    {
        return rtrim($this->frontendUrl, '/').self::BILLING_PATH;
    }

    private function from(): string
    {
        return sprintf('%s <%s>', self::address($this->senderName) ?? 'Synaplan', self::address($this->senderEmail) ?? 'noreply@synaplan.com');
    }

    /** A configured value, or null when it is not set or blank. */
    private static function address(?string $value): ?string
    {
        $value = trim((string) $value);

        return '' !== $value ? $value : null;
    }
}
