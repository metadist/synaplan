<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Chat;
use App\Entity\ContentReport;
use App\Entity\File;
use App\Entity\ModerationBlock;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\Branding\BrandingService;
use App\Service\Email\InternalEmailService;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Tells the people involved what an operator decided about shared content.
 *
 * The reporter learns whether the content was removed. The owner learns that
 * their content was removed from sharing, for which reason, and how to contest
 * it (by replying), and later when a block is lifted. Neither learns who the
 * other is. Mail is best-effort: a failure is logged and the decision stands.
 */
final readonly class ModerationNotifier
{
    private const DOMAIN = 'emails';
    private const ITEM_CHARS = 80;

    public function __construct(
        private InternalEmailService $mail,
        private TranslatorInterface $translator,
        private UserRepository $users,
        private ChatRepository $chats,
        private FileRepository $files,
        private BrandingService $branding,
        private LoggerInterface $logger,
    ) {
    }

    /** @return bool whether a mail went out */
    public function notifyReporter(ContentReport $report, bool $removed): bool
    {
        $reporter = ContentReport::ANONYMOUS_REPORTER === $report->getReporterId() ? null : $this->users->find($report->getReporterId());
        $to = $reporter instanceof User ? $reporter->getMail() : $report->getReporterEmail();
        $key = $removed ? 'reporter_removed' : 'reporter_dismissed';

        return $this->send($to, $reporter?->getLocale() ?? 'en', $key, [
            '%id%' => (string) $report->getId(),
            '%reason%' => $this->reason($report->getReason(), $reporter?->getLocale() ?? 'en'),
        ]);
    }

    /** @return bool whether a mail went out */
    public function notifyOwnerRemoved(ContentReport $report, int $ownerId): bool
    {
        $owner = $this->users->find($ownerId);
        if (!$owner instanceof User) {
            return false;
        }
        $locale = $owner->getLocale();
        $note = trim((string) $report->getDecisionNote());

        return $this->send($owner->getMail(), $locale, 'owner_removed', [
            '%item%' => $this->item($this->contentTypeOf($report), $this->contentIdOf($report), $locale),
            '%reason%' => $this->reason($report->getReason(), $locale),
            '%note%' => '' === $note ? $this->translator->trans('email.moderation.no_note', [], self::DOMAIN, $locale) : $note,
        ]);
    }

    /** @return bool whether a mail went out */
    public function notifyOwnerRestored(ModerationBlock $block): bool
    {
        $owner = $this->users->find($block->getOwnerId());
        if (!$owner instanceof User) {
            return false;
        }
        $locale = $owner->getLocale();

        return $this->send($owner->getMail(), $locale, 'owner_restored', [
            '%item%' => $this->item($block->getContentType(), $block->getContentId(), $locale),
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    private function send(?string $to, string $locale, string $key, array $params): bool
    {
        if (null === $to || false === filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $params['%brand%'] = $this->branding->getBranding()['name'];
        try {
            $this->mail->sendModerationNotice(
                $to,
                $this->translator->trans('email.moderation.'.$key.'.subject', $params, self::DOMAIN, $locale),
                $this->translator->trans('email.moderation.'.$key.'.body', $params, self::DOMAIN, $locale),
                $locale,
            );

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Moderation notice not sent', ['notice' => $key, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function reason(string $reason, string $locale): string
    {
        $key = 'email.moderation.reasons.'.$reason;
        $label = $this->translator->trans($key, [], self::DOMAIN, $locale);

        return $label === $key ? $reason : $label;
    }

    /** The chat or file in words, with its name cleaned of markdown so it cannot shape the mail. */
    private function item(string $contentType, int $contentId, string $locale): string
    {
        $name = null;
        $type = 'chat';
        if (ModerationBlock::CONTENT_TYPE_FILE === $contentType) {
            $file = $this->files->find($contentId);
            $name = $file instanceof File ? $file->getFileName() : null;
            $type = 'file';
        } else {
            $chat = $this->chats->find($contentId);
            $name = $chat instanceof Chat ? $chat->getTitle() : null;
        }
        $clean = trim((string) preg_replace('/[\[\]()<>*_`#|\\\\!~]+|\s+/u', ' ', (string) $name));
        $clean = trim((string) preg_replace('/ {2,}/', ' ', $clean));
        if (mb_strlen($clean) > self::ITEM_CHARS) {
            $clean = mb_substr($clean, 0, self::ITEM_CHARS).'…';
        }

        return '' === $clean
            ? $this->translator->trans('email.moderation.item.'.$type.'_untitled', [], self::DOMAIN, $locale)
            : $this->translator->trans('email.moderation.item.'.$type, ['%name%' => $clean], self::DOMAIN, $locale);
    }

    private function contentTypeOf(ContentReport $report): string
    {
        return ContentReport::CONTENT_TYPE_FILE === $report->getContentType() ? ModerationBlock::CONTENT_TYPE_FILE : ModerationBlock::CONTENT_TYPE_CHAT;
    }

    private function contentIdOf(ContentReport $report): int
    {
        return ContentReport::CONTENT_TYPE_FILE === $report->getContentType() ? $report->getContentId() : (int) $report->getChatId();
    }
}
