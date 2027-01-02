<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Shared file utility methods.
 */
final class FileHelper
{
    /**
     * Default file permissions (readable by owner and group, not world-writable).
     */
    public const FILE_PERMS = 0664;

    /**
     * Default directory permissions (accessible by owner and group).
     */
    public const DIR_PERMS = 0775;

    /**
     * Default owner for uploaded files (www-data).
     */
    public const FILE_OWNER = 'www-data';

    /**
     * Default group for uploaded files (www-data).
     */
    public const FILE_GROUP = 'www-data';

    /**
     * The extension a stored file gets for its MIME type, the same on every
     * path that stores one: generated media, data URLs, WhatsApp downloads.
     * Curated rather than symfony/mime, whose first extension for audio/webm
     * is "weba".
     */
    private const EXTENSION_BY_MIME_TYPE = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/heif' => 'heic',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/3gpp' => '3gp',
        'audio/mpeg' => 'mp3',
        'audio/mp3' => 'mp3',
        'audio/wav' => 'wav',
        'audio/ogg' => 'ogg',
        'audio/mp4' => 'm4a',
        'audio/amr' => 'amr',
        'audio/opus' => 'opus',
        'audio/webm' => 'webm',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'text/markdown' => 'md',
    ];

    /**
     * Write content to file with proper permissions and ownership.
     *
     * For NFS environments, this also flushes the file to ensure it's
     * visible on other servers before returning.
     *
     * @param string $path    Absolute path to file
     * @param string $content File content
     *
     * @return int|false Number of bytes written or false on failure
     */
    public static function writeFile(string $path, string $content): int|false
    {
        $result = file_put_contents($path, $content);

        if (false !== $result) {
            // Set proper permissions and ownership
            self::setFilePermissions($path);

            // For NFS: flush filesystem caches to help propagation
            // clearstatcache ensures PHP doesn't cache stale info
            clearstatcache(true, $path);
        }

        return $result;
    }

    /**
     * The whole new content or, when something breaks off, still the old one.
     *
     * @param string $path Absolute path to a file in a folder that is there
     */
    public static function replaceFile(string $path, string $content): bool
    {
        return self::replaceBy($path, static fn (string $temporary): bool => strlen($content) === self::writeFile($temporary, $content));
    }

    /**
     * As {@see replaceFile()}, for whatever writes a file itself.
     *
     * The time of the last change goes up with every version, also with two in
     * one second: who reads the file tells by it whether it is still the same.
     *
     * Only for who holds the lock of the file: two at a time would write into
     * the same copy.
     *
     * @param string                 $path  Absolute path to a file in a folder that is there
     * @param callable(string): bool $write writes the new one to the path it gets
     */
    public static function replaceBy(string $path, callable $write): bool
    {
        if (!is_dir(dirname($path))) {
            return false;
        }
        $temporary = self::besidePath($path, 'new');
        @unlink($temporary);
        try {
            if (!$write($temporary)) {
                return false;
            }
            $before = self::stat($path)['mtime'] ?? 0;
            if ((self::stat($temporary)['mtime'] ?? 0) <= $before) {
                touch($temporary, $before + 1);
            }
            $isReplaced = rename($temporary, $path);
            clearstatcache(true, $path);

            return $isReplaced;
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * Where a copy of the file is while it is replaced. One process replaces
     * a file at a time. What one that was killed left there, the next one
     * overwrites, and it goes with the file ({@see dropBeside()}).
     *
     * @param 'new'|'old' $kind
     */
    public static function besidePath(string $path, string $kind): string
    {
        // The name of the file itself can fill what the storage takes.
        return sprintf('%s/.%s-%s', dirname($path), $kind, sha1(basename($path)));
    }

    public static function dropBeside(string $path): void
    {
        @unlink(self::besidePath($path, 'new'));
        @unlink(self::besidePath($path, 'old'));
    }

    /**
     * Tells two versions of a stored file apart without reading them, or null
     * when there is none. A new one is another file in the same place, so the
     * number of the file changes with it.
     */
    public static function versionStamp(string $path): ?string
    {
        $stat = self::stat($path);

        return null === $stat ? null : $stat['ino'].':'.$stat['mtime'].':'.$stat['size'];
    }

    /** @return array{ino: int, mtime: int, size: int}|null opened, not looked up: a node of a cluster may still know the version before */
    private static function stat(string $path): ?array
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        $stat = false === $handle ? false : fstat($handle);
        if (false !== $handle) {
            fclose($handle);
        }

        return false === $stat ? null : ['ino' => $stat['ino'], 'mtime' => $stat['mtime'], 'size' => $stat['size']];
    }

    /**
     * Set proper permissions and ownership on a file.
     *
     * @param string $path Absolute path to file
     */
    public static function setFilePermissions(string $path): void
    {
        // Set permissions (ignore errors - might be on a filesystem that doesn't support chmod)
        @chmod($path, self::FILE_PERMS);

        // Set ownership to www-data if we're running as root
        // This ensures files created in Docker containers are accessible
        if (0 === posix_getuid()) {
            @chown($path, self::FILE_OWNER);
            @chgrp($path, self::FILE_GROUP);
        }
    }

    /**
     * Set proper permissions and ownership on a directory.
     *
     * @param string $path Absolute path to directory
     */
    public static function setDirectoryPermissions(string $path): void
    {
        @chmod($path, self::DIR_PERMS);

        if (0 === posix_getuid()) {
            @chown($path, self::FILE_OWNER);
            @chgrp($path, self::FILE_GROUP);
        }
    }

    /**
     * Create directory with proper permissions and ownership.
     *
     * @param string $path      Directory path to create
     * @param bool   $recursive Create parent directories if needed
     *
     * @return bool True on success or if directory already exists
     */
    public static function createDirectory(string $path, bool $recursive = true): bool
    {
        if (is_dir($path)) {
            return true;
        }

        $result = @mkdir($path, self::DIR_PERMS, $recursive);

        if ($result) {
            // Ensure permissions and ownership are set
            self::setDirectoryPermissions($path);
        }

        return $result || is_dir($path);
    }

    /**
     * Ensure parent directory exists with proper permissions.
     *
     * @param string $filePath Path to file (directory will be created for dirname)
     *
     * @return bool True if directory exists or was created
     */
    public static function ensureParentDirectory(string $filePath): bool
    {
        return self::createDirectory(dirname($filePath));
    }

    /**
     * The extension for a MIME type; its parameters ("audio/ogg;
     * codecs=opus") are ignored. The caller names what an unmapped type gets.
     */
    public static function getExtensionFromMimeType(string $mimeType, string $fallback = 'bin'): string
    {
        return self::EXTENSION_BY_MIME_TYPE[trim(explode(';', $mimeType)[0])] ?? $fallback;
    }

    /**
     * Sanitize provider name for use in filenames.
     */
    public static function sanitizeProviderName(string $provider): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($provider)) ?: 'unknown';
    }

    /**
     * Extract public image URLs that appear in free text.
     *
     * Used to recognise an image a user references by link (e.g.
     * "make a video from https://…/photo.jpg") so it can be routed to
     * image-to-video / image-to-image. Only http(s) URLs whose path ends in a
     * known image extension are returned (query strings are tolerated, e.g.
     * `…/photo.jpeg?auto=compress`). Trailing sentence punctuation is trimmed so
     * "…/photo.jpg." resolves cleanly. Order is preserved and duplicates removed.
     *
     * @return list<string> public image URLs in first-seen order
     */
    public static function extractImageUrls(string $text): array
    {
        if ('' === trim($text)) {
            return [];
        }

        if (!preg_match_all('#https?://[^\s<>"\'\)\]]+#i', $text, $matches)) {
            return [];
        }

        $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $urls = [];

        foreach ($matches[0] as $url) {
            $url = rtrim($url, '.,;:!?');
            if ('' === $url) {
                continue;
            }

            $path = parse_url($url, \PHP_URL_PATH);
            if (!is_string($path) || '' === $path) {
                continue;
            }

            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (in_array($ext, $imageExtensions, true) && !in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * Check if MIME type is text-based (safe to store in DB).
     */
    public static function isTextBasedMimeType(string $mimeType): bool
    {
        if (str_starts_with($mimeType, 'text/')) {
            return true;
        }

        return in_array($mimeType, ['application/json', 'application/xml'], true);
    }

    /**
     * Redact query string from URL for safe logging.
     */
    public static function redactUrlForLogging(string $url): string
    {
        $parsed = parse_url($url);
        if (!$parsed || !isset($parsed['host'])) {
            return '[invalid-url]';
        }

        $result = ($parsed['scheme'] ?? 'https').'://'.$parsed['host'];
        if (isset($parsed['path'])) {
            $result .= $parsed['path'];
        }
        if (isset($parsed['query'])) {
            $result .= '?[redacted]';
        }

        return $result;
    }

    /**
     * Check if a file exists, with NFS cache refresh.
     *
     * NFS clients cache directory listings and file attributes. When a file is created
     * on one server, other servers may not see it immediately due to attribute caching.
     * This method forces a cache refresh by clearing PHP's stat cache and attempting
     * to directly open the file, which bypasses the NFS client's cached directory listing.
     *
     * Note: This method is for FILES only (not directories). Symlinks to files are followed.
     *
     * @param string $absolutePath Absolute path to the file
     *
     * @return bool True if file exists and is readable
     */
    public static function fileExistsNfs(string $absolutePath): bool
    {
        // Clear PHP's internal stat cache for this specific file
        clearstatcache(true, $absolutePath);

        // First try the standard check (works if cache is fresh)
        // Use is_file() instead of file_exists() for consistency - we only handle files,
        // not directories. is_file() returns true for files and symlinks to files.
        if (is_file($absolutePath)) {
            return true;
        }

        // NFS cache might be stale - try to open the file directly
        // This forces NFS to check the server for the file's existence
        // even if the directory listing is cached
        $handle = @fopen($absolutePath, 'rb');
        if (false !== $handle) {
            fclose($handle);

            return true;
        }

        return false;
    }

    /**
     * Validate and resolve a file path safely for NFS environments.
     *
     * This replaces realpath() which relies on cached directory listings that
     * may be stale on NFS. Instead, we manually validate the path components
     * and check if the file exists using NFS-aware methods.
     *
     * @param string $absolutePath Absolute path to validate
     * @param string $baseDir      Base directory the file must be within (security check)
     *
     * @return string|false Validated absolute path or false if invalid/not found
     */
    public static function resolvePathNfs(string $absolutePath, string $baseDir): string|false
    {
        // Normalize path separators and resolve . and ..
        $normalizedPath = self::normalizePath($absolutePath);
        $normalizedBase = self::normalizePath($baseDir);

        // Security: Ensure path is within base directory
        if (!str_starts_with($normalizedPath, $normalizedBase.'/') && $normalizedPath !== $normalizedBase) {
            return false;
        }

        // Check if file exists (with NFS cache refresh)
        if (!self::fileExistsNfs($normalizedPath)) {
            return false;
        }

        return $normalizedPath;
    }

    /**
     * Append an admin-only technical diagnostics block to a user-facing error.
     *
     * Mirrors the "Admin diagnostics (visible to you only)" convention used for
     * AI/TTS failures: regular users see only the friendly message, while an
     * admin additionally gets the raw technical reason to debug the failure.
     *
     * @param string      $message friendly, user-facing error message
     * @param bool        $isAdmin whether the current user is an admin
     * @param string|null $detail  technical reason (only shown to admins)
     */
    public static function withAdminDiagnostics(string $message, bool $isAdmin, ?string $detail): string
    {
        if (!$isAdmin || null === $detail || '' === trim($detail)) {
            return $message;
        }

        return $message
            ."\n\n**Admin diagnostics (visible to you only)**\n"
            ."```\n".trim($detail)."\n```";
    }

    /**
     * Map file extension to numeric type code for RAG vectorization.
     */
    public static function getFileTypeCode(string $extension): int
    {
        return match (strtolower($extension)) {
            'txt', 'md', 'csv', 'ocnote' => 0,
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif' => 1,
            'mp3', 'mp4', 'wav', 'ogg', 'm4a', 'webm' => 2,
            'pdf' => 3,
            'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt' => 4,
            default => 5,
        };
    }

    /**
     * Reduce a stored media path to the upload-dir-relative form BFILES holds.
     *
     * Node file descriptors and older BFILES rows carry the public serve URL
     * (`/api/v1/files/uploads/<rel>`, sometimes with scheme and host) instead of
     * the raw path, so prefixing the upload dir on top of it never resolves.
     *
     * Pure string work only: `..` segments survive on purpose and are rejected
     * later by {@see resolvePathNfs()} against the upload root.
     */
    public static function normalizeUploadRelativePath(string $path): string
    {
        if (1 === preg_match('#^https?://[^/]+(/.*)$#i', $path, $matches)) {
            $path = $matches[1];
        }

        $stripped = preg_replace('#^/?api/v1/files/uploads/#', '', $path);

        return ltrim($stripped ?? $path, '/');
    }

    /**
     * Normalize a path by resolving . and .. components.
     *
     * Unlike realpath(), this doesn't require the file to exist and doesn't
     * rely on NFS cached directory listings.
     *
     * @param string $path Path to normalize
     *
     * @return string Normalized path
     */
    public static function normalizePath(string $path): string
    {
        // Handle empty path
        if ('' === $path) {
            return '';
        }

        // Preserve leading slash for absolute paths
        $isAbsolute = '/' === $path[0];

        // Split path into components
        $parts = explode('/', $path);
        $normalized = [];

        foreach ($parts as $part) {
            if ('.' === $part || '' === $part) {
                // Skip current directory and empty parts
                continue;
            }
            if ('..' === $part) {
                // Go up one directory (if possible)
                if (count($normalized) > 0 && '..' !== end($normalized)) {
                    array_pop($normalized);
                } elseif (!$isAbsolute) {
                    $normalized[] = '..';
                }
            } else {
                $normalized[] = $part;
            }
        }

        $result = implode('/', $normalized);

        return $isAbsolute ? '/'.$result : $result;
    }
}
