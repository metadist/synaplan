<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File\Mail;

use App\Service\File\Mail\LeftOut;
use App\Service\File\Mail\MailPartPlanner;
use App\Service\File\Mail\ParsedMail;
use PHPUnit\Framework\TestCase;

/**
 * G25: the planner decides from Tika's answers alone. These trees are the
 * shapes the recorded corpus cannot show (an Outlook mail inside an Outlook
 * mail) or the edges of a rule.
 */
final class MailPartPlannerTest extends TestCase
{
    public function testG25RootThatIsNoMailIsUnreadable(): void
    {
        $plan = MailPartPlanner::plan([['Content-Type' => 'application/octet-stream']], [], 0, 2, 25);

        self::assertSame(ParsedMail::UNREADABLE, $plan->failure);
    }

    /**
     * Sent as message/rfc822, Tika calls any bytes a mail; one without a
     * single header and without parts is not one.
     */
    public function testG25MailWithoutHeadersAndPartsIsUnreadable(): void
    {
        $tree = [['Content-Type' => 'message/rfc822', 'X-TIKA:content' => "\n\n--\n\n"]];

        self::assertSame(ParsedMail::UNREADABLE, MailPartPlanner::plan($tree, [], 0, 2, 25)->failure);
    }

    public function testG25OneSealedPartAndNoTextIsEncrypted(): void
    {
        $tree = [
            self::root('message/rfc822', 'Geheim', "Geheim\n"),
            self::child('/smime.p7m', 'application/pkcs7-signature', 'smime.p7m'),
        ];

        self::assertSame(ParsedMail::ENCRYPTED, MailPartPlanner::plan($tree, [['name' => 'smime.p7m', 'size' => 900]], 0, 2, 25)->failure);
    }

    public function testG25OutlookMailInOutlookMailBecomesTextAndItsPartsAreNamed(): void
    {
        $inner = self::child('/Weitergeleitet', 'application/vnd.ms-outlook', '');
        $inner['dc:title'] = 'Angebot Dach';
        $inner['Message-From'] = 'Dachdecker';
        $inner['Message:From-Email'] = 'dach@example.org';
        $inner['X-TIKA:content'] = "Angebot Dach\n\nAngebot Dach\n\tFrom\n\tDachdecker\n\nDach neu decken, 12000 Euro.\n";
        $deep = self::child('/Weitergeleitet/angebot.pdf', 'application/pdf', 'angebot.pdf');
        $deep['X-TIKA:embedded_depth'] = '2';
        $tree = [self::root('application/vnd.ms-outlook', 'Fwd', "Fwd\n\nFwd\n\tFrom\n\tAnna\n\nSiehe unten.\n"), $inner, $deep];

        $plan = MailPartPlanner::plan($tree, [], 0, 2, 25);

        self::assertNull($plan->failure);
        self::assertSame('Siehe unten.', $plan->body);
        self::assertCount(1, $plan->parts);
        self::assertSame('Angebot Dach.txt', $plan->parts[0]->name);
        self::assertNull($plan->parts[0]->zipIndex);
        self::assertStringContainsString('From: Dachdecker <dach@example.org>', (string) $plan->parts[0]->text);
        self::assertStringContainsString('Dach neu decken, 12000 Euro.', (string) $plan->parts[0]->text);
        self::assertEquals([new LeftOut('angebot.pdf', LeftOut::OUTLOOK_NESTED)], $plan->leftOut);
    }

    public function testG25MailBeyondTheDepthLimitIsLeftOut(): void
    {
        $inner = self::child('/embedded-1', 'message/rfc822', '');
        $inner['dc:title'] = 'Original';
        $tree = [self::root('message/rfc822', 'Fwd', 'Fwd'), $inner];

        $plan = MailPartPlanner::plan($tree, [['name' => '0.eml', 'size' => 300]], 2, 2, 25);

        self::assertSame([], $plan->parts);
        self::assertEquals([new LeftOut('Original.eml', \sprintf(LeftOut::TOO_DEEP, 2))], $plan->leftOut);
    }

