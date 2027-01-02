<?php

declare(strict_types=1);

namespace App\Service\Office;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Service\Document\DocumentKind;
use App\Service\Document\Model\DeckModel;
use App\Service\Document\Model\SpreadsheetModel;
use App\Service\Document\Model\WordModel;
use App\Service\Document\Render\DocumentRenderer;
use App\Service\File\FileFailure;
use App\Service\File\FileUploadService;
use App\Service\Office\Wopi\OfficeEditorConfig;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * An empty Word, Excel or PowerPoint file in the person's library, made to be
 * opened in the office editor right away. It goes through the upload like a
 * file from their computer, so the storage quota and the allowed types hold.
 */
final readonly class NewOfficeDocument
{
    public const int MAX_NAME_LENGTH = 100;
    public const int MAX_FOLDER_LENGTH = 128;

    private const array MIME = [
        DocumentKind::DOCX => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        DocumentKind::XLSX => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        DocumentKind::PPTX => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    public function __construct(
        private OfficeEditorConfig $config,
        private DocumentRenderer $renderer,
        private FileUploadService $uploads,
        private FileRepository $files,
    ) {
    }

    /**
     * @return array{id: int, filename: string, file_type: string, file_size: int}
     *
     * @throws NewOfficeDocumentRefused
     */
    public function create(User $user, string $kind, string $name, ?string $folder): array
    {
        if (!$this->config->isEnabled()) {
            throw new NewOfficeDocumentRefused('The office editor is not set up on this server.', Response::HTTP_NOT_FOUND);
        }
        if (!DocumentKind::isKnown($kind)) {
            throw new NewOfficeDocumentRefused('kind must be docx, xlsx or pptx', Response::HTTP_BAD_REQUEST);
        }
        $fileName = self::fileName($name, $kind);
        $folder = self::folder($folder);

        $path = tempnam(sys_get_temp_dir(), 'newdoc_');
        if (false === $path) {
            throw new NewOfficeDocumentRefused('The document could not be prepared.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        try {
            $this->renderer->render(self::emptyModel($kind), $path);
            $result = $this->uploads->uploadBatch(
                [new UploadedFile($path, $fileName, self::MIME[$kind], null, true)],
                $user,
                $folder,
                // Nothing is read now. The worker reads it after the first save.
                FileUploadService::STORE_FOR_WORKER,
            );
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $stored = $result['files'][0] ?? null;
        $file = \is_array($stored) && \is_int($stored['id'] ?? null) ? $this->files->find($stored['id']) : null;
        if (!$file instanceof File) {
            $error = $result['errors'][0] ?? null;

            throw new NewOfficeDocumentRefused($error['error'] ?? 'The document could not be saved.', Response::HTTP_UNPROCESSABLE_ENTITY, $error['code'] ?? null);
        }
        $this->expectText($file);

        return [
            'id' => (int) $file->getId(),
            'filename' => $file->getFileName(),
            'file_type' => $file->getFileType(),
            'file_size' => $file->getFileSize(),
        ];
    }

    /**
     * A file from the person's computer is searchable by itself. This one has
     * no text yet, so it gets the state of a searchable file that was saved
     * empty in the editor: the first save with a text puts it into the search
     * ({@see Wopi\WopiFileUpdate::isSearchable()}). Its own code lets the
     * library call it empty instead of unreadable.
     */
    private function expectText(File $file): void
    {
        $file->setFileText('')->setStatus('extracted')->setChunkCount(0);
        $file->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT);
        $this->files->save($file);
    }

    private static function emptyModel(string $kind): SpreadsheetModel|WordModel|DeckModel
    {
        return match ($kind) {
            DocumentKind::XLSX => SpreadsheetModel::empty(),
            DocumentKind::PPTX => DeckModel::empty(),
            default => WordModel::empty(),
        };
    }

    /**
     * The name the person typed, with the ending of its kind. A path, a
     * control character or a leading dot never reaches the library.
     *
     * @throws NewOfficeDocumentRefused
     */
    private static function fileName(string $name, string $kind): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (str_ends_with(mb_strtolower($name), '.'.$kind)) {
            $name = mb_substr($name, 0, -(\strlen($kind) + 1));
        }
        $name = trim($name, " .\t");
        if ('' === $name) {
            throw new NewOfficeDocumentRefused('The document needs a name.', Response::HTTP_BAD_REQUEST);
        }
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new NewOfficeDocumentRefused(\sprintf('The name can have %d characters at most.', self::MAX_NAME_LENGTH), Response::HTTP_BAD_REQUEST);
        }

        return $name.'.'.$kind;
    }

    /** @throws NewOfficeDocumentRefused */
    private static function folder(?string $folder): ?string
    {
        $folder = trim((string) $folder);
        if ('' === $folder) {
            return null;
        }
        if (Project::isGroupKey($folder)) {
            throw new NewOfficeDocumentRefused('This folder belongs to a project', Response::HTTP_BAD_REQUEST);
        }
        if (mb_strlen($folder) > self::MAX_FOLDER_LENGTH) {
            throw new NewOfficeDocumentRefused('The folder name is too long.', Response::HTTP_BAD_REQUEST);
        }

        return $folder;
    }
}
