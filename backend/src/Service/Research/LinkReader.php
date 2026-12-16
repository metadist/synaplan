<?php

declare(strict_types=1);

namespace App\Service\Research;

use App\Model\FileTypes;
use App\Service\Research\Run\Source\ResearchSourceReader;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads one link a person or a model asked for by name: a pasted link, a
 * `web_fetch` call, a `url_fetch` step.
 *
 * A web page goes through {@see UrlContentService::fetchForReading()}. A PDF
 * or Office file goes through {@see ResearchSourceReader}: downloaded with its
 * size and time cap, extracted on this server and never saved as the
 * person's file. The file type comes from the link's extension, or from the
 * server's `Content-Type` when the link has none. Search hits do not come
 * here; they keep the `WEB_SEARCH.READ_DOCUMENTS` switch.
 */
final readonly class LinkReader
{
    public function __construct(
        private UrlContentService $pages,
        private ?ResearchSourceReader $documents = null,
    ) {
    }

    /**
     * Starts the first hop of a page so several links load at once. A link
     * that names a document starts nothing: the document reader downloads it.
     */
    public function startReading(string $url): ?ResponseInterface
    {
        if (null !== $this->documents && ResearchSourceReader::isDocumentUrl($url)) {
            return null;
        }

        return $this->pages->startReading($url);
    }

    public function read(string $url, int $maxChars, ?int $userId, ?ResponseInterface $firstHop = null): UrlContentResult
    {
        if (null !== $this->documents && ResearchSourceReader::isDocumentUrl($url)) {
            return $this->document($this->documents, $url, $url, null, $maxChars, $userId);
        }

        $page = $this->pages->fetchForReading($url, $maxChars, $firstHop);
        $extension = 'unsupported_content' === $page->blockedReason ? FileTypes::researchExtensionForMime($page->contentType) : null;
        if (null === $this->documents || null === $extension) {
            return $page;
        }

        return $this->document($this->documents, $url, $page->finalUrl ?? $url, $extension, $maxChars, $userId);
    }

    /**
     * @param string      $from      where the page reader ended up after redirects and interstitials
     * @param string|null $extension null when `$from` ends in it
     */
    private function document(ResearchSourceReader $documents, string $url, string $from, ?string $extension, int $maxChars, ?int $userId): UrlContentResult
    {
        $read = $documents->read($from, false, $userId, min($maxChars, ResearchSourceReader::MAX_TEXT_CHARS), extension: $extension);
        $host = (string) parse_url($url, \PHP_URL_HOST);
        if ($read->blocked || '' === trim($read->text)) {
            $reason = '' !== $read->reason ? $read->reason : 'unreadable';

            return new UrlContentResult($url, '', '', $host, false, $reason, $from, $reason);
        }

        return new UrlContentResult($url, $read->text, self::fileName($from), $host, true, null, $from);
    }

    /** "…/reports/annual%202025.pdf" → "annual 2025.pdf": the title a document has. */
    private static function fileName(string $url): string
    {
        $name = rawurldecode(basename((string) parse_url($url, \PHP_URL_PATH)));

        return trim(str_replace(["\r", "\n"], ' ', $name));
    }
}
