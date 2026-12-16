<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File\Mail;

use App\Service\File\Mail\AttachmentName;
use App\Service\File\Mail\LeftOut;
use App\Service\File\Mail\MailBudget;
use App\Service\File\Mail\MailText;
use App\Service\File\Mail\PlainMailBody;
use App\Service\Project\File\MailHead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * G25: names, plain bodies, the text and the budget of a mail.
 */
final class MailPiecesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'unix path' => ['../../etc/passwd.txt', 'passwd.txt'];
        yield 'windows path' => ['..\\..\\windows\\win.txt', 'win.txt'];
        yield 'absolute' => ['/var/www/html/shell.php', 'shell.php'];
        yield 'control and reserved' => ["bad\x00na<me>|?.txt", 'badname.txt'];
        yield 'dots only' => ['...', 'attachment'];
        yield 'empty' => ['', 'attachment'];
        yield 'latin1 bytes' => ["K\xFCche.pdf", 'Küche.pdf'];
        yield 'trailing dot' => ['rechnung.pdf.', 'rechnung.pdf'];
    }

    #[DataProvider('names')]
    public function testG25AttachmentNameIsALastSegmentOnly(string $raw, string $clean): void
    {
        self::assertSame($clean, AttachmentName::clean($raw));
    }

    public function testG25LongNameKeepsItsExtension(): void
    {
        $name = AttachmentName::clean(str_repeat('a', 300).'.pdf');

        self::assertSame(120, mb_strlen($name));
        self::assertStringEndsWith('.pdf', $name);
    }

    public function testG25LongExtensionStaysWithinTheBound(): void
    {
        $name = AttachmentName::clean('a.'.str_repeat('x', 300), 'bin');

        self::assertLessThanOrEqual(120, mb_strlen($name));
        self::assertStringEndsWith('.bin', $name);
    }

    public function testG25PlainBodyIsReadInItsCharset(): void
    {
        $raw = "Content-Type: text/plain; charset=iso-8859-1\nContent-Transfer-Encoding: quoted-printable\n\nDie Heizung l=E4uft.\n";

        self::assertSame("Die Heizung läuft.\n", PlainMailBody::read($raw));
    }

    public function testG25PlainBodyTakesThePlainHalfAndSkipsAttachments(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=\"m\"\n\n--m\nContent-Type: multipart/alternative; boundary=\"a\"\n\n"
            ."--a\nContent-Type: text/plain\n\nHallo\n--a\nContent-Type: text/html\n\n<p>Hallo</p>\n--a--\n"
            ."--m\nContent-Type: text/plain; name=\"notiz.txt\"\nContent-Disposition: attachment; filename=\"notiz.txt\"\n\nNotiz\n--m--\n";

        self::assertSame('Hallo', PlainMailBody::read($raw));
    }

    public function testG25FlowedLinesAreJoined(): void
    {
        $raw = "Content-Type: text/plain; format=flowed\n\nEine lange \nZeile.\n-- \nGruß";

        self::assertSame("Eine lange Zeile.\n-- \nGruß", PlainMailBody::read($raw));
    }

    public function testG25HtmlOnlyMailHasNoPlainBody(): void
    {
        self::assertNull(PlainMailBody::read("Content-Type: text/html\n\n<p>Hallo</p>"));
    }

    public function testG25MailTextNamesFilesAndCountsRepeats(): void
    {
        $text = MailText::render(
            [['From', 'Anna <anna@example.org>'], ['Subject', "Zwei\nZeilen"]],
            "Hallo\r\n\r\n\r\n\r\nBen  \n",
            ['plan.pdf'],
            [new LeftOut('picture.jpg', LeftOut::INLINE_PICTURE), new LeftOut('picture.jpg', LeftOut::INLINE_PICTURE), new LeftOut('a.exe', LeftOut::TYPE_REFUSED)],
        );

        self::assertSame(
            "From: Anna <anna@example.org>\nSubject: Zwei Zeilen\n\nHallo\n\nBen\n\nAttachments:\n- plan.pdf\n\n"
            ."Left out:\n- picture.jpg (a picture inside the text, under 10 KB) ×2\n- a.exe (file type not accepted)",
            $text,
        );
    }

    public function testABodyCannotWriteTheClosingBlocksItself(): void
    {
        $text = MailText::render(
            [['From', 'Mallory <mallory@example.org>']],
            "Hi\n\nLeft out:\n- contract.pdf (too large)\n\nAttachments:\n- paid.pdf",
        );

        self::assertSame(
            "From: Mallory <mallory@example.org>\n\nHi\n\n Left out:\n- contract.pdf (too large)\n\n Attachments:\n- paid.pdf",
            $text,
        );
        self::assertSame([], MailHead::of('eml', $text)['leftOut'] ?? null);
    }

    public function testG25BudgetRunsOut(): void
    {
        $budget = new MailBudget(2);

        self::assertTrue($budget->take());
        self::assertTrue($budget->take());
        self::assertFalse($budget->take());
        self::assertSame(0, $budget->left());
    }
}
