<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Chat;
use App\Entity\ContentReport;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\File\FilePublicLinks;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;

/**
 * Turns "this person reports message 42" into a {@see ReportTarget}.
 *
 * The reporter has to see the content: their own chat, a chat shared with
 * them, or a chat or file published by link. Anything else answers like a
 * missing item, so a report cannot probe whether private content exists.
 * A file is reportable while it has a public link: that link is what an
 * operator can take away. A file someone sees inside a shared chat is
 * reported with that chat.
 *
 * In the reporter's own chat there is nobody else to report: the report is
 * feedback on an AI answer ({@see ContentReport::KIND_AI_OUTPUT}) and names
 * no owner. Content someone else shared is {@see ContentReport::KIND_SHARED_CONTENT}
 * and names its owner, whom the operator may act against.
 */
final readonly class ReportTargetResolver
{
    public function __construct(
        private MessageRepository $messages,
        private ChatRepository $chats,
        private FileRepository $files,
        private AccessGate $accessGate,
        private FilePublicLinks $publicLinks,
        private ReportSnapshot $snapshots,
    ) {
    }

    /**
     * @throws ContentNotReportableException
     * @throws \InvalidArgumentException     for an unknown content type
     */
    public function resolve(User $reporter, string $contentType, int $contentId): ReportTarget
    {
        return match ($contentType) {
            ContentReport::CONTENT_TYPE_MESSAGE => $this->message($reporter, $contentId),
            ContentReport::CONTENT_TYPE_FILE => $this->file($reporter, $contentId),
            default => throw new \InvalidArgumentException('Invalid content type: '.$contentType),
        };
    }

    /**
     * A chat published by link, reported from its public page. Anyone with
     * the link can report it, with or without an account.
     *
     * @param int|null $messageId a message of that chat, or null for the chat as a whole
     *
     * @throws ContentNotReportableException
     */
    public function resolvePublicChat(string $token, ?int $messageId): ReportTarget
    {
        $chat = '' === $token ? null : $this->chats->findPublicByShareToken($token);
        if (!$chat instanceof Chat) {
            throw new ContentNotReportableException();
        }
        $message = null;
        if (null !== $messageId) {
            $message = $this->messages->find($messageId);
            if (!$message instanceof Message || $message->getChatId() !== $chat->getId()) {
                throw new ContentNotReportableException();
            }
        }

        return new ReportTarget(
            ContentReport::KIND_SHARED_CONTENT,
            null === $message ? ContentReport::CONTENT_TYPE_CHAT : ContentReport::CONTENT_TYPE_MESSAGE,
            null === $message ? (int) $chat->getId() : (int) $message->getId(),
            (int) $chat->getId(),
            $message?->authorId() ?? $chat->getUserId(),
            $this->snapshots->ofChat($chat, $message),
        );
    }

    private function message(User $reporter, int $messageId): ReportTarget
    {
        $message = $this->messages->find($messageId);
        $chatId = $message instanceof Message ? $message->getChatId() : null;
        $chat = null !== $chatId ? $this->chats->find($chatId) : null;
        if (!$message instanceof Message || !$chat instanceof Chat) {
            throw new ContentNotReportableException();
        }

        $reads = $chat->getUserId() === $reporter->getId() || $chat->isPublic()
            || $this->accessGate->decide($reporter, ConversationKind::KEY, (string) $chat->getId(), Permission::Read);
        if (!$reads) {
            throw new ContentNotReportableException();
        }

        // Several people can write in one chat: a message is its writer's, an answer also of who asked.
        $writer = $message->authorId() ?? $chat->getUserId();
        if (\in_array($reporter->getId(), [$writer, $message->replyTo()], true)) {
            return new ReportTarget(
                ContentReport::KIND_AI_OUTPUT,
                ContentReport::CONTENT_TYPE_MESSAGE,
                $messageId,
                (int) $chat->getId(),
                null,
                $this->snapshots->ofAnswer($message),
            );
        }

        return new ReportTarget(
            ContentReport::KIND_SHARED_CONTENT,
            ContentReport::CONTENT_TYPE_MESSAGE,
            $messageId,
            (int) $chat->getId(),
            $writer,
            $this->snapshots->ofChat($chat, $message),
        );
    }

    private function file(User $reporter, int $fileId): ReportTarget
    {
        $file = $this->files->find($fileId);
        if (!$file instanceof File || $file->getUserId() <= 0 || $file->getUserId() === $reporter->getId()) {
            throw new ContentNotReportableException();
        }
        $link = $this->publicLinks->current($file);
        if (null === $link || $link->isExpired(time())) {
            throw new ContentNotReportableException();
        }

        return new ReportTarget(
            ContentReport::KIND_SHARED_CONTENT,
            ContentReport::CONTENT_TYPE_FILE,
            $fileId,
            null,
            $file->getUserId(),
            $this->snapshots->ofFile($file),
        );
    }
}
