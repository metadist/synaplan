<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Service\Tool\ApprovalArgsRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApprovalArgsRedactorTest extends TestCase
{
    public function testMasksWhatAFieldNamedLikeASecretHolds(): void
    {
        $redactor = new ApprovalArgsRedactor();
        $redacted = $redactor->redact([
            'title' => 'Reset password',
            'token' => 'abc',
            'api_secret' => 'nope',
            'authorization' => 'Bearer xyz',
            'nested' => ['password' => 'x', 'ok' => 1],
        ]);
        $mask = ApprovalArgsRedactor::MASK;
        $this->assertSame(['title' => 'Reset password', 'token' => $mask, 'api_secret' => $mask, 'authorization' => $mask, 'nested' => ['password' => $mask, 'ok' => 1]], $redacted);
        $preview = $redactor->preview('Create ticket', ['token' => 'abc', 'title' => 'Hello']);
        $this->assertStringContainsString('Create ticket', $preview);
        $this->assertStringNotContainsString('abc', $preview);
    }

    public function testMasksCredentialLookingValuesButKeepsProse(): void
    {
        $redactor = new ApprovalArgsRedactor();
        $redacted = $redactor->redact([
            'header' => 'Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig',
            'key' => 'sk_live_'.str_repeat('a1B2', 10),
            'body' => 'Please reset the password for user 42 and send the token by mail.',
            'count' => 3,
        ]);
        $this->assertSame(ApprovalArgsRedactor::MASK, $redacted['header']);
        $this->assertSame(ApprovalArgsRedactor::MASK, $redacted['key']);
        $this->assertSame('Please reset the password for user 42 and send the token by mail.', $redacted['body']);
        $this->assertSame(3, $redacted['count']);
    }

    #[DataProvider('readable')]
    public function testShowsWhatThePersonApproves(string $field, string $value): void
    {
        self::assertSame([$field => $value], (new ApprovalArgsRedactor())->redact([$field => $value]));
        self::assertSame([$field => [$value]], (new ApprovalArgsRedactor())->redact([$field => [$value]]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function readable(): iterable
    {
        yield 'a long word' => ['subject', 'Rechtsschutzversicherungsgesellschaften'];
        yield 'words joined by hyphens' => ['subject', 'Haftpflicht-Versicherungs-Vergleich-2026'];
        yield 'a path to a file' => ['path', '/Dokumente/2026/Rechnungen/Dezember/Kunde_v2.pdf'];
        yield 'a path to a folder' => ['folder', '/Dokumente/2026/Rechnungen/Dezember/'];
        yield 'a UUID' => ['record', '0f8fad5b-d9cb-469f-a165-70867728950e'];
        yield 'an identifier' => ['file_id', '1BxiMVs0XRA5nFMdKvBdBZjgmUUqptlbs74OgvE2upms'];
        yield 'an identifier in camel case' => ['folderId', '0123456789abcdef0123456789abcdef'];
        yield 'a subject that starts with "Token"' => ['subject', 'Token erneuern'];
        yield 'a subject with a comma after its second word' => ['subject', 'Token verlängern, bitte'];
        yield 'a subject that starts with "Basic"' => ['subject', 'Basic Paket buchen'];
    }

    #[DataProvider('credentials')]
    public function testMasksACredential(string $field, string $value): void
    {
        self::assertSame([$field => ApprovalArgsRedactor::MASK], (new ApprovalArgsRedactor())->redact([$field => $value]));
        self::assertSame([$field => [ApprovalArgsRedactor::MASK]], (new ApprovalArgsRedactor())->redact([$field => [$value]]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function credentials(): iterable
    {
        yield 'an opaque token' => ['value', str_repeat('a1B2', 10)];
        yield 'a hex key' => ['value', '0123456789abcdef0123456789abcdef'];
        yield 'a base32 secret' => ['value', 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'];
        yield 'base64 with slashes' => ['value', 'q83vEjRWeJ/A3+Wn7hkLmN0pQrStUv/xYz12=='];
        yield 'a signed token' => ['value', 'eyJhbGciOiJub25lIn0.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJl'];
        yield 'an auth scheme' => ['value', 'Basic dXNlcjpwYXNz'];
        yield 'an auth scheme in an identifier' => ['user_id', 'Bearer a1B2c3D4'];
        yield 'a scheme with a readable password' => ['value', 'Bearer changeme'];
        yield 'a scheme with a name and a password' => ['value', 'Basic admin:admin'];
        yield 'a session id' => ['session_id', str_repeat('a1B2', 10)];
        yield 'a session id that is a UUID' => ['sessionId', '0f8fad5b-d9cb-469f-a165-70867728950e'];
        yield 'a key that is a UUID' => ['key', '0f8fad5b-d9cb-469f-a165-70867728950e'];
        yield 'a service key in an identifier' => ['customer_id', 'sk_live_'.str_repeat('a1B2', 10)];
        yield 'a signed token in an identifier' => ['user_id', 'eyJhbGciOiJub25lIn0.eyJzdWIiOiJ0ZXN0In0.c2lnbmF0dXJl'];
        yield 'a recovery key of digits' => ['value', '123456-234567-345678-456789-567890'];
    }

    /** An MCP argument may be an object, so that an empty one stays `{}`. */
    public function testLooksIntoAnObjectAndKeepsAnEmptyOne(): void
    {
        $redacted = (new ApprovalArgsRedactor())->redact(['filter' => (object) ['password' => 'x', 'none' => new \stdClass()]]);

        self::assertSame('{"filter":{"password":"'.ApprovalArgsRedactor::MASK.'","none":{}}}', json_encode($redacted));
    }

    public function testThePreviewShowsAListSuchAsTheRecipients(): void
    {
        $preview = (new ApprovalArgsRedactor())->preview('Send mail', [
            'to' => ['anna@example.com', 'ben@example.org'],
            'subject' => 'Offer',
            'nested' => [['a' => 1]],
            'header' => ['Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig'],
        ]);

        $this->assertSame('Send mail — to: anna@example.com, ben@example.org, subject: Offer, header: '.ApprovalArgsRedactor::MASK.', …', $preview);
    }

    /** The card and the mail of an older app show the preview alone: it must not look complete. */
    public function testThePreviewSaysWhenTheCallWasGivenMore(): void
    {
        $redactor = new ApprovalArgsRedactor();

        self::assertSame('t — a: 1, b: 2, c: 3, d: 4, e: 5, f: 6, …', $redactor->preview('t', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'g' => 7]));
        self::assertSame('t — …', $redactor->preview('t', ['parent' => ['id' => 'p1']]));
        self::assertSame('t — a: 1, b: 2, c: 3, d: 4, e: 5, f: 6', $redactor->preview('t', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'none' => [], 'empty' => new \stdClass()]));
        self::assertSame('t', $redactor->preview('t', []));
        self::assertSame(['t — a: 1', 't', 't — a: x…'], array_map(ApprovalArgsRedactor::withoutMore(...), ['t — a: 1, …', 't — …', 't — a: x…']));
    }

    /** The headers of a request sign somebody in under more names than a field of a form does. */
    public function testMasksWhatSignsInAmongHeaders(): void
    {
        $mask = ApprovalArgsRedactor::MASK;
        self::assertSame([
            'headers' => ['Cookie' => $mask, 'X-Auth-Key' => $mask, 'Accept' => 'text/plain'],
            'request' => ['headers' => ['Authorization: '.$mask, 'Accept: text/plain'], 'extraHeaders' => [['name' => 'Cookie', 'value' => $mask]]],
            'http_headers' => "X-Session-Id: $mask\nAccept: text/plain",
            'session' => 'Planning',
            'header' => 'Session: Planning',
        ], (new ApprovalArgsRedactor())->redact([
            'headers' => ['Cookie' => 'sid=abc123; theme=dark', 'X-Auth-Key' => 'abc123def', 'Accept' => 'text/plain'],
            'request' => ['headers' => ['Authorization: Bearer abc', 'Accept: text/plain'], 'extraHeaders' => [['name' => 'Cookie', 'value' => 'sid=abc']]],
            'http_headers' => "X-Session-Id: abc\nAccept: text/plain",
            'session' => 'Planning',
            'header' => 'Session: Planning',
        ]));
    }

    public function testMasksTheValueNextToTheNameOfASecret(): void
    {
        $args = [
            'headers' => [['name' => 'X-Api-Key', 'value' => 'short'], ['key' => 'token', 'value' => ['a', 'b']], ['name' => 'Accept', 'value' => 'text/plain']],
            'row' => ['name' => 'Token erneuern', 'value' => 'morgen'],
        ];

        self::assertSame([
            'headers' => [['name' => 'X-Api-Key', 'value' => ApprovalArgsRedactor::MASK], ['key' => 'token', 'value' => ApprovalArgsRedactor::MASK], ['name' => 'Accept', 'value' => 'text/plain']],
            'row' => ['name' => 'Token erneuern', 'value' => 'morgen'],
        ], (new ApprovalArgsRedactor())->redact($args));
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
