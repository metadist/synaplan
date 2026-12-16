<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Stream\CitationLink;
use App\AI\Tool\TextToolProtocol;
use App\Service\Research\Run\Ledger\CanonicalUrl;

/**
 * One answer of a model other than Claude, piece by piece as it streams,
 * with each source number `[n]` written as a link to its page
 * ({@see ChatRunNumberedSources}).
 *
 * `[3]`, `[3, 5]` and `[3][5]` are sources, also right after a word
 * (`in 2026[3]`) when a number names a page of the run. Not a source: such a
 * number after a word that names no page (`items[3]`), the text of a
 * Markdown link (`[3](…)`), and anything in code or in a tool block of a
 * model that calls tools through text. A number no tool of the run gave is
 * left out, so the fact keeps its words and has no link. A site linked right
 * before, with no word in between, is not linked again, as in Claude's
 * citations: two pages of one site read as one stutter ("php.net php.net").
 * Nor is a page whose address the model wrote itself on the same line, and
 * a link or address of the model's own right after a mark, to a page the
 * mark just linked, is dropped as Claude's copies are.
 *
 * Text that may still become a source number is held back until it is
 * decided; {@see self::end()} gives what is left.
 */
final class ChatRunCitedNumbers
{
    /** A source number as a whole, and the start of one. */
    private const CITATION = '/\A\[\s*(\d{1,4}(?:\s*[,;]\s*\d{1,4})*)\s*\]/';
    private const CITATION_START = '/\A\[\s*(?:\d{1,4}(?:\s*[,;]\s*\d{0,4})*\s*)?\z/';

    private const FENCE = '```';

    /** A link of the model's own, an address in angle brackets, a bare address. */
    private const COPY_LINK = '/\A\[[^\]\n]{1,200}\]\(<?([^()\s<>]+)>?\)/';
    private const COPY_AUTOLINK = '/\A<(https?:\/\/[^\s<>]+)>/';
    private const COPY_BARE = '/\Ahttps?:\/\/[^\s()<>\[\]]+/';
    /** Text that may still become one of them. */
    private const COPY_START = '/\A(?:\[[^\]\n]{0,200}(?:\]\(?[^()\s]*)?|<[^\s<>]*|h(?:t(?:t(?:p(?:s?(?::(?:\/\/?)?)?)?)?)?)?|https?:\/\/[^\s()<>\[\]]*)\z/';
    private const COPY_MAX_BYTES = 2048;

    /** How much of the current line is kept to find an address the model wrote. */
    private const LINE_BYTES = 4096;

    private string $pending = '';
    private bool $inFence = false;
    private bool $inCode = false;
    private bool $inTool = false;

    /** Spaces after the last text, held until it is clear whether a number that links nothing follows. */
    private string $spaces = '';

    /** The text shown last, to tell `items[3]` from a source. */
    private string $before = '';

    /** @var list<string> the sites linked since the last word */
    private array $linked = [];

    /** The model's own text on the current line, to skip a page it already wrote out. */
    private string $line = '';

    /** @var list<string> the pages the last mark linked, while a copy of the model's own may follow */
    private array $copies = [];

    /**
     * @param array<int, string> $pages number => the page's address
     */
    public function __construct(private readonly array $pages)
    {
    }

    /**
     * The answer's full text with its source numbers written as links.
     *
     * @param array<int, string> $pages number => the page's address
     */
    public static function resolve(string $text, array $pages): string
    {
        $answer = new self($pages);

        return $answer->text($text).$answer->end();
    }

    /**
     * The calls with the answer of a `finish` call linked.
     *
     * @param list<array{id: string, name: string, args: array<string, mixed>, signature?: string}> $calls
     * @param array<int, string>                                                                    $pages number => the page's address
     *
     * @return list<array{id: string, name: string, args: array<string, mixed>, signature?: string}>
     */
    public static function inFinish(array $calls, array $pages): array
    {
        foreach ($calls as $i => $call) {
            $result = $call['args']['result'] ?? null;
            if (ChatLoopTools::FINISH === $call['name'] && \is_string($result)) {
                $calls[$i]['args']['result'] = self::resolve($result, $pages);
            }
        }

        return $calls;
    }

