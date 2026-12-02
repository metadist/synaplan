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

        self::assertSame(['from' => 'Anna <anna@example.com>', 'date' => '2026-11-30 10:12', 'subject' => 'Offer'], MailHead::of('eml', $text));
    }

    public function testAMissingHeaderIsNull(): void
    {
        self::assertSame(['from' => 'anna@example.com', 'date' => null, 'subject' => null], MailHead::of('MSG', "From: anna@example.com\n\nHi"));
    }

    public function testAFileThatIsNotAMailOrHasNoHeadHasNone(): void
    {
        self::assertNull(MailHead::of('txt', "From: anna@example.com\n\nHi"));
        self::assertNull(MailHead::of('eml', 'The mail is encrypted.'));
        self::assertNull(MailHead::of('eml', ''));
    }
}
