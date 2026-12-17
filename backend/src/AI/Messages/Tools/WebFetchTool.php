<?php

declare(strict_types=1);

namespace App\AI\Messages\Tools;

use App\Entity\User;
use App\Service\Context\CondensedText;
use App\Service\Context\ContextCondenser;
use App\Service\File\FileHelper;
use App\Service\Research\LinkReader;
use App\Service\Research\UrlContentResult;
use App\Service\Research\UrlContentService;
use App\Service\Tool\Execution\ToolLimits;
use Psr\Log\LoggerInterface;

/**
 * Synaplan reads one web page for a Messages-gateway model that cannot use
 * Anthropic's `web_fetch_*` server tool.
 *
 * The name matches the server tool, so a client that asked for `web_fetch`
 * still sees a page, and a PDF or Office file is read as its text
 * ({@see LinkReader}). Addresses {@see UrlContentService} refuses (private
 * networks, link-local, metadata hosts) come back as an error tool result
 * and are never requested twice.
 *
 * A page comes whole when it fits the room of the message's page budget
 * ({@see WebFetchBudget::textChars()}): a share of the answering model's
 * window and of what is left of the budget, at least
 * {@see ToolLimits::RESULT_CHARS}. A longer page is cut to that room by its
 * own words, so no later clamp cuts it in the middle of a sentence.
 */
