<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\FileRepository;
use App\Service\Media\GeneratedFileRegistrar;

/**
 * The files of a reply a Saved Task posts to its chat. The first one sits on
 * the message itself, where the chat shows a picture, a film or a sound. Every
 * one becomes a row of the file manager, so it shows under Generated. The web
 * stream does the same for a turn in the chat; a task run bypasses it.
 */
final readonly class SavedTaskReplyFiles
{
    /** A code run stores its files itself and hands them on by their download address. */
    private const DOWNLOAD_ROUTE = '#^/?api/v1/files/(\d+)/download$#';

    /** An address on another server. The file it names is not one of the app's own. */
    private const ELSEWHERE = '#^[a-z][a-z0-9+.-]*://#i';

    /** The kinds the chat shows from the message itself. */
    private const SHOWN_BY_THE_MESSAGE = ['image', 'video', 'audio'];

    public function __construct(
        private GeneratedFileRegistrar $registrar,
        private FileRepository $files,
    ) {
    }

    /**
     * @param array<string, mixed>|null $file the reply's main file, as a step describes it
     */
    public function putOn(Message $reply, ?array $file): void
    {
        $reply->setFile(null !== $file ? 1 : 0);
        $reply->setFilePath(self::text($file, 'path') ?? '');
        $reply->setFileType(self::text($file, 'type') ?? '');
    }

    /**
     * Registration is idempotent per person and path: a file whose step
     * already stored a row is found, never duplicated. A download address and
     * an address on another server are no paths: the file of a code run has its
     * row, and a linked file needs none.
     *
     * @param array<int|string, mixed> $files the files as the steps describe them
     *
     * @return array<int, File> by their position in the list
     */
    public function register(Message $reply, array $files, ?string $provider = null): array
    {
        $rows = [];
        foreach (array_values($files) as $position => $file) {
            $path = is_array($file) ? self::text($file, 'local_path') ?? self::text($file, 'path') : null;
            if (!is_array($file) || null === $path || 1 === preg_match(self::DOWNLOAD_ROUTE, $path) || 1 === preg_match(self::ELSEWHERE, $path)) {
                continue;
            }
            $row = $this->registrar->register($reply->getUserId(), $path, self::text($file, 'type') ?? '', $reply->getId(), $provider, false, self::text($file, 'source_text'));
            if ($row instanceof File) {
                $rows[$position] = $row;
            }
        }

        return $rows;
    }

    /**
     * Registers the files and lists on the message those it does not show by
     * itself, a document for example.
     *
     * @param list<array<string, mixed>> $files
     */
    public function attach(Message $reply, array $files, ?string $provider = null): void
    {
        foreach ($this->register($reply, $files, $provider) as $position => $row) {
            if (0 !== $position || !in_array(self::text($files[0], 'type'), self::SHOWN_BY_THE_MESSAGE, true)) {
                $reply->addFile($row);
            }
        }
    }

    /**
     * Those of the files that the chat does not show yet, each by its path.
     *
     * @param array<array-key, mixed> $files
     * @param list<Message>           $replies       what the chat shows
     * @param bool                    $workingCopies whether a hidden copy counts, which a step made of a
     *                                               person's own file to read it and which is deleted again
     *
     * @return list<array<string, mixed>>
     */
    public function unseen(int $userId, array $files, array $replies, bool $workingCopies = true): array
    {
        $files = array_values(array_filter($files, fn (mixed $file): bool => is_array($file)
            && null !== self::text($file, 'path')
            && ($workingCopies || !$this->isWorkingCopy($userId, $file))));
        if ([] === $files) {
            return [];
        }
        $shown = $ids = [];
        foreach ($replies as $reply) {
            $shown[] = GeneratedFileRegistrar::relativePath($reply->getFilePath());
            if (null !== $reply->getId()) {
                $ids[] = $reply->getId();
            }
        }
        foreach ($this->files->findAllFilesByMessageIds($userId, $ids) as $row) {
            array_push($shown, $row->getFilePath(), 'api/v1/files/'.$row->getId().'/download');
        }

        $unseen = [];
        foreach ($files as $file) {
            $file = [] === array_intersect(self::paths($file), $shown) ? $this->byPath($userId, $file) : null;
            if (null !== $file) {
                $unseen[] = $file;
            }
        }

        return $unseen;
    }

    /**
     * @param array<string, mixed> $file
     *
     * @return array<string, mixed>|null null when the file of a code run is gone
     */
    private function byPath(int $userId, array $file): ?array
    {
        if (1 !== preg_match(self::DOWNLOAD_ROUTE, self::text($file, 'path') ?? '', $match)) {
            return $file;
        }
        $row = $this->files->findOneBy(['id' => (int) $match[1], 'userId' => $userId]);

        return null === $row ? null : [
            'path' => '/api/v1/files/uploads/'.$row->getFilePath(),
            'local_path' => $row->getFilePath(),
            'type' => $row->getFileType(),
        ];
    }

    /**
     * @param array<array-key, mixed> $file
     */
    private function isWorkingCopy(int $userId, array $file): bool
    {
        return null !== $this->files->findOneBy(['userId' => $userId, 'filePath' => self::paths($file), 'ephemeral' => true]);
    }

    /**
     * @param array<array-key, mixed> $file
     *
     * @return list<string>
     */
    private static function paths(array $file): array
    {
        $paths = array_filter([self::text($file, 'path'), self::text($file, 'local_path')], is_string(...));

        return array_values(array_map(GeneratedFileRegistrar::relativePath(...), $paths));
    }

    /**
     * @param array<array-key, mixed>|null $file
     */
    private static function text(?array $file, string $key): ?string
    {
        $value = $file[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : null;
    }
}
