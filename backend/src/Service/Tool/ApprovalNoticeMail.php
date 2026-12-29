<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\User;
use App\Service\Email\InternalEmailService;
use App\Service\Email\MailerConfig;

/**
 * The mail that tells an account at once that an action waits for its
 * approval, when the account chose instant notices.
 */
final readonly class ApprovalNoticeMail
{
    public function __construct(
        private ToolsConfig $toolsConfig,
        private InternalEmailService $mail,
        private MailerConfig $mailerConfig,
        private ApprovalActionName $actionName,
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
                $this->actionName->of($tool, $owner->getLocale()),
                rtrim($frontendUrl, '/').'/channels/approvals',
                $owner->getLocale(),
            );
        } catch (\Throwable) {
            // Mail is best-effort; the inbox row already exists.
        }
    }
}
