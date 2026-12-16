<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\Document\Tool\DocumentFileAccess;
use Psr\Log\LoggerInterface;

/**
 * Resolves model-facing image markers to user-owned local attachments.
 */
final readonly class DocumentImageReferenceResolver
{
    /** Far more than the newest files the catalog offers from a conversation. */
    private const CHAT_FILES = 200;

    public function __construct(
        private FileRepository $fileRepository,
        private DocumentImageCatalog $catalog,
        private DocumentFileAccess $access,
        private MessageRepository $messages,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Replace request-scoped attachment markers with persistent file markers
     * and return the local image paths needed by the document generator.
     *
     * Markers the model invented — an attachment index the message does not
     * have, or a file the user no longer owns — are dropped from the content.
     * The document is generated without that image; the alternative (keeping an
     * unresolvable marker) costs the user the whole document.
     *
     * @return array{content: string, images: array<string, string>}
     */
    public function resolve(string $content, Message $message): array
    {
        $images = [];
        $attachments = $this->catalog->attachments($message);

        $content = preg_replace_callback(
            '/\{\{IMAGE:attached:(\d+)}}/',
            function (array $matches) use ($attachments, &$images): string {
                $index = (int) $matches[1] - 1;
                $file = $attachments[$index] ?? null;
                if (!$file instanceof File) {
                    return $matches[0];
                }

                $path = $this->catalog->absolutePath($file);
                if (null === $path) {
                    return $matches[0];
                }

                $id = $file->getId();
                $reference = null === $id ? 'attached:'.($index + 1) : 'file:'.$id;
                $images[$reference] = $path;

                return '{{IMAGE:'.$reference.'}}';
            },
            $content,
        ) ?? $content;

        $person = $this->access->personOf($message);
        $images = array_replace($images, null === $person
            ? $this->resolveInChat($content, $message)
            : $this->resolvePersistent($content, $person));

        return [
            'content' => $this->dropUnresolvedMarkers($content, $images, $message),
            'images' => $images,
        ];
    }

    /**
     * Resolve persistent markers when regenerating an existing document.
     *
     * @return array<string, string>
     */
    public function resolvePersistent(string $content, int $userId): array
    {
        $images = [];
        if (preg_match_all('/\{\{IMAGE:file:(\d+)}}/', $content, $matches)) {
            foreach (array_unique($matches[1]) as $id) {
                $file = $this->fileRepository->findOneBy([
                    'id' => (int) $id,
                    'userId' => $userId,
                ]);
                if (!$file instanceof File) {
                    continue;
                }

                $path = $this->catalog->absolutePath($file);
                if (null !== $path) {
                    $images['file:'.$id] = $path;
                }
            }
        }

        return $images;
    }

    /**
     * A widget visitor writes under the account of the widget's owner, and all
     * guests share one. For them the account says nothing about whose image it
     * is, so only an image of the same conversation counts. That is also all
     * the catalog offered them.
     *
     * @return array<string, string>
     */
    private function resolveInChat(string $content, Message $message): array
    {
        $images = [];
        if (!preg_match_all('/\{\{IMAGE:file:(\d+)}}/', $content, $matches)) {
            return $images;
        }
        $allowed = [];
        foreach ([...$this->catalog->attachments($message), ...$this->fileRepository->findFilesByChatId($message->getUserId(), $this->chatOf($message), self::CHAT_FILES)] as $file) {
            $allowed[(int) $file->getId()] = $file;
        }
        foreach (array_unique($matches[1]) as $id) {
            $file = $allowed[(int) $id] ?? null;
            $path = null === $file ? null : $this->catalog->absolutePath($file);
            if (null !== $path) {
                $images['file:'.$id] = $path;
            }
        }

        return $images;
    }

    /** A step of a planned turn writes from a copy of the message that has its id but not its chat. */
    private function chatOf(Message $message): int
    {
        $chatId = (int) $message->getChatId();
        $id = $message->getId();
        if ($chatId > 0 || null === $id) {
            return $chatId;
        }
        $stored = $this->messages->find($id);

        return $stored instanceof Message && $stored->getUserId() === $message->getUserId() ? (int) $stored->getChatId() : 0;
    }

    /**
     * Remove every image marker without a resolved local path, so no document
     * writer ever sees a reference it cannot embed and the persisted document
     * text does not carry the dead marker into the next edit.
     *
     * @param array<string, string> $images
     */
    private function dropUnresolvedMarkers(string $content, array $images, Message $message): string
    {
        $dropped = [];
        $cleaned = preg_replace_callback(
            '/\{\{IMAGE:([a-z]+:\d+)}}/',
            static function (array $matches) use ($images, &$dropped): string {
                if (isset($images[$matches[1]])) {
                    return $matches[0];
                }

                $dropped[] = $matches[1];

                return '';
            },
            $content,
        ) ?? $content;

        if ([] === $dropped) {
            return $content;
        }

        $this->logger->warning('DocumentImageReferenceResolver: dropped unresolvable image markers', [
            'references' => array_values(array_unique($dropped)),
            'message_id' => $message->getId(),
            'user_id' => $message->getUserId(),
            'attached_images' => count($this->catalog->attachments($message)),
        ]);

        // A marker on its own line leaves an empty paragraph behind.
        return preg_replace('/\R{3,}/', "\n\n", $cleaned) ?? $cleaned;
    }
}
