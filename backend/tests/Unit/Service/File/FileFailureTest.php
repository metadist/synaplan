<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Service\File\FileFailure;
use App\Service\File\Mail\ParsedMail;
use PHPUnit\Framework\TestCase;

/**
 * A failed file keeps why it failed as a short code, so its row can say it in
 * the user's language long after the upload toast is gone.
 */
final class FileFailureTest extends TestCase
{
    public function testEachMailSentenceHasItsOwnCode(): void
    {
        self::assertSame(FileFailure::MAIL_NO_READER, FileFailure::of(ParsedMail::NO_TIKA, false));
        self::assertSame(FileFailure::MAIL_ENCRYPTED, FileFailure::of(ParsedMail::ENCRYPTED, false));
        self::assertSame(FileFailure::MAIL_UNREADABLE, FileFailure::of(ParsedMail::UNREADABLE, false));
    }

    public function testAnyOtherEmptyReadIsNoTextOrNoSpeech(): void
    {
        self::assertSame(FileFailure::NO_TEXT, FileFailure::of(null, false));
        self::assertSame(FileFailure::NO_TEXT, FileFailure::of('Something else.', false));
        self::assertSame(FileFailure::NO_SPEECH, FileFailure::of(null, true));
    }
}
