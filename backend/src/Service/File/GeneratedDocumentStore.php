<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Entity\Message;
use App\Service\File\Office\DocumentExportService;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\OfficeConverterClient;
use App\Service\File\Presentation\PptxRequestDirectiveResolver;
use App\Service\Project\File\ProjectFileIntake;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Persist an officemaker envelope as a generated {@see File} (and optional PDF).
 *
 * Shared by {@see \App\Service\Message\Handler\ChatHandler},
 * {@see \App\Controller\StreamController} and
 * {@see \App\Service\Multitask\Execution\Runner\DocumentGenerationRunner}.
 */
final readonly class GeneratedDocumentStore
{
    public function __construct(
        private DocumentGeneratorService $documentGenerator,
        private DocumentImageReferenceResolver $documentImageReferenceResolver,
        private UserUploadPathBuilder $userUploadPathBuilder,
        private EntityManagerInterface $em,
        private OfficeConverterClient $converter,
        private LoggerInterface $logger,
        private string $uploadDir,
        private ?DocumentThumbnailDispatcher $documentThumbnailDispatcher = null,
        private ?ProjectFileIntake $projectFiles = null,
    ) {
    }

    public function pdfExportEnabled(): bool
    {
        return $this->converter->isEnabled();
    }

    /**
     * Whether {@see store()} will hand this document to the office converter
     * for a PDF export — lets the stream say so while the user waits.
     *
     * @param array<string, mixed> $fileData
     */
    public function willExportPdf(array $fileData, Message $message): bool
    {
        if (!$this->converter->isEnabled()) {
            return false;
        }
        if (isset($fileData['export'])) {
            return 'pdf' === strtolower((string) $fileData['export']);
        }

        return $this->conversationWantsPdf($message);
    }

    /** Name of the office conversion engine, for progress narration. */
    public const CONVERTER_LABEL = 'Collabora CODE';

    /**
     * @param array{filename: string, content: string, extension: string, export?: string, typed?: list<string>} $fileData typed: what the person typed besides the messages of the chat
     */
    public function store(array $fileData, Message $message, bool $ephemeral = false): ?GeneratedDocumentBundle
    {
        $filename = $fileData['filename'];
        $content = $fileData['content'];
        $extension = $fileData['extension'];

        if ('' === trim((string) $content)) {
            $this->logger->warning('GeneratedDocumentStore: refusing empty content', [
                'filename' => $filename,
                'extension' => $extension,
            ]);

            return null;
        }

        if (!isset($fileData['export']) && $this->converter->isEnabled() && $this->conversationWantsPdf($message)) {
            $fileData['export'] = 'pdf';
        }

        // A format named in the request wins over the envelope extension
        // ("als Excel" must not come back as .csv, #2051) — but only within
        // the spreadsheet family, where the CSV payload the model produced
        // renders into either container. Anything else stays as generated.
        $requestedFormat = FileGenerationEnvelope::requestedFormat((string) $message->getText());
        if (null !== $requestedFormat && $this->isSafeFormatOverride($extension, $requestedFormat)) {
            $this->logger->info('GeneratedDocumentStore: honoring named format over envelope extension', [
                'filename' => $filename,
                'envelope_extension' => $extension,
                'requested_format' => $requestedFormat,
            ]);
            $extension = $requestedFormat;
            $fileData['extension'] = $requestedFormat;
            $filename = pathinfo($filename, PATHINFO_FILENAME).'.'.$requestedFormat;
        }

        try {
            if ('pptx' === strtolower($extension)) {
                $content = PptxRequestDirectiveResolver::apply($content, (string) $message->getText());
            }

            $resolvedDocument = $this->documentImageReferenceResolver->resolve($content, $message, $fileData['typed'] ?? []);
            $content = $resolvedDocument['content'];

            $source = $this->persistBinary(
                Message::personOf($message),
                $filename,
                $content,
                $extension,
                $resolvedDocument['images'],
                $resolvedDocument['pictures'],
                $ephemeral,
            );
            if (null === $source) {
                return null;
            }

            $export = $this->maybeExportPdf($source, $fileData, $content, $ephemeral);
            $this->projectFiles?->made($source, $message->getId());
            $this->projectFiles?->made($export, $message->getId());

            return new GeneratedDocumentBundle($source, $export, $resolvedDocument['pictures']->leftOut());
        } catch (\Throwable $e) {
            $this->logger->error('GeneratedDocumentStore: failed to store generated file', [
                'filename' => $filename,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Whether the envelope extension may be replaced with the requested
     * format. Only renames within the spreadsheet family, where the payload
     * the model produced (CSV text) renders into either container.
     */
    private function isSafeFormatOverride(string $envelopeExtension, string $requestedFormat): bool
    {
        $family = ['csv', 'xls', 'xlsx'];

        return in_array(strtolower($envelopeExtension), $family, true)
            && in_array($requestedFormat, $family, true)
            && strtolower($envelopeExtension) !== $requestedFormat;
    }

    /**
     * @param array<string, string> $images
     */
    private function persistBinary(
        int $userId,
        string $filename,
        string $content,
        string $extension,
        array $images,
        AddressedPictures $pictures,
        bool $ephemeral,
    ): ?File {
        $paths = $this->allocatePath($userId, $filename, $extension);
        if (null === $paths) {
            return null;
        }

        try {
            $this->documentGenerator->write($content, $extension, $paths['absolute'], $images, $pictures);
        } catch (\Throwable $e) {
            $this->logger->error('GeneratedDocumentStore: failed to write file', [
                'path' => $paths['absolute'],
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $fileSize = filesize($paths['absolute']);
        if (false === $fileSize) {
            $this->logger->error('GeneratedDocumentStore: failed to read generated file size', [
                'path' => $paths['absolute'],
            ]);

            return null;
        }

        $file = $this->newGeneratedFile(
            $userId,
            $paths['relative'],
            $extension,
            $filename,
            $fileSize,
            self::mimeTypeForExtension($extension),
            $content,
            $ephemeral,
        );
        $this->em->persist($file);
        $this->em->flush();
        $this->documentThumbnailDispatcher?->dispatchIfNeeded($file);

        $this->logger->info('GeneratedDocumentStore: file stored', [
            'file_id' => $file->getId(),
            'filename' => $filename,
            'path' => $paths['relative'],
            'size' => $fileSize,
        ]);

        return $file;
    }

    /**
     * @param array{filename: string, content: string, extension: string, export?: string} $fileData
     */
    private function maybeExportPdf(File $source, array $fileData, string $content, bool $ephemeral): ?File
    {
        $wantsPdf = isset($fileData['export']) && 'pdf' === strtolower((string) $fileData['export']);
        if (!$wantsPdf || !$this->converter->isEnabled()) {
            return null;
        }

        $sourceAbsolute = $this->uploadDir.'/'.ltrim($source->getFilePath(), '/');
        $converted = $this->converter->convert(
            $sourceAbsolute,
            'pdf',
            DocumentExportService::conversionOptions($fileData['extension']),
        );
        if (null === $converted || !is_file($converted)) {
            $this->logger->warning('GeneratedDocumentStore: PDF export failed, keeping source only', [
                'file_id' => $source->getId(),
            ]);

            return null;
        }

        return $this->storePdfFor($source, $converted, $content, $ephemeral, keepOriginal: false);
    }

    /**
     * Register a PDF rendered from $source as its own generated {@see File}
     * row, named after the source ("report.docx" → "report.pdf").
     *
     * Shared by the officemaker BEXPORT path (a one-off convert-to output that
     * is moved into place) and the `document_export` node (#1691), which hands
     * over the cached export the file chip serves — that one is copied so the
     * cache keeps working.
     *
     * @param string   $fileText searchable body stored on the PDF row
     * @param int|null $ownerId  who asked for the PDF, when the source may belong to somebody else in the same chat
     */
    public function storePdfFor(File $source, string $pdfAbsolutePath, string $fileText, bool $ephemeral = false, bool $keepOriginal = true, ?int $ownerId = null): ?File
    {
        $pdfName = pathinfo($source->getFileName(), PATHINFO_FILENAME);
        $pdfName = ('' !== $pdfName ? $pdfName : 'document').'.pdf';
        $ownerId ??= $source->getUserId();
        $paths = $this->allocatePath($ownerId, $pdfName, 'pdf');
        if (null === $paths) {
            if (!$keepOriginal) {
                @unlink($pdfAbsolutePath);
            }

            return null;
        }

        $placed = $keepOriginal
            ? @copy($pdfAbsolutePath, $paths['absolute'])
            : (@rename($pdfAbsolutePath, $paths['absolute']) || @copy($pdfAbsolutePath, $paths['absolute']));
        if (!$placed) {
            $this->logger->warning('GeneratedDocumentStore: failed to place PDF export', [
                'from' => $pdfAbsolutePath,
                'to' => $paths['absolute'],
            ]);
            if (!$keepOriginal) {
                @unlink($pdfAbsolutePath);
            }

            return null;
        }
        if (!$keepOriginal && $pdfAbsolutePath !== $paths['absolute']) {
            @unlink($pdfAbsolutePath);
        }
        FileHelper::setFilePermissions($paths['absolute']);

        $fileSize = filesize($paths['absolute']);
        if (false === $fileSize) {
            return null;
        }

        $pdf = $this->newGeneratedFile(
            $ownerId,
            $paths['relative'],
            'pdf',
            $pdfName,
            $fileSize,
            self::mimeTypeForExtension('pdf'),
            $fileText,
            $ephemeral,
        );
        $this->em->persist($pdf);
        $this->em->flush();
        $this->documentThumbnailDispatcher?->dispatchIfNeeded($pdf);

        $this->logger->info('GeneratedDocumentStore: PDF export stored', [
            'source_id' => $source->getId(),
            'pdf_id' => $pdf->getId(),
            'path' => $paths['relative'],
        ]);

        return $pdf;
    }

    /**
     * @return array{relative: string, absolute: string}|null
     */
    private function allocatePath(int $userId, string $filename, string $extension): ?array
    {
        $finalFilename = StoredDocumentName::build($filename, $extension);

        $userBase = $this->userUploadPathBuilder->buildUserBaseRelativePath($userId);
        $relativePath = $userBase.'/'.date('Y').'/'.date('m').'/'.$finalFilename;
        $absolutePath = $this->uploadDir.'/'.$relativePath;

        if (!FileHelper::ensureParentDirectory($absolutePath)) {
            $this->logger->error('GeneratedDocumentStore: failed to create directory', [
                'dir' => dirname($absolutePath),
            ]);

            return null;
        }

        return ['relative' => $relativePath, 'absolute' => $absolutePath];
    }

    private function newGeneratedFile(
        int $userId,
        string $relativePath,
        string $extension,
        string $filename,
        int $fileSize,
        string $mimeType,
        string $content,
        bool $ephemeral,
    ): File {
        $file = new File();
        $file->setUserId($userId);
        $file->setFilePath($relativePath);
        $file->setFileType($extension);
        $file->setFileName($filename);
        $file->setFileSize($fileSize);
        $file->setFileMime($mimeType);
        $file->setFileText($content);
        $file->setStatus('generated');
        $file->setSource('generated');
        $file->setOriginKind('document');
        $file->setEphemeral($ephemeral);

        return $file;
    }

    /**
     * True when this conversation already asked for a PDF or attached one.
     * Used to keep BEXPORT when the model omits it on a follow-up edit.
     *
     * @param list<string> $texts
     */
    public static function conversationWantsPdfExport(array $texts): bool
    {
        foreach ($texts as $text) {
            if (self::textMarksGeneratedPdf($text) || self::textAsksForPdf($text)) {
                return true;
            }
        }

        return false;
    }

    private function conversationWantsPdf(Message $message): bool
    {
        $texts = [(string) $message->getText()];
        $chatId = $message->getChatId();
        if (null !== $chatId && $chatId > 0) {
            try {
                $rows = $this->em->createQueryBuilder()
                    ->select('m.text')
                    ->from(Message::class, 'm')
                    ->where('m.chatId = :chatId')
                    ->setParameter('chatId', $chatId)
                    ->orderBy('m.id', 'DESC')
                    ->setMaxResults(40)
                    ->getQuery()
                    ->getSingleColumnResult();
                foreach ($rows as $row) {
                    if (is_string($row) && '' !== $row) {
                        $texts[] = $row;
                    }
                }
            } catch (\Throwable) {
                // Tests and half-booted kernels may mock the EM without DQL.
            }
        }

        return self::conversationWantsPdfExport($texts);
    }

    /**
     * "pdf" as a word, not as the extension of a file name: "bericht.pdf"
     * names the file a summary was made from, not the format wanted. A
     * target named "agenda.pdf" is left to the model's BEXPORT.
     */
    private static function textAsksForPdf(string $text): bool
    {
        if (1 !== preg_match('/(?<!\S\.)\bpdf\b/iu', $text)) {
            return false;
        }

        return 1 === preg_match('/\b(create|generate|export|erstelle|erstellen|mach mir|make me)\b/i', $text);
    }

    private static function textMarksGeneratedPdf(string $text): bool
    {
        return 1 === preg_match('/__FILE_GENERATED__:[^\s]+\.pdf\b/i', $text);
    }

    public static function mimeTypeForExtension(string $extension): string
    {
        return match (strtolower($extension)) {
            'csv' => 'text/csv',
            'txt' => 'text/plain',
            'md' => 'text/markdown',
            'html' => 'text/html',
            'json' => 'application/json',
            'xml' => 'application/xml',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }
}
