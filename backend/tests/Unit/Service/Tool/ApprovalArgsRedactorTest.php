<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Service\Tool\ApprovalArgsRedactor;
use PHPUnit\Framework\TestCase;

final class ApprovalArgsRedactorTest extends TestCase
{
    public function testDropsTokenLikeKeysAndCredentialValues(): void
    {
        $redactor = new ApprovalArgsRedactor();
        $redacted = $redactor->redact([
            'title' => 'Reset password',
            'token' => 'abc',
            'api_secret' => 'nope',
            'authorization' => 'Bearer xyz',
            'nested' => ['password' => 'x', 'ok' => 1],
        ]);
        $this->assertSame(['title' => 'Reset password', 'nested' => ['ok' => 1]], $redacted);
        $preview = $redactor->preview('Create ticket', ['token' => 'abc', 'title' => 'Hello']);
        $this->assertStringContainsString('Create ticket', $preview);
        $this->assertStringNotContainsString('abc', $preview);
    }

    public function testMasksCredentialLookingValuesButKeepsProse(): void
    {
        $redactor = new ApprovalArgsRedactor();
        $redacted = $redactor->redact([
            'header' => 'Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig',
            'key' => 'sk_live_'.str_repeat('a', 40),
            'body' => 'Please reset the password for user 42 and send the token by mail.',
            'count' => 3,
        ]);
        $this->assertSame(ApprovalArgsRedactor::MASK, $redacted['header']);
        $this->assertSame(ApprovalArgsRedactor::MASK, $redacted['key']);
        $this->assertSame('Please reset the password for user 42 and send the token by mail.', $redacted['body']);
        $this->assertSame(3, $redacted['count']);
    }

    public function testThePreviewShowsAListSuchAsTheRecipients(): void
    {
        $preview = (new ApprovalArgsRedactor())->preview('Send mail', [
            'to' => ['anna@example.com', 'ben@example.org'],
            'subject' => 'Offer',
            'nested' => [['a' => 1]],
            'header' => ['Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig'],
        ]);

        $this->assertSame('Send mail — to: anna@example.com, ben@example.org, subject: Offer, header: '.ApprovalArgsRedactor::MASK, $preview);
    }

    public function testThePreviewDropsFileNumbersNextToTheirNames(): void
    {
        $preview = (new ApprovalArgsRedactor())->preview('save_to_folder', [
            'files' => 'report.pdf, film.mp4',
            'destination' => 'nextcloud',
            'file_ids' => [111, 112],
        ]);

        self::assertSame('save_to_folder — files: report.pdf, film.mp4, destination: nextcloud', $preview);
    }

    public function testThePreviewKeepsFileNumbersWithoutNames(): void
    {
        $preview = (new ApprovalArgsRedactor())->preview('share_link', ['file_id' => 97, 'days' => 7]);

        self::assertSame('share_link — file_id: 97, days: 7', $preview);
    }

    public function testALongFileNameIsShownAndNotTakenForAToken(): void
    {
        $preview = (new ApprovalArgsRedactor())->preview('share_link', ['file' => 'Quarterly_Report_2026_final_v2.docx', 'file_id' => 97]);

        self::assertSame('share_link — file: Quarterly_Report_2026_final_v2.docx', $preview);
    }

    public function testAMaskedNameKeepsTheFileNumberSoTheCardStillSaysWhichFile(): void
    {
        $preview = (new ApprovalArgsRedactor())->preview('share_link', ['file' => str_repeat('a1B2', 10), 'file_id' => 97]);

        self::assertSame('share_link — file: '.ApprovalArgsRedactor::MASK.', file_id: 97', $preview);
    }
}
