<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Service\File\Mail\ParsedMail;

/**
 * Why a file could not be read, as the short code stored in `BFILES.BFAILURE`.
 * The Files page says it in the user's language (`files.failure.<code>`).
 */
final class FileFailure
{
    public const MAIL_NO_READER = 'mail_no_reader';
    public const MAIL_ENCRYPTED = 'mail_encrypted';
    public const MAIL_UNREADABLE = 'mail_unreadable';
    public const NO_TEXT = 'no_text';
    public const NO_SPEECH = 'no_speech';
    public const PAGE_LOGIN = 'page_login';
    public const PAGE_REFUSED = 'page_refused';
    public const PAGE_UNSUPPORTED = 'page_unsupported';
    public const PAGE_NO_TEXT = 'page_no_text';
    public const PAGE_UNREACHABLE = 'page_unreachable';
    public const STORAGE_FULL = 'storage_full';
    /** The text was there, but it could not be stored or made searchable. */
    public const NOT_SAVED = 'not_saved';
    /** Reading stopped before it was done; nothing says the file is at fault. */
    public const INTERRUPTED = 'interrupted';
    /** The file holds more text than this server can take into memory. */
    public const TOO_MUCH_TEXT = 'too_much_text';
    /** The row is there, the stored file is not: reading it again cannot help. */
    public const FILE_MISSING = 'file_missing';
    /** A document that was read and holds no text, new or emptied in the office editor: nothing went wrong. */
    public const EMPTY_DOCUMENT = 'empty_document';

    private const PAGE = [
        'login_wall' => self::PAGE_LOGIN,
        'bot_blocked' => self::PAGE_REFUSED,
        'unsupported_content' => self::PAGE_UNSUPPORTED,
        'no_text' => self::PAGE_NO_TEXT,
    ];

    private const MAIL = [
        ParsedMail::NO_TIKA => self::MAIL_NO_READER,
        ParsedMail::ENCRYPTED => self::MAIL_ENCRYPTED,
        ParsedMail::UNREADABLE => self::MAIL_UNREADABLE,
    ];

    /**
     * @param string|null $reason the sentence the reader gave, if any
     * @param bool        $media  a recording, whose empty read means no speech
     */
    public static function of(?string $reason, bool $media): string
    {
        return self::MAIL[$reason ?? ''] ?? ($media ? self::NO_SPEECH : self::NO_TEXT);
    }

    /**
     * The file waits for its first text. Whatever a chat did to its status
     * since, there is nothing to read in it and nothing went wrong.
     */
    public static function isEmptyDocument(File $file): bool
    {
        return File::VECTOR_STATE_FAILED === $file->getVectorState() && self::EMPTY_DOCUMENT === $file->getFailure();
    }

    public static function ofError(\Throwable $e): string
    {
        return $e instanceof TextTooLarge ? self::TOO_MUCH_TEXT : self::INTERRUPTED;
    }

    /**
     * @param string|null $blocked {@see \App\Service\Research\UrlContentResult::$blockedReason}
     */
    public static function ofPage(?string $blocked): string
    {
        return self::PAGE[$blocked ?? ''] ?? self::PAGE_UNREACHABLE;
    }
}
