<?php

namespace App\Service\Email;

use App\AI\Health\ModelHealthAlert;
use App\Service\Message\GeneratedMediaTextRenderer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Internal Email Service.
 *
 * Handles system emails for authentication (verification, password reset, welcome).
 * Uses SMTP configuration from environment variables (MAILER_DSN).
 * Supports multilingual emails based on user locale.
 */
final readonly class InternalEmailService
{
    public function __construct(
        private MailerInterface $mailer,
        private Environment $twig,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private ?GeneratedMediaTextRenderer $mediaTextRenderer = null,
        private ?MailerConfig $mailerConfig = null,
        private ?AiResponseEmailBody $emailBodies = null,
        private SmartEmailHelper $smartEmails = new SmartEmailHelper(),
    ) {
    }

    /**
     * Send with ONE retry on transient transport failures.
     *
     * In long-running processes (FrankenPHP workers, messenger consumers) the
     * SMTP connection is kept open between sends. AWS SES closes connections
     * idle for ~10s — a hard limit below Symfony's default 100s ping threshold
     * — so the next send on a reused connection fails with
     * "451 4.4.2 Timeout waiting for data from client." even though nothing is
     * wrong with the message. A failed attempt resets the transport's idle
     * clock, which makes the retry NOOP-ping first, detect the dead socket and
     * reconnect — so a single retry reliably recovers.
     *
     * Permanent SMTP rejections (5xx) are NOT retried.
     */
    private function sendWithRetry(Email $email): void
    {
        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            if ($e instanceof UnexpectedResponseException && $e->getCode() >= 500) {
                throw $e;
            }

            $this->logger->warning('Transient mail transport failure, retrying once on a fresh connection', [
                'error' => $e->getMessage(),
            ]);

            $this->mailer->send($email);
        }
    }

    /**
     * Send email verification link.
     */
    public function sendVerificationEmail(string $to, string $token, string $locale = 'en'): bool
    {
        if (null !== $this->mailerConfig && !$this->mailerConfig->isConfigured()) {
            $this->logger->warning('Verification email NOT delivered: mail transport is not configured', [
                'to' => $to,
                'locale' => $locale,
            ]);

            return false;
        }

        $frontendUrl = $_ENV['FRONTEND_URL'] ?? $_ENV['APP_URL'] ?? 'http://localhost:5173';
        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? 'noreply@synaplan.com';
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan';

        $verificationUrl = sprintf('%s/verify-email-callback?token=%s', $frontendUrl, $token);

        // Translate subject
        $subject = $this->translator->trans('email.verification.title', [], 'emails', $locale);

        $email = (new Email())
            ->from(sprintf('%s <%s>', $fromName, $fromEmail))
            ->to($to)
            ->subject($subject)
            ->html($this->renderTemplate('emails/verification.html.twig', [
                'verificationUrl' => $verificationUrl,
            ], $locale));

        try {
            $this->sendWithRetry($email);
            $this->logger->info('Verification email sent', ['to' => $to, 'locale' => $locale]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('Failed to send verification email', [
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Send password reset link.
     */
    public function sendPasswordResetEmail(string $to, string $token, string $locale = 'en'): void
    {
        $frontendUrl = $_ENV['FRONTEND_URL'] ?? $_ENV['APP_URL'] ?? 'http://localhost:5173';
        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? 'noreply@synaplan.com';
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan';

        $resetUrl = sprintf('%s/reset-password?token=%s', $frontendUrl, $token);

        // Translate subject
        $subject = $this->translator->trans('email.password_reset.title', [], 'emails', $locale);

        $email = (new Email())
            ->from(sprintf('%s <%s>', $fromName, $fromEmail))
            ->to($to)
            ->subject($subject)
            ->html($this->renderTemplate('emails/password-reset.html.twig', [
                'resetUrl' => $resetUrl,
            ], $locale));

        try {
            $this->sendWithRetry($email);
            $this->logger->info('Password reset email sent', ['to' => $to, 'locale' => $locale]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to send password reset email', [
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Send welcome email after email verification.
     */
    public function sendWelcomeEmail(string $to, string $name, string $locale = 'en'): void
    {
        $frontendUrl = $_ENV['FRONTEND_URL'] ?? $_ENV['APP_URL'] ?? 'http://localhost:5173';
        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? 'noreply@synaplan.com';
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan';

        // Translate subject
        $subject = $this->translator->trans('email.welcome.title', [], 'emails', $locale);

        $email = (new Email())
            ->from(sprintf('%s <%s>', $fromName, $fromEmail))
            ->to($to)
            ->subject($subject)
            ->html($this->renderTemplate('emails/welcome.html.twig', [
                'name' => $name,
                'app_url' => $frontendUrl,
            ], $locale));

        try {
            $this->sendWithRetry($email);
            $this->logger->info('Welcome email sent', ['to' => $to, 'locale' => $locale]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to send welcome email', [
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
            // Don't throw - welcome email is not critical
        }
    }

    private function imageAlt(?string $locale): string
    {
        if (null !== $this->mediaTextRenderer) {
            return $this->mediaTextRenderer->forUser(GeneratedMediaTextRenderer::MARKER_IMAGE, $locale, $locale);
        }

        return GeneratedMediaTextRenderer::renderModel(GeneratedMediaTextRenderer::MARKER_IMAGE);
    }

    /**
     * Send AI response email (for smart-address chat).
     *
     * @param string      $to                Recipient email address
     * @param string      $subject           Original email subject
     * @param string      $bodyText          AI response text (markdown format)
     * @param string|null $inReplyTo         Message ID for email threading
     * @param string|null $provider          AI provider name (e.g., 'ollama', 'openai')
     * @param string|null $model             AI model name (e.g., 'llama3.2')
     * @param float|null  $processingTime    Processing time in seconds
     * @param string|null $attachmentPath    Path to attachment file
     * @param string|null $originalRecipient The address the user originally wrote to (used as From/Reply-To)
     * @param string|null $mediaType         Type of media attachment ('image', 'video', 'audio') for inline embedding
     * @param string|null $locale            Recipient language for the image alternative text
     */
    public function sendAiResponseEmail(
        string $to,
        string $subject,
        string $bodyText,
        ?string $inReplyTo = null,
        ?string $provider = null,
        ?string $model = null,
        ?float $processingTime = null,
        ?string $attachmentPath = null,
        ?string $originalRecipient = null,
        ?string $mediaType = null,
        ?array $additionalAttachmentPaths = null,
        ?string $locale = null,
        ?int $ownerId = null,
        bool $disclose = true,
    ): void {
        $fallbackAddress = $_ENV['SMART_EMAIL_ADDRESS'] ?? $this->smartEmails->getBaseAddress();
        $smartAddress = ($originalRecipient && $this->smartEmails->isValidSmartAddress($originalRecipient))
            ? $originalRecipient
            : $fallbackAddress;
        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? $this->smartEmails->getBaseAddress();
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan AI';
        $replyToEmail = $smartAddress;

        $formatter = new MarkdownEmailFormatter();
        $composed = ($this->emailBodies ?? new AiResponseEmailBody())->compose(
            $bodyText,
            $provider,
            $model,
            $processingTime,
            'image' === $mediaType && is_string($attachmentPath) && file_exists($attachmentPath),
            $this->imageAlt($locale),
            $locale,
            $fromName,
            $ownerId,
            $originalRecipient,
            $disclose,
        );
        $htmlBody = $composed['html'];
        $textBody = $composed['text'];
        $hasInlineImage = $composed['inline'];

        $email = (new Email())
            ->from(sprintf('%s <%s>', $fromName, $fromEmail))
            ->replyTo($replyToEmail)
            ->to($to)
            ->subject('Re: '.$subject)
            ->text($textBody)
            ->html($formatter->wrapDocument($htmlBody));

        // Add In-Reply-To header for email threading
        if ($inReplyTo) {
            $email->getHeaders()->addTextHeader('In-Reply-To', $inReplyTo);
            $email->getHeaders()->addTextHeader('References', $inReplyTo);
        }

        if ($attachmentPath && file_exists($attachmentPath)) {
            if ($hasInlineImage) {
                $email->embedFromPath($attachmentPath, 'generated-image');
            } else {
                $email->attachFromPath($attachmentPath);
            }
        }

        // Multi-task routing (Sprint 5): attach any additional output files
        // beyond the primary one. Single-file turns pass null here, so behaviour
        // is unchanged.
        foreach ($additionalAttachmentPaths ?? [] as $extraPath) {
            if (is_string($extraPath) && '' !== $extraPath && file_exists($extraPath)) {
                $email->attachFromPath($extraPath);
            }
        }

        try {
            $this->sendWithRetry($email);
            $this->logger->info('AI response email sent', [
                'to' => $to,
                'subject' => $subject,
                'provider' => $provider,
                'model' => $model,
                'has_attachment' => (bool) $attachmentPath,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to send AI response email', [
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Send a multi-task ("email_me" DAG node) result email to the account owner.
     *
     * Mirrors {@see sendAiResponseEmail()}: markdown body → HTML via Parsedown,
     * the FIRST image attachment is embedded inline (CID) for broad client
     * compatibility, every other file is attached as a regular MIME part.
     *
     * @param string                                                            $to          Recipient (account owner) address
     * @param string                                                            $subject     Localized subject (caller resolves the locale)
     * @param string                                                            $markdown    Result text in markdown
     * @param list<array{path: string, type?: string|null, name?: string|null}> $attachments Absolute file paths (+ optional media kind and the name the person knows)
     * @param array<string, string>                                             $literals    Text by its placeholder in $markdown, shown as it stands: nothing in it becomes formatting or a link
     */
    public function sendTaskResultEmail(string $to, string $subject, string $markdown, array $attachments = [], ?string $locale = null, ?string $replyTo = null, array $literals = []): void
    {
        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? 'noreply@synaplan.com';
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan';

        $formatter = new MarkdownEmailFormatter();
        $htmlBody = $formatter->toFragment($markdown, $literals);

        // Split attachments: first image becomes the inline (CID) hero image.
        $inlineImagePath = null;
        $regularPaths = [];
        foreach ($attachments as $attachment) {
            $path = $attachment['path'];
            if ('' === $path || !file_exists($path)) {
                continue;
            }
            if (null === $inlineImagePath && $this->isImageAttachment($path, $attachment['type'] ?? null)) {
                $inlineImagePath = $path;
            } else {
                $regularPaths[] = ['path' => $path, 'name' => self::attachmentName($attachment['name'] ?? null)];
            }
        }

        if (null !== $inlineImagePath) {
            $imageAlt = htmlspecialchars(
                $this->imageAlt($locale),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8',
            );
            $htmlBody .= '<br><br><img src="cid:generated-image" alt="'.$imageAlt.'" style="max-width: 100%; border-radius: 8px;">';
        }

        $htmlBody .= '<br><br><div style="font-size: 11px; color: #888888; margin-top: 20px; padding-top: 15px; border-top: 1px solid #e0e0e0;">'
            .'<a href="https://www.synaplan.com/" style="color: #888888;">www.synaplan.com</a></div>';

        $email = (new Email())
            ->from(sprintf('%s <%s>', $fromName, $fromEmail))
            ->to($to)
            ->subject($subject)
            ->text(strtr($markdown, $literals))
            ->html($formatter->wrapDocument($htmlBody));
        if (null !== $replyTo) {
            $email->replyTo($replyTo);
        }

        if (null !== $inlineImagePath) {
            $email->embedFromPath($inlineImagePath, 'generated-image');
        }
        foreach ($regularPaths as $attachment) {
            // The name the person knows the file by, not the stored one with its token.
            $email->attachFromPath($attachment['path'], $attachment['name']);
        }

        try {
            $this->sendWithRetry($email);
            $this->logger->info('Task result email sent', [
                'to' => $to,
                'attachment_count' => count($attachments),
                'has_inline_image' => null !== $inlineImagePath,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to send task result email', [
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /** A shown file name as a mail attachment name: no path, no line break, never empty. */
    private static function attachmentName(mixed $name): ?string
    {
        if (!\is_string($name)) {
            return null;
        }
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', basename(str_replace('\\', '/', $name))));

        return '' === $name ? null : mb_substr($name, 0, 180);
    }

    /**
     * A moderation decision, to a reporter or to the owner of reported content.
     * Replies reach the operator inbox: that is where a person contests a decision.
     */
    public function sendModerationNotice(string $to, string $subject, string $markdown, string $locale): void
    {
        $this->sendTaskResultEmail($to, $subject, $markdown, [], $locale, $this->operatorInbox());
    }

    /**
     * One line above an "Email to me" result, in the account language.
     * Approval, expiry and digest mail stay unmarked: those are not an agent result.
     */
    public function withAutomaticAgentNotice(string $markdown, ?string $locale): string
    {
        $notice = $this->translator->trans(
            'email.task_result.automatic_notice',
            [],
            'emails',
            (null !== $locale && '' !== trim($locale)) ? $locale : 'en',
        );

        return $notice."\n\n".$markdown;
    }

    /**
     * Which action is waiting, and where to decide, in the account language.
     * The request body is never included.
     */
    public function sendApprovalRequestEmail(string $to, string $actionName, string $inboxUrl, string $locale): void
    {
        $this->sendTaskResultEmail(
            $to,
            $this->translator->trans('email.approval_request.subject', [], 'emails', $locale),
            $this->translator->trans(
                'email.approval_request.body',
                ['%tool%' => $actionName, '%url%' => $inboxUrl],
                'emails',
                $locale
            ),
        );
    }

    /**
     * Workspace expiry warning, sent once when the workspace flips to
     * `expiring`. Best-effort like all reaper mail — failures are logged by
     * the caller, never retried into a spam loop.
     */
    public function sendWorkspaceExpiryEmail(string $to, string $locale, int $daysLeft, string $workspaceUrl): void
    {
        $this->sendTaskResultEmail(
            $to,
            $this->translator->trans('email.workspace_expiry.subject', [], 'emails', $locale),
            $this->translator->trans(
                'email.workspace_expiry.body',
                ['%days%' => $daysLeft, '%url%' => $workspaceUrl],
                'emails',
                $locale
            ),
        );
    }

    /**
     * @param list<string> $actions what each waiting approval does, in the account language
     */
    public function sendApprovalDigestEmail(string $to, array $actions, int $count, string $locale): void
    {
        $frontendUrl = $_ENV['FRONTEND_URL'] ?? $_ENV['APP_URL'] ?? 'http://localhost:5173';
        $literals = [];
        foreach (array_slice($actions, 0, 20) as $number => $action) {
            $literals['%action'.$number.'%'] = $action;
        }
        $this->sendTaskResultEmail(
            $to,
            $this->translator->trans('email.approval_digest.subject', ['%count%' => $count], 'emails', $locale),
            $this->translator->trans(
                'email.approval_digest.body',
                ['%list%' => '- '.implode("\n- ", array_keys($literals)), '%url%' => $frontendUrl.'/channels/approvals'],
                'emails',
                $locale
            ),
            literals: $literals,
        );
    }

    /**
     * Whether an attachment should be treated as an embeddable image — by
     * descriptor type first, file extension as fallback.
     */
    private function isImageAttachment(string $path, ?string $type): bool
    {
        if (is_string($type) && 'image' === strtolower($type)) {
            return true;
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'gif', 'webp'], true);
    }

    /**
     * A configured address, or null when the variable is unset or blank.
     */
    private function configuredAddress(string $key): ?string
    {
        $address = trim((string) ($_ENV[$key] ?? ''));

        return '' !== $address ? $address : null;
    }

    /**
     * The operator inbox for incident and abuse alerts.
     *
     * `??` is not enough for this chain: `.env.example` ships APP_ADMIN_EMAIL
     * blank, so every deployment that copied it has the key set to an empty
     * string, which `??` happily returns instead of falling through. Building
     * an Email for that empty recipient then throws, and the report controller
     * turns the exception into a 400 — so the abuse report Apple requires
     * (Guideline 1.2) failed in the user's face.
     */
    private function operatorInbox(?string $default = null): ?string
    {
        return $this->configuredAddress('APP_ADMIN_EMAIL')
            ?? $this->configuredAddress('APP_SENDER_EMAIL')
            ?? $default;
    }

    /**
     * Send a warning email when the embedding fallback provider activates.
     */
    public function sendEmbeddingFallbackWarning(string $primaryProvider, string $fallbackProvider, string $errorMessage): void
    {
        $adminEmail = $this->operatorInbox();
        if (null === $adminEmail) {
            $this->logger->debug('No admin email configured, skipping fallback warning');

            return;
        }

        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? 'noreply@synaplan.com';
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan';
        $timestamp = (new \DateTimeImmutable())->format('Y-m-d H:i:s T');

        $html = <<<HTML
            <div style="font-family: -apple-system, sans-serif; max-width: 600px; margin: 0 auto;">
                <div style="background: #c62828; color: #fff; padding: 12px 16px; border-radius: 6px; margin-bottom: 16px;">
                    <strong style="font-size: 18px;">🚨 INCIDENT — Embedding Fallback Activated</strong>
                </div>
                <p>The primary embedding provider <strong>{$primaryProvider}</strong> failed.
                   Requests are now routed to the fallback provider <strong>{$fallbackProvider}</strong>.</p>
                <p><strong>Action required:</strong> verify the primary provider's health and capacity.
                   Every embedding request hitting the fallback consumes paid quota.</p>
                <table style="width: 100%; border-collapse: collapse; margin: 16px 0;">
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Primary (DOWN)</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$primaryProvider}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Fallback (active)</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$fallbackProvider}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Error</td>
                        <td style="padding: 8px; border: 1px solid #ddd; color: #c62828; font-family: monospace;">{$errorMessage}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Time</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$timestamp}</td></tr>
                </table>
                <p style="color: #666; font-size: 13px;">Throttled to one alert per hour per provider pair.
                   Discord channel was notified with @everyone in parallel.</p>
            </div>
            HTML;

        $email = (new Email())
            ->from(sprintf('%s <%s>', $fromName, $fromEmail))
            ->to($adminEmail)
            // Subject prefix is intentionally [INCIDENT] so inbox rules
            // / pagers can match on it without parsing the body.
            ->subject('[INCIDENT][Synaplan] Embedding Fallback Activated — '.$primaryProvider.' → '.$fallbackProvider)
            ->priority(Email::PRIORITY_HIGH)
            ->html($html);

        try {
            $this->sendWithRetry($email);
            $this->logger->info('Embedding fallback warning email sent', ['to' => $adminEmail]);
        } catch (\Exception $e) {
            $this->logger->warning('Failed to send embedding fallback warning email', [
                'to' => $adminEmail,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Report AI models that stopped working, or that started working again.
     *
     * One email per provider, never one per model: a revoked key takes out
     * every model behind it at once, and forty separate emails about the same
     * key is how an alert channel gets muted. Throttling lives in
     * {@see \App\AI\Health\ModelHealthAlerter}, alongside the Discord path.
     */
    public function sendModelHealthAlert(ModelHealthAlert $alert, bool $resolved = false): void
    {
        $paragraph = static fn (string $text): string => '' === $text ? '' : '<p>'.htmlspecialchars($text, ENT_QUOTES).'</p>';
        $adminEmail = $this->operatorInbox();
        if (null === $adminEmail) {
            $this->logger->debug('No admin email configured, skipping model health alert');

            return;
        }

        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? 'noreply@synaplan.com';
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan';
        $timestamp = (new \DateTimeImmutable())->format('Y-m-d H:i:s T');

        $provider = htmlspecialchars($alert->name(), ENT_QUOTES);
        $models = htmlspecialchars($alert->previewNames(), ENT_QUOTES);
        $reason = htmlspecialchars($alert->reason, ENT_QUOTES);
        $count = $alert->modelCount();

        if ($resolved) {
            $banner = '#2e7d32';
            $title = '✅ RESOLVED — AI models available again';
            $lead = $count > 0
                ? "<p><strong>{$count}</strong> model(s) from <strong>{$provider}</strong> are working again. No action needed.</p>"
                : "<p>The reported models from <strong>{$provider}</strong> are working again. No action needed.</p>";
            $action = $paragraph($alert->relapseNotice());
            $subject = '[RESOLVED][Synaplan] '.$alert->name().' models available again';
        } else {
            $banner = '#c62828';
            $title = '🚨 INCIDENT — AI models unavailable';
            $lead = "<p><strong>{$count}</strong> model(s) from <strong>{$provider}</strong> are currently not usable.</p>";
            $action = '<p><strong>Action required:</strong> '.htmlspecialchars($alert->actionRequired(), ENT_QUOTES).'</p>'
                .$paragraph($alert->quietPeriodNotice());
            $subject = '[INCIDENT][Synaplan] '.$alert->headline();
        }

        $html = <<<HTML
            <div style="font-family: -apple-system, sans-serif; max-width: 600px; margin: 0 auto;">
                <div style="background: {$banner}; color: #fff; padding: 12px 16px; border-radius: 6px; margin-bottom: 16px;">
                    <strong style="font-size: 18px;">{$title}</strong>
                </div>
                {$lead}
                {$action}
                <table style="width: 100%; border-collapse: collapse; margin: 16px 0;">
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Provider</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$provider}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Models</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$models}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Reason</td>
                        <td style="padding: 8px; border: 1px solid #ddd; font-family: monospace;">{$reason}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Time</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$timestamp}</td></tr>
                </table>
                <p style="color: #666; font-size: 13px;">Full status per model: Admin → AI infrastructure → Model health.</p>
            </div>
            HTML;

        try {
            $email = (new Email())
                ->from(sprintf('%s <%s>', $fromName, $fromEmail))
                ->to($adminEmail)
                // Prefix stays machine-matchable so inbox rules and pagers can
                // route on it without parsing the body.
                ->subject($subject)
                ->priority($resolved ? Email::PRIORITY_NORMAL : Email::PRIORITY_HIGH)
                ->html($html);

            $this->sendWithRetry($email);
            $this->logger->info('Model health alert email sent', [
                'to' => $adminEmail,
                'provider' => $alert->provider,
                'resolved' => $resolved,
            ]);
        } catch (\Exception $e) {
            $this->logger->warning('Failed to send model health alert email', [
                'to' => $adminEmail,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notify the operator inbox about a new content report (Apple Guideline 1.2).
     *
     * Sent to APP_ADMIN_EMAIL, falling back to the sender address and finally the
     * fixed abuse contact so a report is never silently dropped. Best-effort: an
     * unusable address or a transport failure is logged, never surfaced to the
     * reporting user — the report itself is already stored.
     *
     * @param array{id:int,kind:string,contentType:string,contentId:int,reason:string,details:?string,reporterId:int,reporterEmail:?string,reportedUserId:?int,reportedUserEmail:?string,created:string} $report
     */
    public function sendModerationReportEmail(array $report): void
    {
        $adminEmail = $this->operatorInbox('team@synaplan.com');
        $fromEmail = $this->configuredAddress('APP_SENDER_EMAIL') ?? 'noreply@synaplan.com';
        $fromName = $_ENV['APP_SENDER_NAME'] ?? 'Synaplan';

        $reason = htmlspecialchars($report['reason'], ENT_QUOTES);
        $details = null !== $report['details'] && '' !== $report['details']
            ? nl2br(htmlspecialchars($report['details'], ENT_QUOTES))
            : '<em>(none)</em>';
        $reporter = htmlspecialchars(($report['reporterEmail'] ?? '').' ('.(0 === $report['reporterId'] ? 'visitor without an account' : '#'.$report['reporterId']).')', ENT_QUOTES);
        $kind = 'ai_output' === $report['kind'] ? 'AI answer in the reporter\'s own chat (feedback)' : 'Content someone shared';
        $reportedUser = null !== $report['reportedUserId']
            ? htmlspecialchars(($report['reportedUserEmail'] ?? '').' (#'.$report['reportedUserId'].')', ENT_QUOTES)
            : '<em>(unresolved)</em>';
        $contentType = htmlspecialchars($report['contentType'], ENT_QUOTES);
        $contentId = (int) $report['contentId'];
        $created = htmlspecialchars($report['created'], ENT_QUOTES);

        $html = <<<HTML
            <div style="font-family: -apple-system, sans-serif; max-width: 600px; margin: 0 auto;">
                <div style="background: #c62828; color: #fff; padding: 12px 16px; border-radius: 6px; margin-bottom: 16px;">
                    <strong style="font-size: 18px;">Content report #{$report['id']}</strong>
                </div>
                <p>Someone reported potentially objectionable content. Review it in the admin moderation
                   panel within 24 hours (child sexual abuse material at once), where the reported text is kept.</p>
                <table style="width: 100%; border-collapse: collapse; margin: 16px 0;">
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Kind</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$kind}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Reason</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$reason}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Content</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$contentType} #{$contentId}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Reported user</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$reportedUser}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Reporter</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$reporter}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Details</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$details}</td></tr>
                    <tr><td style="padding: 8px; border: 1px solid #ddd; font-weight: bold;">Time</td>
                        <td style="padding: 8px; border: 1px solid #ddd;">{$created}</td></tr>
                </table>
            </div>
            HTML;

        // Building the Email is inside the guard on purpose: a typo in the
        // configured address makes ->to() throw an InvalidArgumentException,
        // which the report controller would hand the user as a 400.
        try {
            $email = (new Email())
                ->from(sprintf('%s <%s>', $fromName, $fromEmail))
                ->to($adminEmail)
                ->subject(('csae' === $report['reason'] ? '[URGENT]' : '').'[MODERATION][Synaplan] Content report #'.$report['id'].' — '.$report['reason'])
                ->priority(Email::PRIORITY_HIGH)
                ->html($html);

            $this->sendWithRetry($email);
            $this->logger->info('Moderation report email sent', ['to' => $adminEmail, 'report_id' => $report['id']]);
        } catch (\Exception $e) {
            $this->logger->warning('Failed to send moderation report email', [
                'to' => $adminEmail,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Render email template with locale support
     * Translates all strings before passing to template.
     */
    private function renderTemplate(string $template, array $context, string $locale): string
    {
        // Pre-translate all email strings based on template type
        $translations = [];

        if (str_contains($template, 'verification')) {
            $translations = [
                'title' => $this->translator->trans('email.verification.title', [], 'emails', $locale),
                'intro' => $this->translator->trans('email.verification.intro', [], 'emails', $locale),
                'instruction' => $this->translator->trans('email.verification.instruction', [], 'emails', $locale),
                'button' => $this->translator->trans('email.verification.button', [], 'emails', $locale),
                'or_copy' => $this->translator->trans('email.verification.or_copy', [], 'emails', $locale),
                'expiry' => $this->translator->trans('email.verification.expiry', [], 'emails', $locale),
                'footer_notice' => $this->translator->trans('email.verification.footer_notice', [], 'emails', $locale),
            ];
        } elseif (str_contains($template, 'password-reset')) {
            $translations = [
                'title' => $this->translator->trans('email.password_reset.title', [], 'emails', $locale),
                'intro' => $this->translator->trans('email.password_reset.intro', [], 'emails', $locale),
                'instruction' => $this->translator->trans('email.password_reset.instruction', [], 'emails', $locale),
                'button' => $this->translator->trans('email.password_reset.button', [], 'emails', $locale),
                'or_copy' => $this->translator->trans('email.password_reset.or_copy', [], 'emails', $locale),
                'security_notice_title' => $this->translator->trans('email.password_reset.security_notice.title', [], 'emails', $locale),
                'security_notice_text' => $this->translator->trans('email.password_reset.security_notice.text', [], 'emails', $locale),
                'footer_support' => $this->translator->trans('email.footer.support', [], 'emails', $locale),
            ];
        } elseif (str_contains($template, 'welcome')) {
            $translations = [
                'title' => $this->translator->trans('email.welcome.title', [], 'emails', $locale),
                'greeting' => $this->translator->trans('email.welcome.greeting', ['%name%' => $context['name'] ?? ''], 'emails', $locale),
                'intro' => $this->translator->trans('email.welcome.intro', [], 'emails', $locale),
                'features_intro' => $this->translator->trans('email.welcome.features_intro', [], 'emails', $locale),
                'feature_1' => $this->translator->trans('email.welcome.feature_1', [], 'emails', $locale),
                'feature_2' => $this->translator->trans('email.welcome.feature_2', [], 'emails', $locale),
                'feature_3' => $this->translator->trans('email.welcome.feature_3', [], 'emails', $locale),
                'feature_4' => $this->translator->trans('email.welcome.feature_4', [], 'emails', $locale),
                'button' => $this->translator->trans('email.welcome.button', [], 'emails', $locale),
                'footer_help' => $this->translator->trans('email.footer.help', [], 'emails', $locale),
            ];
        }

        // Add common footer translations
        $translations['footer_company'] = $this->translator->trans('email.footer.company', [], 'emails', $locale);
        $translations['footer_rights'] = $this->translator->trans('email.footer.rights', [], 'emails', $locale);

        // Merge translations into context
        return $this->twig->render($template, array_merge($context, ['t' => $translations]));
    }
}
