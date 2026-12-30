<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

use App\Entity\File;
use App\Entity\User;
use App\Model\FileCategory;
use App\Model\FileTypes;
use App\Repository\FileRepository;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\UploadOptions;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A stored mail becomes a text and its attachments become files of their
 * own, each through the normal upload (same checks, same quota, same
 * extraction), in the mail's folder, pointing back at the mail
 * (`mail_attachment`, BSOURCEID = the mail's id). The mail's text names
 * every attachment and every part left out, with the reason.
 *
 * Read in a chat, the first {@see self::CHAT_FILES} of those files join the
 * message, so the model reads them with the mail; the rest stay findable in
 * the library. An incognito chat's mail keeps its attachments temporary too.
 */
final readonly class MailFileIntake
{
    public const SOURCE = 'mail_attachment';
    private const TYPE_REFUSED_PREFIX = 'File type not allowed';
    private const TOO_LARGE_PREFIX = 'File too large';
    /** Files of one mail that join a chat message: the text is fitted to the model, images are not. */
    public const CHAT_FILES = 10;

    /**
     * @param \Closure(): FileUploadService $uploader
     */
    public function __construct(
        private MailFilesConfig $config,
        private MailFileReader $reader,
        private FileStorageService $storage,
        #[AutowireServiceClosure(FileUploadService::class)]
        private \Closure $uploader,
        private LoggerInterface $logger,
        private FileRepository $files,
    ) {
    }

    public function handles(string $extension): bool
    {
        return MailFilesConfig::isMailExtension($extension) && $this->config->isEnabled();
    }

    /**
     * @return array{0: string, 1: array<string, mixed>} text and meta; meta `failure` names why the mail is unreadable
     */
    public function extract(File $mail, User $user, string $processLevel, UploadOptions $options): array
    {
        $parsed = $this->reader->read(
            $this->storage->getAbsolutePath($mail->getFilePath()),
            $mail->getFileType(),
            $options->mail->depth ?? 0,
        );
        if (null !== $parsed->failure) {
            return ['', ['strategy' => 'mail', 'failure' => $parsed->failure]];
        }

        $budget = $options->mail->budget ?? new MailBudget();
        $stored = [];
        $leftOut = $parsed->leftOut;
        try {
            foreach ($parsed->attachments as $attachment) {
                if (!$budget->take()) {
                    $leftOut[] = new LeftOut($attachment->name, \sprintf(LeftOut::TREE_FULL, MailFilesConfig::TREE_MAX_FILES));
                    continue;
                }
                $refusal = $this->store($attachment, $mail, $user, $processLevel, ($options->mail->depth ?? 0) + 1, $budget, $options->indexUntil);
                if (null === $refusal) {
                    $stored[] = $attachment->name;
                } else {
                    $leftOut[] = new LeftOut($attachment->name, $refusal);
                }
            }
        } finally {
            $parsed->discard();
        }

        $text = MailText::render($parsed->headers, $parsed->body, $stored, $leftOut);

        return [$text, ['strategy' => 'mail', 'attachments' => \count($stored), 'left_out' => \count($leftOut)]];
    }

    /**
     * The stored attachments of this mail that join a chat message, read now
     * or at upload: the owner's own that the chat can read (a text, or an
     * image for the model to look at), level by level down to the mail
     * depth, at most {@see self::CHAT_FILES}. A file without text would stop
     * the turn; the mail's text still names it.
     *
     * @return list<File>
     */
    public function chatFiles(File $mail): array
    {
        $chat = [];
        $parents = [$mail];
        for ($level = 0; $level < $this->config->maxDepth() && [] !== $parents; ++$level) {
            $children = [];
            foreach ($parents as $parent) {
                $children = [...$children, ...$this->files->findBy(
                    ['userId' => $mail->getUserId(), 'source' => self::SOURCE, 'sourceId' => (string) $parent->getId()],
                    ['id' => 'ASC'],
                )];
            }
            foreach ($children as $file) {
                if ($file->getUserId() === $mail->getUserId() && self::readableInChat($file)) {
                    $chat[] = $file;
                }
                if (\count($chat) >= self::CHAT_FILES) {
                    return $chat;
                }
            }
            $parents = array_values(array_filter($children, static fn (File $file): bool => MailFilesConfig::isMailExtension(strtolower($file->getFileType()))));
        }

        return $chat;
    }

    private static function readableInChat(File $file): bool
    {
        return '' !== trim($file->getFileText())
            || FileTypes::is($file->getFileType(), FileCategory::Image);
    }

    /**
     * @return string|null why the attachment was not stored, null when it was
     */
    private function store(MailAttachment $attachment, File $mail, User $user, string $processLevel, int $depth, MailBudget $budget, ?float $indexUntil): ?string
    {
        $upload = new UploadedFile($attachment->tempPath, $attachment->name, $attachment->mime, null, true);
        $options = (new UploadOptions(
            source: self::SOURCE,
            sourceId: (string) $mail->getId(),
            mail: new MailLineage($depth, $budget, $mail->isEphemeral()),
        ))->indexedBy($indexUntil);

        try {
            $result = ($this->uploader)()->uploadBatch([$upload], $user, $mail->getGroupKey(), $processLevel, $options);
        } catch (\Throwable $e) {
            $this->logger->warning('Mail: attachment upload failed', ['mail_id' => $mail->getId(), 'error' => $e->getMessage()]);

            return \sprintf(LeftOut::NOT_STORED, 'upload failed');
        }

        if ([] !== $result['files']) {
            return null;
        }
        $error = (string) ($result['errors'][0]['error'] ?? 'unknown');

        return match (true) {
            str_starts_with($error, self::TYPE_REFUSED_PREFIX) => LeftOut::TYPE_REFUSED,
            str_starts_with($error, self::TOO_LARGE_PREFIX) => LeftOut::TOO_LARGE,
            default => \sprintf(LeftOut::NOT_STORED, self::firstSentence($error)),
        };
    }

    private static function firstSentence(string $error): string
    {
        $cut = strcspn($error, ".\n");

        return rtrim(mb_substr(substr($error, 0, $cut), 0, 120));
    }
}
