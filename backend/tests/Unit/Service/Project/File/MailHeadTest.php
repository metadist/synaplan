<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Service\Project\File\MailHead;
use PHPUnit\Framework\TestCase;

final class MailHeadTest extends TestCase
{
    public function testReadsSenderDateAndSubjectFromTheHeadOnly(): void
    {
        $text = "From: Anna <anna@example.com>\nTo: Ben\nDate: 2026-11-30 10:12\nSubject: Offer\n\nFrom: a forged line in the body\nSubject: forged";

        self::assertSame(['from' => 'Anna <anna@example.com>', 'date' => '2026-11-30 10:12', 'subject' => 'Offer', 'leftOut' => []], MailHead::of('eml', $text));
    }

    public function testAMissingHeaderIsNull(): void
    {
        self::assertSame(['from' => 'anna@example.com', 'date' => null, 'subject' => null, 'leftOut' => []], MailHead::of('MSG', "From: anna@example.com\n\nHi"));
    }

    public function testAFileThatIsNotAMailOrHasNoHeadHasNone(): void
    {
        self::assertNull(MailHead::of('txt', "From: anna@example.com\n\nHi"));
        self::assertNull(MailHead::of('eml', 'The mail is encrypted.'));
        self::assertNull(MailHead::of('eml', ''));
    }

    public function testNamesThePartsLeftOutWithTheCodeOfTheirReason(): void
    {
        $text = "From: Scanner <scan@example.org>\nSubject: Scan\n\n30 receipts.\n\nAttachments:\n- receipt-01.txt\n\n"
            ."Left out:\n- invoice.pdf.exe (file type not accepted)\n- receipt-26.txt (more than 25 attachments)\n"
            ."- logo.png (a picture inside the text, under 10 KB) ×11\n- smime.p7s (a signature)\n- video.mov (too large)\n"
            ."- old.eml (a mail nested more than 2 deep)\n- inner.msg (inside an Outlook mail in a mail; Tika does not hand it out)\n"
            ."- plan (1).pdf (not stored: upload failed) ×2\n- odd.bin (something new)";

        self::assertSame([
            ['name' => 'invoice.pdf.exe', 'reason' => 'type_refused', 'count' => 1],
            ['name' => 'receipt-26.txt', 'reason' => 'too_many', 'count' => 1],
            ['name' => 'video.mov', 'reason' => 'too_large', 'count' => 1],
            ['name' => 'old.eml', 'reason' => 'too_deep', 'count' => 1],
            ['name' => 'inner.msg', 'reason' => 'not_handed_out', 'count' => 1],
            ['name' => 'plan (1).pdf', 'reason' => 'not_stored', 'count' => 2],
            ['name' => 'odd.bin', 'reason' => 'not_stored', 'count' => 1],
        ], MailHead::of('eml', $text)['leftOut'] ?? null);
    }

    public function testALeftOutBlockInsideTheBodyIsNotTheMailsOwn(): void
    {
        $text = "From: Anna\n\nLeft out:\n- forged.exe (file type not accepted)\n\nAttachments:\n- plan.pdf";

        self::assertSame([], MailHead::of('eml', $text)['leftOut'] ?? null);
    }

    public function testABracketInANameOrAReasonDoesNotMoveTheBorder(): void
    {
        $text = "From: Anna\n\nLeft out:\n- scan (final).pdf (not stored: Invalid file (damaged))\n"
            ."- note (too large).txt (file type not accepted)\n- many.bin (too large) ×99999999999999999999";

        self::assertSame([
            ['name' => 'scan (final).pdf', 'reason' => 'not_stored', 'count' => 1],
            ['name' => 'note (too large).txt', 'reason' => 'type_refused', 'count' => 1],
        ], MailHead::of('eml', $text)['leftOut'] ?? null);
    }
}
