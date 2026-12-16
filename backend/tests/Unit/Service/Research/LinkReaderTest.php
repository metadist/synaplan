<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research;

use App\Service\Research\LinkReader;
use App\Service\Research\Run\Source\ResearchSourceReader;
use App\Service\Research\Run\Source\SourceRead;
use App\Service\Research\UrlContentService;
use App\Service\Security\FixtureHostResolver;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A link someone asked for by name: a page is read as a page, a PDF or an
 * Office file as its text (community issue 33).
 */
final class LinkReaderTest extends TestCase
{
    public function testAPdfLinkIsReadAsItsTextWithoutAPageRequest(): void
    {
        $url = 'https://docs.example.org/files/annual%20report.pdf';
        $documents = $this->createMock(ResearchSourceReader::class);
        $documents->expects(self::once())->method('read')
            ->with($url, false, 7, 5000)
            ->willReturn(new SourceRead($url, false, 'Revenue grew by 12 percent.', ''));
        $links = new LinkReader($this->pages([]), $documents);

        self::assertNull($links->startReading($url), 'the document reader downloads it, no page request starts');
        $result = $links->read($url, 5000, 7);

        self::assertTrue($result->success);
        self::assertSame('Revenue grew by 12 percent.', $result->extractedText);
        self::assertSame('annual report.pdf', $result->title);
        self::assertSame($url, $result->url);
    }

    public function testALinkWithoutAnExtensionThatServesAPdfIsReadAsAPdf(): void
    {
        $pages = $this->pages([
            'https://example.org/download?id=3' => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'https://cdn.example.org/get/3']]),
            'https://cdn.example.org/get/3' => new MockResponse('%PDF-1.7 ...', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/pdf; charset=binary']]),
        ]);
        $documents = $this->createMock(ResearchSourceReader::class);
        $documents->expects(self::once())->method('read')
            ->with('https://cdn.example.org/get/3', false, null, ResearchSourceReader::MAX_TEXT_CHARS, self::anything(), 'pdf')
            ->willReturn(new SourceRead('https://cdn.example.org/get/3', false, 'Dummy PDF file', ''));

        $result = (new LinkReader($pages, $documents))->read('https://example.org/download?id=3', \PHP_INT_MAX, null);

        self::assertTrue($result->success);
        self::assertSame('Dummy PDF file', $result->extractedText);
        self::assertSame('https://example.org/download?id=3', $result->url, 'the link the person gave stays the citation key');
        self::assertSame('https://cdn.example.org/get/3', $result->finalUrl);
    }

    public function testALinkWithoutAnExtensionThatServesAWordFileIsReadAsDocx(): void
    {
        $pages = $this->pages([
            'https://files.example.org/share/7' => new MockResponse("PK\x03\x04...", ['http_code' => 200, 'response_headers' => ['content-type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']]),
        ]);
        $documents = $this->createMock(ResearchSourceReader::class);
        $documents->expects(self::once())->method('read')
            ->with('https://files.example.org/share/7', false, 7, 5000, self::anything(), 'docx')
            ->willReturn(new SourceRead('https://files.example.org/share/7', false, 'Minutes of the board meeting.', ''));

        $result = (new LinkReader($pages, $documents))->read('https://files.example.org/share/7', 5000, 7);

        self::assertTrue($result->success);
        self::assertSame('Minutes of the board meeting.', $result->extractedText);
    }

    public function testAnImageStaysUnsupported(): void
    {
        $pages = $this->pages([
            'https://example.org/photo' => new MockResponse('PNG', ['http_code' => 200, 'response_headers' => ['content-type' => 'image/png']]),
        ]);
        $documents = $this->createMock(ResearchSourceReader::class);
        $documents->expects(self::never())->method('read');

        $result = (new LinkReader($pages, $documents))->read('https://example.org/photo', 5000, 7);

        self::assertFalse($result->success);
        self::assertSame('unsupported_content', $result->blockedReason);
        self::assertSame('image/png', $result->contentType);
    }

    public function testADocumentWithoutTextSaysSo(): void
    {
        $url = 'https://docs.example.org/scan.pdf';
        $documents = $this->createStub(ResearchSourceReader::class);
        $documents->method('read')->willReturn(new SourceRead($url, true, '', 'unreadable'));

        $result = (new LinkReader($this->pages([]), $documents))->read($url, 5000, 7);

        self::assertFalse($result->success);
        self::assertSame('unreadable', $result->blockedReason);
        self::assertSame('', $result->extractedText);
    }

    public function testAPrivateDocumentAddressKeepsItsOwnReason(): void
    {
        $url = 'http://10.0.0.5/internal.pdf';
        $documents = $this->createStub(ResearchSourceReader::class);
        $documents->method('read')->willReturn(new SourceRead($url, true, '', 'blocked_address'));

        $result = (new LinkReader($this->pages([]), $documents))->read($url, 5000, 7);

        self::assertFalse($result->success);
        self::assertSame('blocked_address', $result->blockedReason);
    }

    public function testWithoutADocumentReaderAPdfIsStillRefusedAsAFileType(): void
    {
        $pages = $this->pages([
            'https://docs.example.org/report.pdf' => new MockResponse('%PDF-1.7 ...', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/pdf']]),
        ]);

        $result = (new LinkReader($pages))->read('https://docs.example.org/report.pdf', 5000, 7);

        self::assertFalse($result->success);
        self::assertSame('unsupported_content', $result->blockedReason);
    }

    /**
     * @param array<string, MockResponse> $responses by URL; any other request fails the test
     */
    private function pages(array $responses): UrlContentService
    {
        $client = new MockHttpClient(static function (string $method, string $url) use ($responses): MockResponse {
            return $responses[$url] ?? self::fail('unexpected request to '.$url);
        });

        return new UrlContentService($client, new SsrfGuard(new FixtureHostResolver()), new NullLogger());
    }
}
