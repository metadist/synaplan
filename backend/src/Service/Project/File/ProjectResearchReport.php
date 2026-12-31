<?php

declare(strict_types=1);

namespace App\Service\Project\File;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Repository\FileRepository;
use App\Service\File\FileStorageService;
use App\Service\Project\Sharing\ProjectChatReaders;
use App\Service\Research\Export\ReplyExportFormat;
use App\Service\Research\Export\ResearchReplyExporter;
use Psr\Log\LoggerInterface;

/**
 * A research report is a file the project chat made (`03` §20.2). When a
 * run ends with a report in a project chat, the report is stored once as a
 * Markdown file of the project, sources included. Outside a project a
 * report stays what it was: the reply, exported on demand. Never throws: a
 * report that could not be kept must not undo the reply.
 */
final readonly class ProjectResearchReport
{
    private const MIME = 'text/markdown';
    private const SOURCE = 'generated';

    public function __construct(
        private ProjectChatReaders $readers,
        private ResearchReplyExporter $exporter,
        private FileStorageService $storage,
        private FileRepository $files,
        private ProjectFileIntake $intake,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param Message $reply the stored reply that carries the report
     */
    public function keep(Message $reply, Chat $chat, string $locale): ?File
    {
        try {
            $replyId = $reply->getId();
            if (null === $replyId || null === $this->readers->projectOf($chat)) {
                return null;
            }
            $kept = $this->files->findOneBy(['userId' => $chat->getUserId(), 'messageId' => $replyId, 'source' => self::SOURCE, 'fileType' => ReplyExportFormat::Markdown->value]);
            if ($kept instanceof File) {
                // A run delivered again finds its reply and its report.
                return $kept;
            }
            $report = $this->exporter->export($reply, ReplyExportFormat::Markdown, $locale);
            $stored = $this->storage->storeRawContent($report->content, $chat->getUserId(), $report->asciiFileName, self::MIME);
            if (!$stored['success']) {
                return null;
            }
            $file = (new File())
                ->setUserId($chat->getUserId())
                ->setFilePath((string) $stored['path'])
                ->setFileType(ReplyExportFormat::Markdown->value)
                ->setFileName($report->fileName)
                ->setFileSize((int) $stored['size'])
                ->setFileMime(self::MIME)
                ->setFileText($report->content)
                ->setStatus('generated')
                ->setSource(self::SOURCE)
                ->setOriginKind('document')
                ->setMessageId($replyId);
            $this->files->save($file);
            if ($this->intake->made($file, $replyId)) {
                return $file;
            }
            $this->files->delete($file);
            $this->storage->deleteFile((string) $stored['path']);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectResearchReport: the report was not kept as a file', ['message' => $reply->getId(), 'error' => $e->getMessage()]);
        }

        return null;
    }
}
