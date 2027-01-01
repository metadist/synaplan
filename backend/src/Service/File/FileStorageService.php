<?php

namespace App\Service\File;

use App\Model\FileTypes;
use App\Service\File\Index\IndexSpool;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\File\Office\DocumentExportService;
use App\Service\File\Office\EditedFileMarks;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * File Storage Service.
 *
 * Handles file uploads, storage, and management.
 * Creates organized directory structure (under var/uploads):
 * {last2}/{prev3}/{paddedUserId}/{year}/{month}/
 */
final readonly class FileStorageService
{
    public const MAX_FILE_SIZE = 128 * 1024 * 1024; // 128 MB

    /**
     * Maximum file size for a single upload, in bytes.
     */
    public static function getMaxFileSize(): int
    {
        return self::MAX_FILE_SIZE;
    }

    /**
     * Allowed file extensions for uploads (lowercase, no leading dot).
     *
     * @return list<string>
     */
    public static function getAllowedExtensions(): array
    {
        return FileTypes::storedExtensions();
    }

    public static function skipsExtraction(string $extension): bool
    {
        return FileTypes::isStoreOnly($extension);
    }

    public function __construct(
        private string $uploadDir,
        private LoggerInterface $logger,
        private UserUploadPathBuilder $userUploadPathBuilder,
        private ThumbnailService $thumbnailService,
        private HeicConverter $heicConverter,
        private ?MailFilesConfig $mailFiles = null,
    ) {
    }

    /**
     * What this server accepts now: the base list, plus `.eml` and `.msg`
     * while mails as files are switched on.
     *
     * @return list<string>
     */
    public function allowedExtensions(): array
    {
        return true === $this->mailFiles?->isEnabled()
            ? [...FileTypes::storedExtensions(), ...FileTypes::mailExtensions()]
            : FileTypes::storedExtensions();
    }

    /**
     * Store uploaded file.
     *
     * HEIC/HEIF photos are transcoded to JPEG on store; on success the result
     * reports the final stored `extension`, a `display_name` whose extension
     * matches the stored file, and `converted_from` (the original extension, or
     * null when no transcoding happened).
     *
     * @param UploadedFile $file   Uploaded file
     * @param int          $userId User ID
     *
     * @return array{success: bool, path: string, size: int, mime: string, extension?: string, original_extension?: string, display_name?: string, converted_from?: string|null, error: string|null, code?: string, error_detail?: string}
     */
    public function storeUploadedFile(UploadedFile $file, int $userId): array
    {
        // Validate file
        $validation = $this->validateFile($file);
        if (!$validation['valid']) {
            return self::notStored((string) $validation['error'], $validation['code'] ?? null);
        }

        try {
            // FrankenPHP compatibility: Check if file exists first
            $tempPath = $file->getPathname();
            $tempExists = file_exists($tempPath);
            $fileSize = $file->getSize();

            $this->logger->info('FileStorage: Starting file store', [
                'temp_path' => $tempPath,
                'temp_exists' => $tempExists,
                'isValid' => $tempExists, // FrankenPHP workaround
                'original_name' => $file->getClientOriginalName(),
                'size' => $fileSize,
            ]);

            // Check for cloud-only files (Dropbox, iCloud, OneDrive, etc.)
            // On Mac, these services use placeholder files with 0 bytes until downloaded
            if (0 === $fileSize || ($tempExists && 0 === filesize($tempPath))) {
                $this->logger->warning('FileStorage: Empty file detected (likely cloud-only)', [
                    'original_name' => $file->getClientOriginalName(),
                    'temp_path' => $tempPath,
                ]);

                return self::notStored('File appears to be empty. If using Dropbox, iCloud, or OneDrive, please download the file locally first before uploading (right-click → "Make available offline" or similar).', UploadRefusal::EMPTY);
            }

            // Skip isValid() check for FrankenPHP compatibility
            // FrankenPHP may delete temp files immediately, so we use getContent() instead

            $originalName = $file->getClientOriginalName();
            $originalExtension = strtolower($file->getClientOriginalExtension());

            // Generate storage path: {last2}/{prev3}/{paddedUserId}/{year}/{month}/{filename}
            $relativePath = $this->generateStoragePath($userId, $originalName);

            $content = $file->getContent();
            $mime = $file->getMimeType() ?? 'application/octet-stream';
            $finalExtension = $originalExtension;
            $convertedFrom = null;

            // Transcode Apple HEIC/HEIF photos to JPEG: browsers can't render
            // HEIC and the hosted vision providers reject it. Everything stored
            // downstream is a normal JPEG, so display, RAG, and vision all work.
            if ($this->heicConverter->isHeic($originalExtension, $mime)) {
                $heicError = null;
                $jpeg = $this->heicConverter->convertBlobToJpeg($content, $heicError);
                if (null === $jpeg) {
                    return self::notStored($this->heicConverter->failureMessage($heicError), null, 'HEIC decode failed: '.($heicError ?? 'unknown error'));
                }

                $content = $jpeg;
                $mime = 'image/jpeg';
                $finalExtension = 'jpg';
                $convertedFrom = $originalExtension;
                // Swap the stored file's extension so it is served as a JPEG.
                $relativePath = preg_replace('/\.[^.\/]+$/', '.jpg', $relativePath) ?? $relativePath;
            }

            $absolutePath = $this->uploadDir.'/'.$relativePath;

            // Create directory if not exists
            $dir = dirname($absolutePath);
            if (!is_dir($dir)) {
                if (!mkdir($dir, 0775, true)) {
                    $this->logger->error('FileStorage: Failed to create directory', ['dir' => $dir]);

                    return self::notStored('Failed to create storage directory');
                }
            }

            // FrankenPHP workaround: Always use getContent() instead of move()
            // This is necessary because FrankenPHP deletes temp files immediately
            $this->logger->info('FileStorage: Using stream copy for FrankenPHP compatibility');
            if (!file_put_contents($absolutePath, $content)) {
                throw new \RuntimeException('Failed to write file content to '.$absolutePath);
            }

            $this->logger->info('FileStorage: File stored successfully', [
                'user_id' => $userId,
                'path' => $relativePath,
                'size' => filesize($absolutePath),
                'mime' => $mime,
                'converted_from' => $convertedFrom,
            ]);

            // The user-facing name keeps the original basename but reflects the
            // stored extension (e.g. "IMG_1234.heic" -> "IMG_1234.jpg").
            $displayName = null !== $convertedFrom
                ? pathinfo($originalName, PATHINFO_FILENAME).'.'.$finalExtension
                : $originalName;

            return [
                'success' => true,
                'path' => $relativePath,
                'size' => filesize($absolutePath),
                'mime' => $mime,
                'extension' => $finalExtension,
                'original_extension' => $originalExtension,
                'display_name' => $displayName,
                'converted_from' => $convertedFrom,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('FileStorage: Failed to store file', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            // The exception can name a path on this server: only an administrator reads it.
            return self::notStored('Failed to store file', null, $e->getMessage());
        }
    }

    /**
     * A file that was not stored: the sentence, the code the app says in the
     * person's language where the reason is one of {@see UploadRefusal}, and
     * what only an administrator may read.
     *
     * @return array{success: false, path: '', size: 0, mime: '', error: string, code?: string, error_detail?: string}
     */
    private static function notStored(string $error, ?string $code = null, ?string $detail = null): array
    {
        $result = ['success' => false, 'path' => '', 'size' => 0, 'mime' => '', 'error' => $error];
        if (null !== $code) {
            $result['code'] = $code;
        }
        if (null !== $detail) {
            $result['error_detail'] = $detail;
        }

        return $result;
    }

    /**
     * Validate uploaded file.
     */
    private function validateFile(UploadedFile $file): array
    {
        // A file PHP itself did not take has no body on this server to measure,
        // so its reason comes first. Above PHP's own limit it is too large.
        if (UPLOAD_ERR_OK !== $file->getError()) {
            $error = 'File upload error: '.$this->getUploadErrorMessage($file->getError());
            $tooLarge = \in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);

            return $tooLarge ? ['valid' => false, 'error' => $error, 'code' => UploadRefusal::TOO_LARGE] : ['valid' => false, 'error' => $error];
        }

        // Check file size
        if ($file->getSize() > self::MAX_FILE_SIZE) {
            return [
                'valid' => false,
                'error' => 'File too large. Maximum size is '.(self::MAX_FILE_SIZE / 1024 / 1024).' MB',
                'code' => UploadRefusal::TOO_LARGE,
            ];
        }

        // Check extension
        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = $this->allowedExtensions();
        if (!in_array($extension, $allowed, true)) {
            return [
                'valid' => false,
                'error' => 'File type not allowed. Allowed: '.implode(', ', $allowed),
                'code' => UploadRefusal::TYPE,
            ];
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * Store raw string content as a file under the user's upload tree.
     *
     * Used by generators that produce content in memory (e.g. .ics calendar
     * files) rather than from an UploadedFile. Returns the same shape as
     * {@see storeUploadedFile}.
     *
     * @return array{success: bool, path: string, size: int, mime: string, error: string|null}
     */
    public function storeRawContent(string $content, int $userId, string $filename, string $mimeType): array
    {
        try {
            $relativePath = $this->generateStoragePath($userId, $filename);
            $absolutePath = $this->uploadDir.'/'.$relativePath;

            $dir = dirname($absolutePath);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                $this->logger->error('FileStorage: Failed to create directory for raw content', ['dir' => $dir]);

                return ['success' => false, 'path' => '', 'size' => 0, 'mime' => '', 'error' => 'Failed to create directory'];
            }

            $bytes = file_put_contents($absolutePath, $content);
            if (false === $bytes) {
                return ['success' => false, 'path' => '', 'size' => 0, 'mime' => '', 'error' => 'Failed to write file'];
            }

            return ['success' => true, 'path' => $relativePath, 'size' => $bytes, 'mime' => $mimeType, 'error' => null];
        } catch (\Throwable $e) {
            $this->logger->error('FileStorage: storeRawContent failed', ['error' => $e->getMessage()]);

            return ['success' => false, 'path' => '', 'size' => 0, 'mime' => '', 'error' => 'Storage failed'];
        }
    }

    /**
     * Generate storage path with timestamp and sanitized filename.
     */
    private function generateStoragePath(int $userId, string $originalFilename): string
    {
        $year = date('Y');
        $month = date('m');
        $timestamp = time();

        // Sanitize filename: keep only alphanumeric, dots, hyphens, underscores
        $sanitized = preg_replace('/[^a-zA-Z0-9._-]/', '_', $originalFilename);
        $sanitized = preg_replace('/_+/', '_', $sanitized);

        // Timestamp plus a short random suffix: two same-named files in one
        // second must not share a path (inbound email can post duplicates).
        $extension = pathinfo($sanitized, PATHINFO_EXTENSION);
        $basename = pathinfo($sanitized, PATHINFO_FILENAME);
        $filename = $basename.'_'.$timestamp.'_'.bin2hex(random_bytes(4)).'.'.$extension;

        $userBase = $this->userUploadPathBuilder->buildUserBaseRelativePath($userId);

        return $userBase.'/'.$year.'/'.$month.'/'.$filename;
    }

    /**
     * Get absolute path from relative path.
     */
    public function getAbsolutePath(string $relativePath): string
    {
        return $this->uploadDir.'/'.ltrim($relativePath, '/');
    }

    /**
     * Get absolute base directory path for a user (without year/month/filename).
     */
    public function getUserBaseAbsolutePath(int $userId): string
    {
        $relative = $this->userUploadPathBuilder->buildUserBaseRelativePath($userId);

        return $this->getAbsolutePath($relative);
    }

    /**
     * Check if file exists.
     */
    public function fileExists(string $relativePath): bool
    {
        return is_file($this->getAbsolutePath($relativePath));
    }

    /**
     * Delete file and its associated thumbnail (if any).
     */
    public function deleteFile(string $relativePath): bool
    {
        $absolutePath = $this->getAbsolutePath($relativePath);

        // They hold the text of the file, also of one whose binary was not kept.
        foreach ([...IndexSpool::relativePaths($relativePath), EditedFileMarks::relativePath($relativePath)] as $rest) {
            @unlink($this->getAbsolutePath($rest));
        }
        FileHelper::dropBeside($absolutePath);
        if (!is_file($absolutePath)) {
            return false;
        }

        $this->thumbnailService->deleteThumbnail($relativePath);
        foreach (DocumentExportService::cachedRelativePaths($relativePath) as $exportRelative) {
            $exportAbsolute = $this->getAbsolutePath($exportRelative);
            if (is_file($exportAbsolute)) {
                @unlink($exportAbsolute);
            }
        }

        return @unlink($absolutePath);
    }

    /**
     * Get upload error message.
     */
    private function getUploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize directive',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE directive',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
            UPLOAD_ERR_EXTENSION => 'File upload stopped by extension',
            default => 'Unknown upload error',
        };
    }
}
