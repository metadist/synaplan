<?php

declare(strict_types=1);

namespace App\Service\File;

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
}