    public function testG25ZipEntriesMatchByNameNumberAndUuidPrefix(): void
    {
        $tree = [
            self::root('message/rfc822', 'Plan', "Plan\n\nText"),
            self::child('/plan.txt', 'text/plain', 'plan.txt'),
            self::child('/plan.txt', 'text/plain', 'plan.txt'),
            self::child('/embedded-4', 'text/calendar', ''),
        ];
        $zip = [
            ['name' => 'plan.txt', 'size' => 9],
            ['name' => '3.ics', 'size' => 200],
            ['name' => 'f5d0c602-1111-2222-3333-444455556666-plan.txt', 'size' => 9],
        ];

        $plan = MailPartPlanner::plan($tree, $zip, 0, 2, 25);

        self::assertSame([0, 2, 1], array_map(static fn ($p) => $p->zipIndex, $plan->parts));
        self::assertSame(['plan.txt', 'plan.txt', 'Plan.ics'], array_map(static fn ($p) => $p->name, $plan->parts));
    }

    public function testG25NameFromTheMailNeverCarriesAPath(): void
    {
        $tree = [
            self::root('message/rfc822', 'X', "X\n\nText"),
            self::child('/var/www/html/shell.txt', 'text/plain', '/var/www/html/shell.txt'),
        ];

        $plan = MailPartPlanner::plan($tree, [['name' => 'var/www/html/shell.txt', 'size' => 5]], 0, 2, 25);

        self::assertSame('shell.txt', $plan->parts[0]->name);
        self::assertSame(0, $plan->parts[0]->zipIndex);
    }

    public function testG25PartsBeyondTheLimitAreLeftOutInOrder(): void
    {
        $tree = [self::root('message/rfc822', 'Scan', "Scan\n\n3 Belege")];
        $zip = [];
        foreach ([1, 2, 3] as $n) {
            $tree[] = self::child("/b{$n}.txt", 'text/plain', "b{$n}.txt");
            $zip[] = ['name' => "b{$n}.txt", 'size' => 4];
        }

        $plan = MailPartPlanner::plan($tree, $zip, 0, 2, 2);

        self::assertSame(['b1.txt', 'b2.txt'], array_map(static fn ($p) => $p->name, $plan->parts));
        self::assertEquals([new LeftOut('b3.txt', \sprintf(LeftOut::TOO_MANY, 2))], $plan->leftOut);
    }

    public function testG25UnnamedSmallPictureIsALogoAndALargeOneIsKept(): void
    {
        $tree = [
            self::root('message/rfc822', 'News', "News\n\nText"),
            self::child('/embedded-1', 'image/png', ''),
            self::child('/embedded-2', 'image/png', ''),
        ];
        $zip = [['name' => '0.png', 'size' => 2000], ['name' => '1.png', 'size' => 50000]];

        $plan = MailPartPlanner::plan($tree, $zip, 0, 2, 25);

        self::assertEquals([new LeftOut('picture.png', LeftOut::INLINE_PICTURE)], $plan->leftOut);
        self::assertSame('picture.png', $plan->parts[0]->name);
        self::assertSame(1, $plan->parts[0]->zipIndex);
    }

    /**
     * @return array<string, mixed>
     */
    private static function root(string $type, string $title, string $content): array
    {
        return ['Content-Type' => $type, 'dc:title' => $title, 'Message-From' => 'Anna', 'X-TIKA:content' => $content];
    }

    /**
     * @return array<string, mixed>
     */
    private static function child(string $path, string $type, string $name): array
    {
        $child = ['Content-Type' => $type, 'X-TIKA:embedded_depth' => '1', 'X-TIKA:embedded_resource_path' => $path];
        if ('' !== $name) {
            $child['resourceName'] = $name;
        }

        return $child;
    }
}
