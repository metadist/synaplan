<?php

declare(strict_types=1);

namespace App\Service\Iam;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Message\PersonalThinking;
use App\Service\Project\ProjectMemoryWall;
use App\Service\RAG\RagScopeResolver;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Continues a shared conversation as a new chat owned by the member.
 * File binaries stay with the owner; the copy stores {@see RagScopeResolver::SHARED_FILE_REF}.
 */
final readonly class ConversationCopyService
{
    /** On a copied answer: the chat it was copied from, so its cited passages stay readable while the share lasts. */
    public const SOURCE_CHAT_META = 'copied_from_chat';
    private const RAG_SOURCES_META = 'rag_sources';

    public function __construct(
        private EntityManagerInterface $em,
        private MessageRepository $messageRepository,
        private FileRepository $fileRepository,
        private SharedChats $shared,
    ) {
    }

    public function copyForUser(Chat $source, User $user): Chat
    {
        $copy = new Chat();
        $copy->setUserId((int) $user->getId());
        $title = $source->getTitle();
        $copy->setTitle(null !== $title && '' !== $title ? $title : ('#'.(string) $source->getId()));
        $copy->setSource('web');
        $copy->setIsPublic(false);
        $this->em->persist($copy);
        $this->em->flush();

        /** @var list<Message> $messages */
        $messages = $this->messageRepository->findBy(
            ['chatId' => $source->getId()],
            ['unixTimestamp' => 'ASC', 'id' => 'ASC'],
        );

        /** @var list<array{0: Message, 1: list<int>}> $pendingRefs */
        $pendingRefs = [];
        /** @var list<array{0: Message, 1: string}> $pendingSources */
        $pendingSources = [];
        $together = $this->shared->counts($source);
        foreach ($messages as $original) {
            $copied = $this->copyMessage($original, $copy, (int) $user->getId(), $together);
            ProjectMemoryWall::carry($original, $copied, $source->getProjectId());
            if (Message::personOf($original) !== $user->getId()) {
                ProjectMemoryWall::keepOut($copied);
            }
            $fileIds = $this->sourceFileIds($original);
            if ([] !== $fileIds) {
                $pendingRefs[] = [$copied, $fileIds];
            }
            $ragSources = $original->getMeta(self::RAG_SOURCES_META);
            if (null !== $ragSources && '' !== $ragSources) {
                $pendingSources[] = [$copied, $ragSources];
            }
        }

        $this->em->flush();

        foreach ($pendingRefs as [$message, $fileIds]) {
            $message->setFile(1);
            $message->setMeta(RagScopeResolver::SHARED_FILE_REF, implode(',', $fileIds));
        }
        foreach ($pendingSources as [$message, $ragSources]) {
            $message->setMeta(self::RAG_SOURCES_META, $ragSources);
            $message->setMeta(self::SOURCE_CHAT_META, (string) $source->getId());
        }
        if ([] !== $pendingRefs || [] !== $pendingSources) {
            $this->em->flush();
        }

        return $copy;
    }

    private function copyMessage(Message $original, Chat $copy, int $userId, bool $together): Message
    {
        $message = new Message();
        $message->setUserId($userId);
        $message->setChat($copy);
        $message->setTrackingId((int) (microtime(true) * 1000) + (int) $original->getId());
        $message->setProviderIndex($original->getProviderIndex());
        $message->setUnixTimestamp($original->getUnixTimestamp());
        $message->setDateTime($original->getDateTime());
        $message->setMessageType($original->getMessageType());
        $message->setFile($original->hasFile() ? 1 : 0);
        $message->setFilePath('');
        $message->setFileType($original->getFileType());
        $message->setTopic($original->getTopic());
        $message->setLanguage($original->getLanguage());
        $message->setText($this->stripOwnerMemoryReferences(PersonalThinking::text($userId, $original, $together)));
        $message->setDirection($original->getDirection());
        // Nobody works in the copy on what waits for its answer or is being answered in the original.
        $message->setStatus(\in_array($original->getStatus(), [Message::STATUS_WAITING, 'processing'], true) ? 'complete' : $original->getStatus());
        $message->setFileText($original->getFileText());
        if ('IN' === $original->getDirection() && (Message::personOf($original) !== $userId || null !== $original->getMeta(MessageMeta::KEY_BROUGHT_TEXT))) {
            $message->setMeta(MessageMeta::KEY_BROUGHT_TEXT, '1');
        }

        $this->em->persist($message);

        return $message;
    }

    /**
     * @return list<int>
     */
    private function sourceFileIds(Message $original): array
    {
        $ids = [];
        foreach ($original->getFiles() as $file) {
            if (null !== $file->getId()) {
                $ids[] = (int) $file->getId();
            }
        }
        $messageId = $original->getId();
        if (null !== $messageId) {
            foreach ($this->fileRepository->findBy(['messageId' => $messageId]) as $file) {
                if (null !== $file->getId()) {
                    $ids[] = (int) $file->getId();
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Owner memory IDs are personal data. Drop the tokens so the member's copy
     * does not try to resolve them (issue #1880).
     */
    private function stripOwnerMemoryReferences(string $text): string
    {
        $stripped = preg_replace('/\[Memory\s*:\s*[^\]]+\]\s*/i', '', $text);

        return is_string($stripped) ? $stripped : $text;
    }
}
