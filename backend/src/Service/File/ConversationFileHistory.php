<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Repository\FileRepository;

/**
 * API-facing list of every file a conversation still has in hand.
 *
 * The catalog is the resolver ({@see ConversationFileCatalog}); this class
 * only shapes that list for HTTP so Chat and the Messages/API clients share
 * one file-history contract.
 */
final readonly class ConversationFileHistory
{
    public function __construct(
        private ConversationFileCatalog $catalog,
        private FileRepository $files,
    ) {
    }

    /**
     * The list for one person who opens the chat. `mine` says which of the
     * files lie in their own account: only those they can attach again.
     *
     * @return list<array{
     *     id: int|null,
     *     reference: string,
     *     name: string,
     *     category: string,
     *     origin: string,
     *     fileType: string,
     *     messageId: int|null,
     *     hasText: bool,
     *     mime: string,
     *     mine: bool
     * }>
     */
    public function forReader(int $readerId, int $userId, int $chatId): array
    {
        $rows = $this->forChat($userId, $chatId);
        $ids = array_values(array_filter(array_column($rows, 'id'), \is_int(...)));
        $own = array_map(static fn (File $file): ?int => $file->getId(), $this->files->findByUserAndIds($readerId, $ids));

        return array_map(static fn (array $row): array => $row + ['mine' => null !== $row['id'] && \in_array($row['id'], $own, true)], $rows);
    }

    /**
     * @return list<array{
     *     id: int|null,
     *     reference: string,
     *     name: string,
     *     category: string,
     *     origin: string,
     *     fileType: string,
     *     messageId: int|null,
     *     hasText: bool,
     *     mime: string
     * }>
     */
    public function forChat(int $userId, int $chatId): array
    {
        return array_map(
            $this->toApi(...),
            $this->catalog->buildForChat($userId, $chatId, requireOnDisk: false),
        );
    }

    /**
     * @return array{
     *     id: int|null,
     *     reference: string,
     *     name: string,
     *     category: string,
     *     origin: string,
     *     fileType: string,
     *     messageId: int|null,
     *     hasText: bool,
     *     mime: string
     * }
     */
    public function toApi(ConversationFile $file): array
    {
        $extension = strtolower(pathinfo($file->relativePath, PATHINFO_EXTENSION));

        return [
            'id' => $file->fileId,
            'reference' => $file->reference,
            'name' => $file->displayName,
            'category' => $file->category,
            'origin' => $file->origin,
            'fileType' => '' !== $extension ? $extension : $file->category,
            'messageId' => $file->messageId,
            'hasText' => '' !== trim($file->extractedText),
            'mime' => $file->mime,
        ];
    }
}
