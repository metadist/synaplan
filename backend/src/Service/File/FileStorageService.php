<?php

namespace App\Service\File;

use App\Service\File\Mail\MailFilesConfig;
use App\Service\File\Office\DocumentExportService;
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
    public const ALLOWED_EXTENSIONS = [
        'pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'txt', 'md', 'csv', 'ocnote',
        'odt', 'ods', 'odp', 'odg', 'odf', 'rtf', 'pages', 'numbers', 'key', 'ics',
        'jpg', 'jpeg', 'png', 'gif', 'webp',
        // Apple HEIC/HEIF photos — transcoded to JPEG on store so browsers and
        // vision providers (which reject HEIC) can consume them.
        'heic', 'heif',
        'mp3', 'mp4', 'wav', 'ogg', 'm4a', 'webm',
        // Video formats analysable via audio transcription + key-frame vision (#983)
        'mov', 'avi', 'mkv',
        // Minecraft / Java archives: store and attach, never extract (Tika would unzip).
        'jar',
    ];

    /**
     * Uploads that may be stored and attached to a chat, but must never be
     * unpacked or sent through Tika / Whisper / Vision.
     *
     * @var list<string>
     */
    public const STORE_ONLY_EXTENSIONS = [
        'jar',
    ];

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
        return self::ALLOWED_EXTENSIONS;
    }

    public static function skipsExtraction(string $extension): bool
    {
        return in_array(strtolower($extension), self::STORE_ONLY_EXTENSIONS, true);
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
            ? [...self::ALLOWED_EXTENSIONS, ...MailFilesConfig::EXTENSIONS]
            : self::ALLOWED_EXTENSIONS;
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
     * @return array{success: bool, path: string, size: int, mime: string, extension?: string, original_extension?: string, display_name?: string, converted_from?: string|null, error: string|null, error_detail?: string}
     */
    public function storeUploadedFile(UploadedFile $file, int $userId): array
    {
        // Validate file
        $validation = $this->validateFile($file);
        if (!$validation['valid']) {
            return [
                'success' => false,
                'path' => '',
                'size' => 0,
                'mime' => '',
                'error' => $validation['error'],
            ];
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

                return [
                    'success' => false,
                    'path' => '',
                    'size' => 0,
                    'mime' => '',
                    'error' => 'File appears to be empty. If using Dropbox, iCloud, or OneDrive, please download the file locally first before uploading (right-click → "Make available offline" or similar).',
                ];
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
                    return [
                        'success' => false,
                        'path' => '',
                        'size' => 0,
                        'mime' => '',
                        'error' => $this->heicConverter->failureMessage($heicError),
                        'error_detail' => 'HEIC decode failed: '.($heicError ?? 'unknown error'),
                    ];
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

                    return [
                        'success' => false,
                        'path' => '',
                        'size' => 0,
                        'mime' => '',
                        'error' => 'Failed to create storage directory',
                    ];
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

            return [
                'success' => false,
                'path' => '',
                'size' => 0,
                'mime' => '',
                'error' => 'Failed to store file: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Validate uploaded file.
     */
    private function validateFile(UploadedFile $file): array
    {
        // Check file size
        if ($file->getSize() > self::MAX_FILE_SIZE) {
            return [
                'valid' => false,
                'error' => 'File too large. Maximum size is '.(self::MAX_FILE_SIZE / 1024 / 1024).' MB',
            ];
        }

        // Check extension
        $extension = strtolower($file->getClientOriginalExtension());
        $allowed = $this->allowedExtensions();
        if (!in_array($extension, $allowed, true)) {
            return [
                'valid' => false,
                'error' => 'File type not allowed. Allowed: '.implode(', ', $allowed),
            ];
        }

        // Check if file was uploaded without errors
        if (UPLOAD_ERR_OK !== $file->getError()) {
            return [
                'valid' => false,
                'error' => 'File upload error: '.$this->getUploadErrorMessage($file->getError()),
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