final readonly class WebFetchTool
{
    public const NAME = 'web_fetch';

    /** The first line of a page that did not fit whole. The longer of the two sets the room it takes. */
    public const CUT_BY_FOCUS = '[Long page: the passages that match your focus follow word for word, the rest is left out. Read it again with another focus for other parts.]';
    public const CUT_NO_MATCH = '[Long page: no passage matched your focus. Its start and other parts follow word for word, the rest is left out. Read it again with other words for the part you need.]';
    public const CUT_PLAIN = '[Long page: its start and its end follow word for word, the middle is left out. Read it again with a focus to get the part you need.]';

    /** A focus is a few words; more is cut. */
    private const FOCUS_CHARS = 300;

    public const PAGE_LIMIT_MESSAGE = 'Page limit for this message reached. Answer from the pages you already read.';

    /**
     * The reader returns all the text of the page (its own response limit
     * still applies), so the focus picks from the whole page and a page that
     * fits its room is whole, not the first part of it.
     */
    private const WHOLE_PAGE = \PHP_INT_MAX;

    public function __construct(
        private LinkReader $links,
        private ContextCondenser $condenser,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function declaration(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Read one public web page and return its text, word for word, the whole page as far as it fits. Use it when a search result is not enough and the answer depends on what that page says. A page too long to fit whole: say in `focus` what you are looking for and the passages that match it are returned. Cite the URL you read.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'url' => [
                        'type' => 'string',
                        'description' => 'Absolute http or https URL of the page to read.',
                    ],
                    'focus' => [
                        'type' => 'string',
                        'description' => 'What you want to find on the page, in the words the page would use, such as "price delivery time" or "release date 4.2". Only a long page needs it.',
                    ],
                ],
                'required' => ['url'],
            ],
        ];
    }

    /**
     * Never throws. A blocked, failed or over-budget read is an error tool
     * result the model can recover from in the same turn. `url` is redacted
     * (no query string) because it ends up in logs and the usage ledger.
     *
     * @param array<string, mixed> $input
     *
     * @return array{text: string, isError: bool, url: string}
     */
    public function execute(array $input, User $user, WebFetchBudget $budget): array
    {
        $url = \is_string($input['url'] ?? null) ? trim($input['url']) : '';
        if ('' === $url || (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://'))) {
            return $this->error($url, 'web_fetch requires an absolute http or https URL.');
        }

        if (!$budget->claim()) {
            return $this->error($url, self::PAGE_LIMIT_MESSAGE);
        }

        try {
            $page = $this->links->read($url, self::WHOLE_PAGE, $user->getId());
        } catch (\Throwable $e) {
            $this->logger->warning('WebFetchTool: read failed', [
                'url' => FileHelper::redactUrlForLogging($url),
                'error' => $e::class,
            ]);

            return $this->error($url, 'The page could not be read.');
        }

        if (!$page->success) {
            return $this->error($url, $this->failureText($page));
        }

        $focus = \is_string($input['focus'] ?? null) ? trim($input['focus']) : '';
        // One line each: a line break in a page's title could add a "URL: …" line of its own to the head.
        $title = trim(str_replace(["\r\n", "\r", "\n"], ' ', '' !== $page->title ? $page->title : $page->finalHostname()));
        $shown = trim(str_replace(["\r\n", "\r", "\n"], ' ', $page->finalUrl ?? $url));
        $head = "Title: {$title}\nURL: {$shown}\n\n";
        $text = $this->fit($page->extractedText, mb_substr($focus, 0, self::FOCUS_CHARS), $budget->textChars() - mb_strlen($head));

        return [
            'text' => $head.$text,
            'isError' => false,
            'url' => FileHelper::redactUrlForLogging($shown),
        ];
    }

    /**
     * A page over its room reaches the model as its own words, never as
     * another model's summary: the passages that match the focus, or the
     * start and the end of the page when no focus was given. A first line
     * says that parts were left out, and says so when nothing matched the
     * focus: the model must not take the start of the page for the match.
     *
     * @param int $room characters the page text may take, its title and URL lines already counted
     */
    private function fit(string $text, string $focus, int $room): string
    {
        if (mb_strlen($text) <= $room) {
            return $text;
        }
        // Room for the first line: the longest of the three notes.
        $budget = max(0, $room - mb_strlen(self::CUT_NO_MATCH) - 2);
        if ('' === $focus) {
            return self::CUT_PLAIN."\n\n".$this->condenser->trimmed($text, $budget)->text;
        }
        $kept = $this->condenser->extracted($text, $focus, $budget);
        $matched = CondensedText::STRATEGY_EXTRACTED === $kept->strategy && self::holdsFocus($kept->text, $focus);

        return ($matched ? self::CUT_BY_FOCUS : self::CUT_NO_MATCH)."\n\n".$kept->text;
    }

    /** Whether the kept text holds a word or a number of the focus. */
    private static function holdsFocus(string $text, string $focus): bool
    {
        $text = mb_strtolower($text);
        preg_match_all('/\d+(?:[.,]\d+)+|[\p{L}\p{N}]{2,}/u', mb_strtolower($focus), $words);
        foreach ($words[0] as $word) {
            if (str_contains($text, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A fixed sentence per failure kind. Transport errors can carry resolver
     * and connection details that must not reach the model.
     */
    private function failureText(UrlContentResult $page): string
    {
        return match ($page->blockedReason) {
            'blocked_address' => 'This address is on a private or internal network, so Synaplan does not open it.',
            'login_wall' => 'The page needs a login, so its content could not be read.',
            'bot_blocked' => 'The site refused automated access, so its content could not be read.',
            'unsupported_content' => 'The page is not HTML or text, so it could not be read.',
            'unreadable' => 'The document has no text that could be extracted. It may be a scan.',
            'too_large' => 'The file is larger than Synaplan reads, so it was not opened.',
            'no_text' => 'The page has no readable text. It may only render in a browser.',
            'redirect_loop', 'bad_redirect' => 'The page redirects in a loop or to nowhere, so it could not be read.',
            default => preg_match('/^HTTP \d{3}$/', (string) $page->error)
                ? sprintf('The site answered %s, so the page could not be read.', $page->error)
                : 'The page could not be read.',
        };
    }

    /**
     * @return array{text: string, isError: true, url: string}
     */
    private function error(string $url, string $message): array
    {
        return [
            'text' => $message,
            'isError' => true,
            'url' => '' === $url ? '' : FileHelper::redactUrlForLogging($url),
        ];
    }
}
