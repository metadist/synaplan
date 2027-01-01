<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Entity\User;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Office\Wopi\StoredDocumentReading;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads a stored file and keeps its text in the row. Somebody can save the
 * file in the office editor while it is read: what was read is then never
 * stored over the text of the newer version ({@see StoredDocumentReading}).
 */
final readonly class StoredFileText
{
    public function __construct(
        private FileProcessor $processor,
        private StoredDocumentReading $readings,
        private EntityManagerInterface $em,
        private ?MailFileIntake $mailFiles = null,
    ) {
    }

    /**
     * Only reads, see {@see FileProcessor::extractText()}.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function extract(string $relativePath, string $extension, int $userId, bool $describe = false): array
    {
        return $this->processor->extractText($relativePath, $extension, $userId, $describe);
    }

    /**
     * A mail goes through the mail intake, which stores its attachments, the
     * rest through the file processor.
     *
     * @return array{0: string, 1: array<string, mixed>}|null the text and what is known about it; null when the file has a newer
     *                                                        version by now, which is read for itself
     */
    public function store(File $file, User $user, string $extension, string $processLevel, ?UploadOptions $options = null, bool $describe = false): ?array
    {
        $found = null;
        $this->keep(
            $file,
            fn (): array => true === $this->mailFiles?->handles($extension)
                ? $this->mailFiles->extract($file, $user, $processLevel, $options ?? new UploadOptions())
                : $this->extract($file->getFilePath(), $extension, (int) $user->getId(), $describe),
            static function (array $read) use ($file, &$found): void {
                $found = $read;
                $file->setFileText($read[0]);
                if ('' !== trim($read[0])) {
                    $file->setStatus('extracted');
                }
            },
        );

        return $found;
    }

    /**
     * @template T
     *
     * @param callable(): T     $read
     * @param callable(T): void $store writes what was read into the row
     *
     * @return bool false when the file has a newer version by now: nothing was stored
     */
    public function keep(File $file, callable $read, callable $store): bool
    {
        // Said before the work: a process that dies in it leaves a file the reaper ends, and whoever
        // reads the file after it was changed in the editor waits for this.
        $file->setStatus('extracting');
        $this->em->flush();

        return $this->readings->run($file, $read, function (mixed $found) use ($store): void {
            $store($found);
            $this->em->flush();
        });
    }
}
