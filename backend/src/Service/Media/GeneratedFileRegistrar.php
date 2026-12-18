<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\Project\File\ProjectFileIntake;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Registers a generated media/document file that a handler already wrote to
 * the upload directory as a {@see File} entity, so callers can attach it to a
 * Message via the Message<->File relation — the only channel that history
 * endpoints serialize (`getFiles()`) and download routes authorize against.
 */
final readonly class GeneratedFileRegistrar
{
    /** Files of one second that get a number before the name is left as it is. */
    private const MAX_SAME_NAME = 20;

    /** One name is given out at a time per user: `{prefix}{user id}`. */
    public const NAME_LOCK_PREFIX = 'generated-file-name-';

    /** Longer than looking up a free name and storing the row ever takes; a crashed holder frees the name after it. */
    private const NAME_LOCK_SECONDS = 30.0;

    /** `media_{user}_{provider}_{unix time}`: the name a media handler gives a file it stored. */
    private const MACHINE_NAME = '/^media_\d+_[a-z0-9]+_\d{10}\.[a-z0-9]+$/i';

    public function __construct(
        private FileRepository $files,
        private LoggerInterface $logger,
        private string $uploadDir,
        private ?DocumentThumbnailDispatcher $documentThumbnailDispatcher = null,
        private ?ProjectFileIntake $projectFiles = null,
        private ?LockFactory $locks = null,
    ) {
    }

    /**
     * @param string|null $relativePath path relative to the upload dir (handler metadata `local_path`)
     * @param string      $type         handler media type (`audio`/`image`/`video`/...); falls back to the file extension
     * @param int|null    $messageId    originating BMESSAGES.BID, for "jump to chat" (03_file-management.md §3.1)
     * @param string|null $provider     generating provider/model, for the Generated gallery
     * @param bool        $ephemeral    incognito-session artefact: hidden from listings, deleted after the session
     * @param string|null $fileText     optional searchable body (e.g. TTS source script — #1251). Prefer this over
     *                                  later Tika/Whisper extraction for generated audio.
     * @param string|null $model        the model that made the file, as Files and the content credentials name it
     *                                  ({@see ContentCredentialsMark::modelLabel()}); set before the row is stored,
     *                                  so the AI mark signs with it
     */
    public function register(int $userId, ?string $relativePath, string $type, ?int $messageId = null, ?string $provider = null, bool $ephemeral = false, ?string $fileText = null, ?string $model = null): ?File
    {
        if (null === $relativePath || '' === $relativePath) {
            return null;
        }

        // Normalise a stored display URL down to the upload-dir-relative path
        // BFILES.BFILEPATH expects. Some callers (and legacy BMESSAGES rows)
        // persist the public "/api/v1/files/uploads/<rel>" serve URL instead of
        // the raw relative path; storing that verbatim would break the file
        // list/serve/thumb routes which resolve uploadDir + relative path.
        $relativePath = $this->normalizeRelativePath($relativePath);

        // A generated artefact whose "path" is actually an inlined data: URI
        // (legacy rows stored the full base64 image in the path column) cannot
        // become a file row: it has no on-disk location and would overflow
        // BFILEPATH (varchar 255) with a "Data too long" error that closes the
        // EntityManager and aborts the whole batch. Skip it safely instead.
        if (str_starts_with($relativePath, 'data:') || strlen($relativePath) > 255) {
            $this->logger->warning('GeneratedFileRegistrar: skipping unstorable generated path (data URI or over 255 chars)', [
                'length' => strlen($relativePath),
                'prefix' => substr($relativePath, 0, 32),
            ]);

            return null;
        }

        try {
            // Idempotency: never create a second BFILES row for the same
            // (user, path). Makes re-runs safe (backfill, reaper retries, the
            // inline + async media paths both reaching the same file).
            $existing = $this->files->findOneBy(['userId' => $userId, 'filePath' => $relativePath]);
            if ($existing instanceof File) {
                return $this->refreshed($existing, $messageId, $fileText);
            }

            $absolutePath = $this->uploadDir.'/'.$relativePath;
            $fileSize = is_file($absolutePath) ? (filesize($absolutePath) ?: 0) : 0;
            $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
            $fileType = '' !== $type ? $type : $extension;
            $originKind = $this->deriveOriginKind($fileType, $extension);

            $file = new File();
            $file->setUserId($userId);
            $file->setFilePath($relativePath);
            $file->setFileType($fileType);
            $stored = basename($relativePath);
            $shown = self::shownName($stored, $originKind, $extension, is_file($absolutePath) ? (filemtime($absolutePath) ?: null) : null);
            $file->setFileSize($fileSize);
            $file->setFileMime($this->mimeForExtension($extension));
            $file->setStatus('generated');
            // G1: every generated artefact becomes a first-class BFILES row so it
            // shows in the file manager's Generated gallery (03_file-management.md
            // §3.2), not just generated documents as before.
            $file->setSource('generated');
            $file->setOriginKind($originKind);
            $file->setMessageId($messageId);
            $file->setProvider($provider);
            if (null !== $model && '' !== trim($model)) {
                $file->setGeneratedModel(mb_substr(trim($model), 0, 96));
            }
            // Every generated artefact starts un-indexed; the user can add its
            // generation prompt to the knowledge base on demand from the file
            // manager ("Add prompt to knowledge base").
            $file->setVectorState(File::VECTOR_STATE_NONE);
            $file->setEphemeral($ephemeral);
            if (null !== $fileText && '' !== trim($fileText)) {
                $file->setFileText($fileText);
            }

            $this->saveUnderItsName($file, $stored, $shown);
            $this->documentThumbnailDispatcher?->dispatchIfNeeded($file);
            $this->projectFiles?->made($file, $messageId);

            return $file;
        } catch (\Throwable $e) {
            $this->logger->warning('GeneratedFileRegistrar: failed to register generated file', [
                'path' => $relativePath,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * A file that already has its row: fills the source text and the
     * originating message where they are still empty, so "Add to knowledge
     * base" can use the script (#1251) and the Generated gallery can jump to
     * the chat.
     */
    private function refreshed(File $existing, ?int $messageId, ?string $fileText): File
    {
        $dirty = false;
        if (null !== $fileText && '' !== trim($fileText) && '' === trim($existing->getFileText())) {
            $existing->setFileText($fileText);
            $dirty = true;
        }
        if (null !== $messageId && null === $existing->getMessageId()) {
            $existing->setMessageId($messageId);
            $dirty = true;
        }
        if ($dirty) {
            $this->files->save($existing);
        }
        $this->projectFiles?->made($existing, $messageId);

        return $existing;
    }

    /**
     * Reduce a stored media path to the upload-dir-relative form that
     * BFILES.BFILEPATH stores. Accepts an absolute public URL
     * (`https://host/api/v1/files/uploads/<rel>`) or the route-relative
     * `/api/v1/files/uploads/<rel>` display path and returns `<rel>`. A path
     * that is already relative is returned unchanged (minus any leading slash).
     */
    private function normalizeRelativePath(string $path): string
    {
        // Absolute public URL → keep only the path component.
        if (1 === preg_match('#^https?://[^/]+(/.*)$#i', $path, $m)) {
            $path = $m[1];
        }

        // Strip the serve-route prefix, with or without a leading slash.
        $stripped = preg_replace('#^/?api/v1/files/uploads/#', '', $path);
        $path = null === $stripped ? $path : $stripped;

        return ltrim($path, '/');
    }

    /**
     * The name the person sees. A stored media name is a machine name (a
     * provider, a clock, or the 128-bit token that keeps a public link
     * unguessable); it is shown as what the file is and when it was made, so
     * the token never shows in a list, a download or a mail attachment.
     *
     * @param int|null $madeAt when the file was written, as Unix time; null takes now
     */
    public static function shownName(string $stored, string $originKind, string $extension, ?int $madeAt = null): string
    {
        if (!PublicMediaName::isUnguessable($stored) && 1 !== preg_match(self::MACHINE_NAME, $stored)) {
            return $stored;
        }
        $kind = match ($originKind) {
            'image' => 'image',
            'video' => 'video',
            'audio' => 'speech',
            default => 'file',
        };

        return $kind.'_'.date('Y-m-d_H-i-s', $madeAt ?? time()).('' !== $extension ? '.'.$extension : '');
    }

    /**
     * Names the row and stores it. A name the file was given is kept as it
     * is; only a name made here can repeat by itself, so the free one is
     * looked up and the row stored while this user's name lock is held.
     * Without it two generations that finish together both find the same
     * name free and both take it.
     */
    private function saveUnderItsName(File $file, string $stored, string $shown): void
    {
        if ($shown === $stored) {
            $file->setFileName($shown);
            $this->files->save($file);

            return;
        }

        $lock = $this->nameLock($file->getUserId());
        try {
            $file->setFileName($this->freeName($file->getUserId(), $shown));
            $this->files->save($file);
        } finally {
            $this->releaseNameLock($lock);
        }
    }

    /** A lock that cannot be released runs out by itself; the stored row stays. */
    private function releaseNameLock(?LockInterface $lock): void
    {
        try {
            $lock?->release();
        } catch (\Throwable $e) {
            $this->logger->warning('GeneratedFileRegistrar: name lock not released, it runs out by itself', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Waits for this user's name lock. A lock store that cannot be reached
     * must not cost the person the file: the row is then stored without the
     * lock, and at worst two files of one second share a name.
     */
    private function nameLock(int $userId): ?LockInterface
    {
        if (null === $this->locks) {
            return null;
        }

        try {
            $lock = $this->locks->createLock(self::NAME_LOCK_PREFIX.$userId, self::NAME_LOCK_SECONDS);
            $lock->acquire(true);

            return $lock;
        } catch (\Throwable $e) {
            $this->logger->warning('GeneratedFileRegistrar: name lock unavailable, storing without it', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Two files made in the same second would share their shown name: in a
     * list, a mail or a folder nobody could tell them apart, and a folder
     * that overwrites would keep one. The later one gets a number.
     */
    private function freeName(int $userId, string $name): string
    {
        $dot = strrpos($name, '.');
        $stem = false === $dot ? $name : substr($name, 0, $dot);
        $extension = false === $dot ? '' : substr($name, $dot);
        $free = $name;
        for ($n = 2; $n <= self::MAX_SAME_NAME && $this->files->findOneBy(['userId' => $userId, 'fileName' => $free]) instanceof File; ++$n) {
            $free = $stem.'_'.$n.$extension;
        }

        return $free;
    }

    /**
     * Map a handler media type / extension to a generated origin kind
     * (one of {@see File::ORIGIN_KINDS}). Defaults to `document`.
     */
    private function deriveOriginKind(string $type, string $extension): string
    {
        $type = strtolower($type);
        if (in_array($type, File::ORIGIN_KINDS, true)) {
            return $type;
        }

        return match ($extension) {
            'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg' => 'image',
            'mp4', 'webm', 'mov', 'avi', 'mkv' => 'video',
            'mp3', 'wav', 'ogg', 'm4a' => 'audio',
            'ics' => 'calendar',
            default => 'document',
        };
    }

    private function mimeForExtension(string $extension): string
    {
        return match ($extension) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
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
            'ics' => 'text/calendar',
            default => 'application/octet-stream',
        };
    }
}