    /** The part of the text to show now. */
    public function text(string $text): string
    {
        $this->pending .= $text;

        return $this->scan(false);
    }

    /** What was held back, at the end of the answer. */
    public function end(): string
    {
        return $this->scan(true).$this->flushSpaces();
    }

    private function scan(bool $final): string
    {
        $out = '';
        while ('' !== $this->pending) {
            $step = match (true) {
                $this->inTool => $this->through(TextToolProtocol::CLOSE, $final),
                $this->inFence => $this->through(self::FENCE, $final),
                $this->inCode => $this->code(),
                default => $this->plain($final),
            };
            if (null === $step) {
                break;
            }
            $out .= $step;
        }

        return $out;
    }

    /**
     * Code or a tool block, shown as it is up to and with its end marker.
     * Null when the rest must wait for more text.
     */
    private function through(string $close, bool $final): ?string
    {
        $at = strpos($this->pending, $close);
        if (false !== $at) {
            $this->inTool = $this->inFence = $this->inCode = false;

            return $this->take($at + \strlen($close), false);
        }
        // Keep the end of the text that may be the start of the end marker.
        $keep = $final ? 0 : self::partialEnd($this->pending, $close);
        $length = \strlen($this->pending) - $keep;

        return $length > 0 ? $this->take($length, false) : null;
    }

    /**
     * Inline code, shown as it is up to and with its closing backtick. It
     * ends at the end of its line too, so a stray backtick does not keep
     * the rest of the answer from its links.
     */
    private function code(): string
    {
        $at = strcspn($this->pending, "`\n");
        if ($at < \strlen($this->pending)) {
            $this->inCode = false;
            ++$at;
        }

        return $this->take($at, false);
    }

    private function plain(bool $final): ?string
    {
        if ([] !== $this->copies) {
            $copy = $this->copy($final);
            if (null === $copy) {
                return null;
            }
            if ($copy) {
                return '';
            }
        }
        $at = strcspn($this->pending, '[`<');
        if ($at > 0) {
            return $this->take($at, true);
        }
        $rest = $this->pending;
        if ('`' === $rest[0]) {
            if (str_starts_with($rest, self::FENCE)) {
                $this->inFence = true;

                return $this->take(\strlen(self::FENCE), false);
            }
            if (!$final && \strlen($rest) < \strlen(self::FENCE) && '' === trim($rest, '`')) {
                return null;
            }
            $this->inCode = true;

            return $this->take(1, false);
        }
        if ('<' === $rest[0]) {
            if (str_starts_with($rest, TextToolProtocol::OPEN)) {
                $this->inTool = true;

                return $this->take(\strlen(TextToolProtocol::OPEN), false);
            }
            if (!$final && str_starts_with(TextToolProtocol::OPEN, $rest)) {
                return null;
            }

            return $this->take(1, true);
        }

        return $this->bracket($final);
    }

    private function bracket(bool $final): ?string
    {
        $rest = $this->pending;
        if (1 === preg_match(self::CITATION, $rest, $m)) {
            $after = substr($rest, \strlen($m[0]), 1);
            if ('' === $after && !$final) {
                return null;
            }
            $afterWord = '' === $this->spaces && 1 === preg_match('/[\p{L}\p{N}_]\z/u', $this->before);
            if ('(' === $after || ($afterWord && !$this->namesAPage($m[1]))) {
                return $this->take(\strlen($m[0]), true);
            }
            $this->pending = substr($rest, \strlen($m[0]));

            return $this->links($m[1]);
        }
        if (!$final && \strlen($rest) < 40 && 1 === preg_match(self::CITATION_START, $rest)) {
            return null;
        }

        return $this->take(1, true);
    }

