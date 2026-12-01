<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

use App\Entity\File;
use App\Entity\User;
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
 */
final readonly class MailFileIntake
{
    public const SOURCE = 'mail_attachment';
    private const TYPE_REFUSED_PREFIX = 'File type not allowed';
    private const TOO_LARGE_PREFIX = 'File too large';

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
                $refusal = $this->store($attachment, $mail, $user, $processLevel, ($options->mail->depth ?? 0) + 1, $budget);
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
     * @return string|null why the attachment was not stored, null when it was
     */
    private function store(MailAttachment $attachment, File $mail, User $user, string $processLevel, int $depth, MailBudget $budget): ?string
    {
        $upload = new UploadedFile($attachment->tempPath, $attachment->name, $attachment->mime, null, true);
        $options = new UploadOptions(
            source: self::SOURCE,
            sourceId: (string) $mail->getId(),
            mail: new MailLineage($depth, $budget),
        );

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
