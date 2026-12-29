<?php

declare(strict_types=1);

namespace App\Service\Widget\Turn;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\ChatRepository;
use App\Service\Chat\ConversationSummaryRefreshDispatcher;
use App\Service\Media\GeneratedFileMetadataNormalizer;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\Message\AiResponseSanitizer;
use App\Service\RateLimitService;
use App\Service\Usage\FacadeMeteredChat;
use App\Service\Widget\WidgetRealtimeBroadcaster;
use App\Service\Widget\WidgetSessionService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps a finished widget answer. The visitor's message takes the turn's
 * topic and language; the answer is stored with its knowledge sources and
 * generated media (attached, so the widget's history shows the player after
 * a reload); the session's preview follows it without the scratchpad, the
 * dashboard hears it live, and the chat summary, the session title and the
 * owner's usage are brought up to date.
 */
final readonly class WidgetAnswerStore
{
    private const TOPIC_COLUMN_LENGTH = 64;

    public function __construct(
        private WidgetSessionService $sessions,
        private WidgetRealtimeBroadcaster $broadcaster,
        private GeneratedFileMetadataNormalizer $generatedFiles,
        private GeneratedFileRegistrar $fileRegistrar,
        private ConversationSummaryRefreshDispatcher $summaries,
        private RateLimitService $rateLimits,
        private EntityManagerInterface $em,
        private ChatRepository $chats,
    ) {
    }

    /**
     * The knowledge sources the answer cites, or null when it cites none.
     *
     * @param array<string, mixed> $metadata the processor's response metadata
     *
     * @return array<mixed>|null
     */
    public static function ragSources(array $metadata): ?array
    {
        $sources = $metadata['rag_sources'] ?? null;

        return is_array($sources) && [] !== $sources ? $sources : null;
    }

    /**
     * @param array<string, mixed> $result the processor's result
     */
    public function store(WidgetTurn $turn, StoredVisitorMessage $stored, string $answer, array $result): void
    {
        $metadata = $result['response']['metadata'] ?? [];
        if ($this->testWasClosed($turn, $stored)) {
            $this->keepGeneratedFile($turn, $metadata, null);
            $this->recordUsage($turn, $stored, $answer, $metadata);

            return;
        }

        $classification = $result['classification'] ?? [];
        $topic = mb_substr((string) ($classification['topic'] ?? 'WIDGET'), 0, self::TOPIC_COLUMN_LENGTH);
        // `auto` only steers the prompt; the column holds a language code.
        $language = (string) ($classification['language'] ?? 'en');
        $language = 'auto' === $language ? 'en' : $language;

        $outgoing = $this->completed($turn, $stored, $answer, $metadata, $topic, $language);
        if (null === $outgoing) {
            // The chat, or the question in it, was deleted while the answer was written. Nothing is left that could hold it.
            $this->keepGeneratedFile($turn, $metadata, null);
            $this->recordUsage($turn, $stored, $answer, $metadata);

            return;
        }

        $session = $this->sessions->getOrCreateSession($turn->widget->getWidgetId(), $turn->session->getSessionId());
        $session->setLastMessage(time());
        $visibleAnswer = AiResponseSanitizer::stripForDisplay($answer);
        $session->setLastMessagePreview($visibleAnswer);
        $this->em->flush();

        $this->broadcaster->publishSessionEvent($turn->widget->getWidgetId(), $turn->session->getSessionId(), 'message', [
            'direction' => 'OUT',
            'text' => $visibleAnswer,
            'messageId' => $outgoing->getId(),
            'timestamp' => $outgoing->getUnixTimestamp(),
            'sender' => 'ai',
        ]);

        if (null !== $stored->chat->getId()) {
            $this->summaries->dispatch((int) $stored->chat->getId(), (int) $turn->owner->getId());
        }
        $this->sessions->generateTitleIfNeeded($session, $turn->owner->getId());

        $this->recordUsage($turn, $stored, $answer, $metadata);
    }

    /**
     * The visitor's message is complete and its answer is stored, both or
     * neither. A worker that stops in between leaves the message as it was,
     * still waiting, so the reaper finds it later and takes it off the
     * count. A message the reaper failed in the meantime stays failed; the
     * answer is kept all the same.
     *
     * Only those two rows are in the transaction. A generated file is
     * registered after it: the registrar gives a file its name under a lock
     * and queues its preview, and both need the file row committed before
     * they let go.
     *
     * The chat's row is held first, then the messages are written. Closing a
     * widget test deletes the chat in that order too
     * ({@see \App\Service\Widget\WidgetTestSessionCleanup}): taken the other
     * way round here, an answer and the deletion of its chat could each wait
     * for a lock the other holds. An answer that waited for a deletion finds
     * the chat gone and is not stored. Deleting a chat in the chat list
     * removes its messages before the chat: an answer that falls in between
     * finds its question gone, and is not stored either. It would be left
     * without a chat a moment later.
     *
     * @param array<string, mixed> $metadata
     *
     * @return Message|null the stored answer; null when its chat or its question is gone
     */
    private function completed(WidgetTurn $turn, StoredVisitorMessage $stored, string $answer, array $metadata, string $topic, string $language): ?Message
    {
        $connection = $this->em->getConnection();
        $chatId = $stored->chat->getId();
        $outgoing = null;
        $connection->beginTransaction();
        try {
            if ((null === $chatId || $this->chats->lockForWrite($chatId)) && null !== $this->sessions->completeVisitorMessage($stored->message)) {
                $stored->message->setTopic($topic);
                $stored->message->setLanguage($language);
                $outgoing = $this->answerMessage($turn, $stored, $answer, $metadata, $topic, $language);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
        if (null === $outgoing) {
            return null;
        }

        $file = $this->keepGeneratedFile($turn, $metadata, $outgoing->getId());
        if (null !== $file) {
            $outgoing->addFile($file);
            $this->em->flush();
        }

        return $outgoing;
    }

    /**
     * The owner closed the test while the answer was written: its chat is
     * deleted, and the answer must not bring it back. The database is asked,
     * the loaded chat does not know.
     */
    private function testWasClosed(WidgetTurn $turn, StoredVisitorMessage $stored): bool
    {
        return $turn->session->isTest()
            && [] === $this->chats->findOwnerIdsByChatId([(int) $stored->chat->getId()]);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function recordUsage(WidgetTurn $turn, StoredVisitorMessage $stored, string $answer, array $metadata): void
    {
        \App\Service\Usage\LegacyUsageWriter::record($this->rateLimits, $turn->owner, 'MESSAGES', FacadeMeteredChat::messages(
            $metadata,
            'WIDGET',
            $stored->message->getText(),
            $answer,
            ['channel' => 'WIDGET', 'files' => $stored->fileIds],
        ));
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function answerMessage(WidgetTurn $turn, StoredVisitorMessage $stored, string $answer, array $metadata, string $topic, string $language): Message
    {
        $generatedFile = $this->generatedFiles->normalize($metadata['file'] ?? null);

        $outgoing = new Message();
        $outgoing->setUserId($turn->owner->getId());
        $outgoing->setChat($stored->chat);
        $outgoing->setTrackingId($stored->message->getTrackingId());
        $outgoing->setProviderIndex((string) ($metadata['provider'] ?? 'AI_WIDGET'));
        $outgoing->setUnixTimestamp(time());
        $outgoing->setDateTime(date('YmdHis'));
        $outgoing->setMessageType('WDGT');
        $outgoing->setFile(null !== $generatedFile ? 1 : 0);
        $outgoing->setFilePath($generatedFile['path'] ?? '');
        $outgoing->setFileType($generatedFile['type'] ?? '');
        $outgoing->setTopic($topic);
        $outgoing->setLanguage($language);
        $outgoing->setText($answer);
        $outgoing->setDirection('OUT');
        $outgoing->setStatus('complete');

        $sources = self::ragSources($metadata);
        $encodedSources = null !== $sources ? json_encode($sources, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) : false;
        if (is_string($encodedSources)) {
            $outgoing->setMeta('rag_sources', $encodedSources);
        }
        $errorReason = $metadata['chat_error_reason'] ?? null;
        if (is_string($errorReason) && '' !== $errorReason) {
            $outgoing->setMeta('error_reason', $errorReason);
        }
        $errorDebug = $metadata['chat_error_debug'] ?? null;
        if (is_string($errorDebug) && '' !== trim($errorDebug)) {
            $outgoing->setMeta('error_debug', mb_substr(trim($errorDebug), 0, 4000));
        }

        $this->em->persist($outgoing);
        $this->em->flush();

        return $outgoing;
    }

    /**
     * A generated file belongs to the owner's file manager, whatever becomes
     * of the chat it was made in.
     *
     * @param array<string, mixed> $metadata
     */
    private function keepGeneratedFile(WidgetTurn $turn, array $metadata, ?int $messageId): ?File
    {
        $generatedFile = $this->generatedFiles->normalize($metadata['file'] ?? null);
        if (null === $generatedFile) {
            return null;
        }
        $localPath = $metadata['local_path'] ?? null;

        return $this->fileRegistrar->register($turn->owner->getId(), is_string($localPath) ? $localPath : null, $generatedFile['type'], $messageId);
    }
}