    /** The links of one source mark; nothing when no number names a page of the run. */
    private function links(string $numbers): string
    {
        $out = '';
        foreach (self::numbers($numbers) as $number) {
            $url = $this->pages[$number] ?? null;
            $site = null === $url ? null : CitationLink::site($url);
            if (null === $url || null === $site || \in_array($site, $this->linked, true) || $this->wroteOut($url)) {
                continue;
            }
            $out .= ' '.CitationLink::markdown($site, $url);
            $this->linked[] = $site;
            $this->copies[] = $url;
        }
        if ('' === $out) {
            // The fact keeps its words; the space before the mark goes with it.
            $this->spaces = '';

            return '';
        }
        // The first link takes the place of the space before the mark; a mark
        // right after a word or a full stop gets one.
        $spaces = $this->flushSpaces();
        if ('' !== $spaces || '' === $this->before || 1 === preg_match('/\s\z/', $this->before)) {
            $out = $spaces.substr($out, 1);
        }
        $this->before = ')';

        return $out;
    }

    /**
     * A link or an address of the model's own to a page the last mark linked,
     * with the spaces before it: dropped. True when one was dropped, null
     * while the text may still become one, false when it is none.
     */
    private function copy(bool $final): ?bool
    {
        $rest = ltrim($this->pending, " \t");
        $lead = \strlen($this->pending) - \strlen($rest);
        if (1 === preg_match(self::COPY_LINK, $rest, $m) || 1 === preg_match(self::COPY_AUTOLINK, $rest, $m)) {
            $url = $m[1];
            $length = \strlen($m[0]);
        } elseif (1 === preg_match(self::COPY_BARE, $rest, $m) && ($final || \strlen($m[0]) < \strlen($rest))) {
            // A full stop after the address ends the sentence; it is no part of it.
            $url = rtrim($m[0], '.,;:!?');
            $length = \strlen($url);
        } elseif (!$final && ('' === $rest || (\strlen($rest) < self::COPY_MAX_BYTES && 1 === preg_match(self::COPY_START, $rest)))) {
            return null;
        } else {
            $this->copies = [];

            return false;
        }
        if (!$this->isCopy($url)) {
            $this->copies = [];

            return false;
        }
        $this->pending = substr($this->pending, $lead + $length);

        return true;
    }

    private function isCopy(string $written): bool
    {
        $key = CanonicalUrl::key(rawurldecode($written));
        foreach ($this->copies as $url) {
            if ($written === $url || $written === CitationLink::target($url) || (null !== $key && $key === CanonicalUrl::key($url))) {
                return true;
            }
        }

        return false;
    }

    /** Whether the model's own text on this line holds the page's address already. */
    private function wroteOut(string $url): bool
    {
        foreach (array_unique([$url, CitationLink::target($url)]) as $written) {
            // The whole address, not the start of a longer one.
            if (1 === preg_match('~'.preg_quote($written, '~').'(?![^\s)\]>"\'.,;:!?])~', $this->line)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a number of the mark names a page the run can link. */
    private function namesAPage(string $numbers): bool
    {
        foreach (self::numbers($numbers) as $number) {
            if (null !== CitationLink::site($this->pages[$number] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private static function numbers(string $numbers): array
    {
        return array_map('intval', preg_split('/\s*[,;]\s*/', trim($numbers)) ?: []);
    }

    /** The first bytes of the pending text, shown. */
    private function take(int $length, bool $prose): string
    {
        $text = substr($this->pending, 0, $length);
        $this->pending = substr($this->pending, $length);
        $newline = strrpos($text, "\n");
        $this->line = false === $newline ? substr($this->line.$text, -self::LINE_BYTES) : substr($text, $newline + 1);
        if (1 === preg_match('/[\p{L}\p{N}]/u', $text)) {
            $this->linked = [];
        }
        if (!$prose) {
            $this->before = $text;

            return $this->flushSpaces().$text;
        }
        $out = $this->flushSpaces();
        $trimmed = rtrim($text, " \t");
        $this->spaces = substr($text, \strlen($trimmed));
        if ('' !== $trimmed) {
            $this->before = $trimmed;
        }

        return $out.$trimmed;
    }

    private function flushSpaces(): string
    {
        $spaces = $this->spaces;
        $this->spaces = '';

        return $spaces;
    }

    /** How many bytes at the end of the text could be the start of the marker. */
    private static function partialEnd(string $text, string $marker): int
    {
        for ($n = min(\strlen($marker) - 1, \strlen($text)); $n > 0; --$n) {
            if (str_ends_with($text, substr($marker, 0, $n))) {
                return $n;
            }
        }

        return 0;
    }
}
