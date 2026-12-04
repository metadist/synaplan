<?php

declare(strict_types=1);

namespace App\Service\Voice;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;

/**
 * What a message typed into a live call brings along from the composer: its
 * files, the passage it quotes and the knowledge folder to search. All of it
 * comes from the person's browser through the sidecar, so each part is
 * checked against the caller here, the way a typed chat turn checks it.
 */
final readonly class VoiceLiveTypedTurn
{
    public function __construct(
        private VoiceLiveAttachments $attachments,
        private ?MessageRepository $messages = null,
        private ?ChatRepository $chats = null,
    ) {
    }

    /**
     * Attaches the files, keeps the quote on the row and returns the options
     * the answer is made with. A spoken question brings nothing along.
     *
     * @return array<string, mixed>
     */
    public function prepare(Message $message, VoiceSession $session, User $user, VoiceLiveQuestion $question): array
    {
        if (!$question->typed) {
            return [];
        }

        $stored = null !== $message->getId();
        $this->attachments->attach($message, $user, $question->fileIds, !$stored);

        $options = [];
        if (null !== $question->quotedText) {
            $source = $this->provenQuoteSource($session, $user, $question->quotedMessageId);
            $options['quoted_text'] = $question->quotedText;
            $message->setMeta('quoted_text', $question->quotedText);
            if (null !== $source) {
                $options['quoted_message_id'] = $source;
                $message->setMeta('quoted_message_id', (string) $source);
            }
            if ($stored) {
                $this->messages?->flush();
            }
        }

        if (null !== $question->ragGroupKey && !$this->inProject($session)) {
            $options['rag_group_key'] = $question->ragGroupKey;
        }

        return $options;
    }

    /**
     * The quoted message counts only when it is the caller's and in the chat
     * of this call; otherwise just the quoted text is used.
     */
    private function provenQuoteSource(VoiceSession $session, User $user, ?int $messageId): ?int
    {
        if (null === $messageId || null === $session->getChatId()) {
            return null;
        }
        $source = $this->messages?->find($messageId);

        return $source instanceof Message
            && $source->getUserId() === $user->getId()
            && $source->getChatId() === $session->getChatId()
            ? $messageId
            : null;
    }

    /** A chat in a project searches the project's folder; the composer cannot move it. */
    private function inProject(VoiceSession $session): bool
    {
        if (null === $session->getChatId()) {
            return false;
        }
        $chat = $this->chats?->find($session->getChatId());

        return $chat instanceof Chat && null !== $chat->getProjectId();
    }
}
