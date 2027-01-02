<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Service\File\FileFailure;
use App\Service\File\Mail\ParsedMail;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** A chat that reads the file changes its status, so the status does not say it. */
    public function testADocumentThatWaitsForItsFirstTextIsToldByItsCode(): void
    {
        $file = (new File())->setStatus('processed');

        self::assertTrue(FileFailure::isEmptyDocument($file->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::EMPTY_DOCUMENT)));
        self::assertFalse(FileFailure::isEmptyDocument($file->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::NO_TEXT)));
        self::assertFalse(FileFailure::isEmptyDocument($file->setVectorState(File::VECTOR_STATE_NONE)), 'Any other state drops the code.');
    }

    /**
     * @param string|null $blocked what the reader of web pages says, null for a page that did not answer
     */
    #[DataProvider('unreadPages')]
    public function testAPageSaysWhatThePersonCanDo(?string $blocked, string $code): void
    {
        self::assertSame($code, FileFailure::ofPage($blocked));
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function unreadPages(): iterable
    {
        yield 'a login' => ['login_wall', FileFailure::PAGE_LOGIN];
        yield 'no programs wanted' => ['bot_blocked', FileFailure::PAGE_REFUSED];
        yield 'a file, not a page' => ['unsupported_content', FileFailure::PAGE_UNSUPPORTED];
        yield 'an empty page' => ['no_text', FileFailure::PAGE_NO_TEXT];
        yield 'an address inside the network' => ['blocked_address', FileFailure::PAGE_UNREACHABLE];
        yield 'going in circles' => ['redirect_loop', FileFailure::PAGE_UNREACHABLE];
        yield 'no answer, or an error' => [null, FileFailure::PAGE_UNREACHABLE];
    }
}
