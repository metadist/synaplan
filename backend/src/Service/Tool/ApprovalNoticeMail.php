<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\User;
use App\Service\Email\InternalEmailService;
use App\Service\Email\MailerConfig;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The mail that tells an account at once that an action waits for its
 * approval, when the account chose instant notices.
 *
 * It names the action as the approval card does, never by the tool's
 * internal name (`skill:email_me`, `mcp:17:search`).
 */
final readonly class ApprovalNoticeMail
{
    /** Names of the built-in actions, by the tool's internal name. */
    private const ACTION_KEY = 'email.approval_request.action.';
    /** The mail is rendered from Markdown, and a title is free text of another person: a name never becomes a link. */
    private const LINK_MARKUP = '~[\[\]<>]|\(?[a-z][a-z0-9+.-]*://[^\s)]*\)?~iu';
    private const MAX_NAME_CHARS = 120;

    public function __construct(
        private ToolsConfig $toolsConfig,
        private InternalEmailService $mail,
        private MailerConfig $mailerConfig,
        private TranslatorInterface $translator,
    ) {
    }

    public function send(User $owner, ToolDescriptor $tool): void
    {
        if (!$this->mailerConfig->isConfigured()
            || ToolsConfig::NOTIFY_INSTANT !== $this->toolsConfig->notifyMode((int) $owner->getId())) {
            return;
        }
        $address = trim($owner->getMail());
        if ('' === $address || str_ends_with(strtolower($address), '@synaplan.local')) {
            return;
        }
        $frontendUrl = $_ENV['FRONTEND_URL'] ?? $_ENV['APP_URL'] ?? 'http://localhost:5173';
        try {
            $this->mail->sendApprovalRequestEmail(
                $address,
                $this->actionName($tool, $owner->getLocale()),
                rtrim($frontendUrl, '/').'/channels/approvals',
                $owner->getLocale(),
            );
        } catch (\Throwable) {
            // Mail is best-effort; the inbox row already exists.
        }
    }

    /**
     * What a person calls the action, or an empty string when nothing but the
     * internal name is known. A built-in action has its name in the mail
     * catalog; every other tool brings its own title.
     */
    private function actionName(ToolDescriptor $tool, string $locale): string
    {
        $key = self::ACTION_KEY.$tool->name;
        $name = $this->translator->trans($key, [], 'emails', $locale);
        if ($key !== $name) {
            return $name;
        }
        // The title of a skill is its capability code, not a name.
        if (ToolSource::Skill === $tool->source || $tool->title === $tool->name) {
            return '';
        }

        $plain = preg_replace(self::LINK_MARKUP, ' ', $tool->title);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $plain)), 0, self::MAX_NAME_CHARS);
    }
}
